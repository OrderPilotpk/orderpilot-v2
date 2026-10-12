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

export function isPersistedActiveTable(
  tableNumber: string,
  credentials: TableQrCredential[],
  enabled: boolean,
): boolean {
  return enabled && credentials.some((credential) => credential.number === tableNumber);
}
