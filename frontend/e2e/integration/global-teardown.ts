import fs from 'node:fs';
import { killPort, killTree, readState, STATE_FILE } from './harness';

/** Kills exactly the processes global-setup started (by PID, whole tree) and removes the disposable database. */
export default async function globalTeardown(): Promise<void> {
  if (!fs.existsSync(STATE_FILE)) return;
  const s = readState();
  for (const pid of [s.backendPid, s.frontendPid, s.webuiPid]) killTree(pid);
  for (const p of [s.backendPort, s.frontendPort, s.webuiPort]) killPort(p);
  await new Promise((r) => setTimeout(r, 1000));
  if (!process.env.INT_KEEP_DB) fs.rmSync(s.dbFile, { force: true });
  fs.rmSync(STATE_FILE, { force: true });
}
