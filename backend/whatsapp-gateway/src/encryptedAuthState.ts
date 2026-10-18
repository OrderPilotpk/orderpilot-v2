import crypto from 'crypto';
import fs from 'fs';
import path from 'path';
import { Mutex } from 'async-mutex';
import {
  AuthenticationCreds,
  AuthenticationState,
  SignalDataTypeMap,
  initAuthCreds,
  BufferJSON,
  proto,
} from '@whiskeysockets/baileys';

export const ENCRYPTED_PREFIX = 'OPENC1:';
export const IV_LENGTH = 12; // 96-bit IV standard for AES-GCM
export const TAG_LENGTH = 16; // 128-bit authentication tag standard for AES-GCM

/**
 * Derives a deterministic 32-byte (256-bit) AES-GCM encryption key from a secret string.
 *
 * KEY MANAGEMENT & ROTATION LIMITATIONS:
 * 1. Key Derivation: The 256-bit key is derived deterministically from GATEWAY_SESSION_SECRET
 *    (falling back to GATEWAY_SECRET) via SHA-256. Minimum length of 16 characters is strictly enforced.
 * 2. Key Rotation: Rotating the gateway secret without re-encrypting existing on-disk session files
 *    will cause decryption to fail closed (throwing an authentication error), protecting credentials
 *    against unauthorized or mismatched key usage.
 * 3. Safe Rotation Procedure: To rotate secrets, use `migratePlaintextSessionFolder` or a migration
 *    pass decrypting with the old secret and re-encrypting with the new secret before startup.
 * 4. Backup Policy: Backups of `./sessions` are encrypted at rest with AES-256-GCM. To restore a backup,
 *    the matching GATEWAY_SESSION_SECRET must be provided.
 */
export function deriveEncryptionKey(secret: string): Buffer {
  if (!secret || typeof secret !== 'string' || secret.trim().length < 16) {
    throw new Error('Secret must be at least 16 characters to provide sufficient entropy for Baileys auth encryption');
  }
  return crypto.createHash('sha256').update(secret, 'utf8').digest();
}

/**
 * Encrypts data string using AES-256-GCM.
 * Output format: OPENC1:<iv_hex>:<tag_hex>:<ciphertext_hex>
 */
export function encryptPayload(data: string, key: Buffer): string {
  if (!Buffer.isBuffer(key) || key.length !== 32) {
    throw new Error('Encryption key must be a 32-byte Buffer');
  }
  const iv = crypto.randomBytes(IV_LENGTH);
  const cipher = crypto.createCipheriv('aes-256-gcm', key, iv);
  let ciphertext = cipher.update(data, 'utf8', 'hex');
  ciphertext += cipher.final('hex');
  const authTag = cipher.getAuthTag();

  return `${ENCRYPTED_PREFIX}${iv.toString('hex')}:${authTag.toString('hex')}:${ciphertext}`;
}

/**
 * Decrypts an OPENC1 encrypted payload using AES-256-GCM.
 * Validates authentication tag and throws on corruption, tampering, or wrong key.
 */
export function decryptPayload(payload: string, key: Buffer): string {
  if (!Buffer.isBuffer(key) || key.length !== 32) {
    throw new Error('Encryption key must be a 32-byte Buffer');
  }
  if (!payload.startsWith(ENCRYPTED_PREFIX)) {
    throw new Error(`Payload does not start with encrypted prefix ${ENCRYPTED_PREFIX}`);
  }

  const envelope = payload.slice(ENCRYPTED_PREFIX.length);
  const colonFirst = envelope.indexOf(':');
  const colonSecond = envelope.indexOf(':', colonFirst + 1);

  if (colonFirst === -1 || colonSecond === -1) {
    throw new Error('Malformed encrypted payload envelope');
  }

  const ivHex = envelope.slice(0, colonFirst);
  const tagHex = envelope.slice(colonFirst + 1, colonSecond);
  const ciphertextHex = envelope.slice(colonSecond + 1);

  if (ivHex.length !== IV_LENGTH * 2 || tagHex.length !== TAG_LENGTH * 2 || ciphertextHex.length % 2 !== 0) {
    throw new Error('Invalid IV, auth tag, or ciphertext hex length in encrypted payload');
  }

  const iv = Buffer.from(ivHex, 'hex');
  const tag = Buffer.from(tagHex, 'hex');

  const decipher = crypto.createDecipheriv('aes-256-gcm', key, iv);
  decipher.setAuthTag(tag);
  let decrypted = decipher.update(ciphertextHex, 'hex', 'utf8');
  decrypted += decipher.final('utf8');

  return decrypted;
}

/**
 * Normalizes filenames for Baileys auth keys.
 */
