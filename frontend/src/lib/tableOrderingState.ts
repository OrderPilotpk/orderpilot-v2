export type TableQrCredential = {
  number: string;
  tableToken: string;
  url: string;
};

export type TableOrderingSnapshot = {
  enabled: boolean;
  tableNumbers: string[];
  qrCredentials: TableQrCredential[];
  canManageCredentials: boolean;
};

export function normalizeTableOrderingResponse(data: any): TableOrderingSnapshot {
  const tables = Array.isArray(data?.tables) ? data.tables : [];
  const qrCredentials = tables
    .filter((table: any) => table && table.number != null && table.tableToken && table.url)
    .map((table: any) => ({
      number: String(table.number),
      tableToken: String(table.tableToken),
      url: String(table.url),
    }));

  return {
    enabled: Boolean(data?.enabled),
    tableNumbers: tables
      .filter((table: any) => table && table.number != null)
      .map((table: any) => String(table.number)),
    qrCredentials,
    canManageCredentials: Boolean(data?.can_manage_credentials),
  };
}

export function activeTableQrCredentials(
  credentials: TableQrCredential[],
  editedTableNumbers: string[],
  enabled: boolean,
): TableQrCredential[] {
  if (!enabled) return [];

  const edited = new Set(editedTableNumbers);
  return credentials.filter((credential) => edited.has(credential.number));
}

export type TableOrderingLock = { locked: false } | { locked: true; code: string; title: string; message: string };

/**
 * The entitlement layer's refusal of table QR ordering, read from `unavailable_reason` of GET /table-ordering/settings.
 * Absent and OWNER_SETTING_OFF (the owner's own switch) are NOT a lock: the controls stay usable. Any other code is the platform
 * refusing the feature (plan, account state, platform switch-off, not available), so the page must not offer dead controls.
 * PAYG and legacy restaurants that are entitled get no `unavailable_reason` from the server, so for them nothing changes.
 */
export function tableOrderingLock(data: unknown): TableOrderingLock {
  const code = (data as { unavailable_reason?: unknown } | null | undefined)?.unavailable_reason;
  if (typeof code !== 'string' || code === '' || code === 'OWNER_SETTING_OFF') return { locked: false };

  switch (code) {
    case 'FEATURE_NOT_IN_PLAN':
      return { locked: true, code, title: 'Table QR ordering is not part of your plan', message: 'Your current OrderPilot plan does not include table QR ordering, so table QR codes cannot be created or used. Contact OrderPilot to change your plan.' };
    case 'ACCOUNT_NOT_OPERATIONAL':
      return { locked: true, code, title: 'Table QR ordering is paused', message: 'Your account is not active right now, so table QR ordering is paused. Table QR codes will not take orders until the account is active again.' };
    case 'ADDON_NOT_PURCHASED':
    case 'ADMIN_OPT_IN_REQUIRED':
      return { locked: true, code, title: 'Table QR ordering is not switched on for your restaurant', message: 'Table QR ordering has not been switched on for your restaurant. Contact OrderPilot to have it enabled.' };
    default:
      return { locked: true, code, title: 'Table QR ordering is not available', message: 'Table QR ordering is not available for your restaurant right now. Contact OrderPilot if you think this is a mistake.' };
  }
}

export function isPersistedActiveTable(
  tableNumber: string,
  credentials: TableQrCredential[],
  enabled: boolean,
): boolean {
  return enabled && credentials.some((credential) => credential.number === tableNumber);
}

/** The confirmation shown before a save that removes saved tables: their printed QR codes stop working. */
export function tableRemovalConfirmText(removedTables: string[]): string {
  const count = removedTables.length;
  const codes = count === 1 ? '1 printed QR code' : `${count} printed QR codes`;
  return `Saving will remove ${count === 1 ? 'table' : 'tables'} ${removedTables.join(', ')}. ${codes} will stop working. Remove ${count === 1 ? 'it' : 'them'}?`;
}
