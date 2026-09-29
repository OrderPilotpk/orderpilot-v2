export const TABLE_IDENTIFIER_MAX_LENGTH = 16;
export const TABLE_IDENTIFIER_ERROR = 'Use letters, numbers, hyphens, or underscores only.';

export function isValidTableIdentifier(value: string): boolean {
  return /^[A-Za-z0-9_-]{1,16}$/.test(value);
}