export const fixFileName = (file?: string): string => {
  return file?.replace(/\//g, '__')?.replace(/:/g, '-') || '';
};

/**
 * Drop-in secure replacement for Baileys useMultiFileAuthState.
 * Persists all session credentials encrypted at rest with AES-256-GCM while
 * maintaining non-destructive backward compatibility with legacy plaintext JSON files.
 */
export const useEncryptedMultiFileAuthState = async (
  folder: string,
  secret: string
): Promise<{ state: AuthenticationState; saveCreds: () => Promise<void> }> => {
  const key = deriveEncryptionKey(secret);

  const fileLocks = new Map<string, Mutex>();
  const getFileLock = (targetPath: string): Mutex => {
    let mutex = fileLocks.get(targetPath);
    if (!mutex) {
      mutex = new Mutex();
      fileLocks.set(targetPath, mutex);
    }
    return mutex;
  };

  const folderInfo = await fs.promises.stat(folder).catch(() => null);
  if (folderInfo) {
    if (!folderInfo.isDirectory()) {
      throw new Error(`Path ${folder} exists and is not a directory`);
    }
  } else {
    await fs.promises.mkdir(folder, { recursive: true });
  }

  const writeData = async (data: any, file: string): Promise<void> => {
    const filePath = path.join(folder, fixFileName(file));
    const mutex = getFileLock(filePath);

    return mutex.acquire().then(async (release) => {
      try {
        const jsonStr = JSON.stringify(data, BufferJSON.replacer);
        const encrypted = encryptPayload(jsonStr, key);

        // Atomic write via temp file in the same directory
        const randomSuffix = Math.random().toString(36).slice(2, 10);
        const tmpPath = path.join(folder, `.${fixFileName(file)}.tmp_${Date.now()}_${randomSuffix}`);

        await fs.promises.writeFile(tmpPath, encrypted, { encoding: 'utf-8' });
        await fs.promises.rename(tmpPath, filePath);
      } finally {
        release();
      }
    });
  };

  const readData = async (file: string): Promise<any> => {
    const filePath = path.join(folder, fixFileName(file));
    const mutex = getFileLock(filePath);

    return mutex.acquire().then(async (release) => {
      try {
        const raw = await fs.promises.readFile(filePath, { encoding: 'utf-8' });
        if (raw.startsWith(ENCRYPTED_PREFIX)) {
          const decrypted = decryptPayload(raw, key);
          return JSON.parse(decrypted, BufferJSON.reviver);
        } else {
          // Transparent legacy plaintext JSON migration path
          return JSON.parse(raw, BufferJSON.reviver);
        }
      } catch (err: any) {
        if (err?.code === 'ENOENT') {
          return null;
        }
        // Fail closed on decryption failure, corruption, or parsing errors without wiping data
        throw err;
      } finally {
        release();
      }
    });
  };

  const removeData = async (file: string): Promise<void> => {
    const filePath = path.join(folder, fixFileName(file));
    const mutex = getFileLock(filePath);

    return mutex.acquire().then(async (release) => {
      try {
        await fs.promises.unlink(filePath);
      } catch (err: any) {
        if (err?.code !== 'ENOENT') {
          // Non-critical cleanup
        }
      } finally {
        release();
      }
    });
  };

  const creds: AuthenticationCreds = (await readData('creds.json')) || initAuthCreds();

  return {
    state: {
      creds,
      keys: {
        get: async (type, ids) => {
          const data: { [_: string]: SignalDataTypeMap[typeof type] } = {};
          await Promise.all(
            ids.map(async (id) => {
              let value = await readData(`${type}-${id}.json`);
              if (type === 'app-state-sync-key' && value) {
                value = proto.Message.AppStateSyncKeyData.fromObject(value);
              }
              data[id] = value;
            })
          );
          return data;
        },
        set: async (data: any) => {
          const tasks: Promise<void>[] = [];
          for (const category in data) {
            for (const id in data[category]) {
              const value = data[category][id];
              const file = `${category}-${id}.json`;
              tasks.push(value ? writeData(value, file) : removeData(file));
            }
          }
          await Promise.all(tasks);
        },
      },
    },
    saveCreds: async () => {
      return writeData(creds, 'creds.json');
    },
  };
};

/**
 * Migration helper to explicitly encrypt all plaintext JSON files in a session folder.
 */
export async function migratePlaintextSessionFolder(
  folder: string,
  secret: string
): Promise<{ migratedFiles: string[]; skippedFiles: string[] }> {
  const key = deriveEncryptionKey(secret);
  const migratedFiles: string[] = [];
  const skippedFiles: string[] = [];

  if (!fs.existsSync(folder)) {
    return { migratedFiles, skippedFiles };
  }

  const entries = await fs.promises.readdir(folder, { withFileTypes: true });
  for (const entry of entries) {
    if (!entry.isFile() || !entry.name.endsWith('.json')) {
      continue;
    }

    const filePath = path.join(folder, entry.name);
    const content = await fs.promises.readFile(filePath, { encoding: 'utf-8' });

    if (content.startsWith(ENCRYPTED_PREFIX)) {
      skippedFiles.push(entry.name);
      continue;
    }

    // Validate that it's valid JSON before encrypting
    try {
      JSON.parse(content, BufferJSON.reviver);
      const encrypted = encryptPayload(content, key);
      const tmpPath = path.join(folder, `.${entry.name}.tmp_${Date.now()}_${Math.random().toString(36).slice(2, 10)}`);
      await fs.promises.writeFile(tmpPath, encrypted, { encoding: 'utf-8' });
      await fs.promises.rename(tmpPath, filePath);
      migratedFiles.push(entry.name);
    } catch {
      skippedFiles.push(entry.name);
    }
  }

  return { migratedFiles, skippedFiles };
}
