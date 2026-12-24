import type { WorkBook } from 'xlsx';

/** The spreadsheet library (325 kB) is downloaded only when a file is actually read, not with the Menu page. */
export const loadXlsx = () => import('xlsx');

/**
 * Reads an uploaded menu spreadsheet. A real Excel file (.xlsx is a zip, .xls is an OLE file) carries its own text encoding and is read
 * as before. A CSV is plain text: without a byte-order mark the library guesses a legacy encoding and turns "Jalapeño" into "JalapeÃ±o",
 * so a CSV whose bytes are valid UTF-8 is read as UTF-8. A CSV that is not valid UTF-8 (an old "ANSI" export from Excel) keeps the
 * library's own handling.
 */
export async function readSpreadsheet(data: ArrayBuffer): Promise<WorkBook> {
  const XLSX = await loadXlsx();
  const bytes = new Uint8Array(data);
  const isZip = bytes.length > 3 && bytes[0] === 0x50 && bytes[1] === 0x4b;
  const isOle = bytes.length > 3 && bytes[0] === 0xd0 && bytes[1] === 0xcf && bytes[2] === 0x11 && bytes[3] === 0xe0;
  if (isZip || isOle) {
    return XLSX.read(data, { type: 'array' });
  }
  try {
    new TextDecoder('utf-8', { fatal: true }).decode(bytes);
    return XLSX.read(data, { type: 'array', codepage: 65001 });
  } catch {
    return XLSX.read(data, { type: 'array' });
  }
}
