import { describe, it, expect } from 'vitest';
import * as XLSX from 'xlsx';
import { readSpreadsheet } from '../features/catalog/readSpreadsheet';

const names = async (data: ArrayBuffer) => {
  const wb = await readSpreadsheet(data);
  return XLSX.utils.sheet_to_json<Record<string, string>>(wb.Sheets[wb.SheetNames[0]], { defval: '' }).map((r) => r.name);
};
const toArrayBuffer = (bytes: Uint8Array): ArrayBuffer => bytes.buffer.slice(bytes.byteOffset, bytes.byteOffset + bytes.byteLength) as ArrayBuffer;
const CSV = 'name,price\nJalapeño Burger,500\nCafé Latte,300\nKebab – Seekh,450\n';
const EXPECTED = ['Jalapeño Burger', 'Café Latte', 'Kebab – Seekh'];

describe('menu spreadsheet reading keeps accents and dashes', async () => {
  it('reads a UTF-8 CSV without a byte-order mark (the file that used to turn Jalapeño into JalapeÃ±o)', async () => {
    expect(await names(toArrayBuffer(new TextEncoder().encode(CSV)))).toEqual(EXPECTED);
  });

  it('reads a UTF-8 CSV with a byte-order mark', async () => {
    const body = new TextEncoder().encode(CSV);
    const bom = new Uint8Array([0xef, 0xbb, 0xbf]);
    const all = new Uint8Array(bom.length + body.length);
    all.set(bom);
    all.set(body, bom.length);
    expect(await names(toArrayBuffer(all))).toEqual(EXPECTED);
  });

  it('reads an old ANSI (Windows-1252) CSV that is not valid UTF-8 without breaking it', async () => {
    // "Jalapeño Burger" with ñ as the single byte 0xF1
    const bytes = new Uint8Array([...new TextEncoder().encode('name,price\nJalape'), 0xf1, ...new TextEncoder().encode('o Burger,500\n')]);
    expect(await names(toArrayBuffer(bytes))).toEqual(['Jalapeño Burger']);
  });

  it('reads a real .xlsx file as before', async () => {
    const wb = XLSX.utils.book_new();
    XLSX.utils.book_append_sheet(wb, XLSX.utils.aoa_to_sheet([['name', 'price'], ['Jalapeño Burger', 500], ['Café Latte', 300]]), 'Menu');
    const out = XLSX.write(wb, { type: 'array', bookType: 'xlsx' }) as ArrayBuffer;
    expect(await names(out)).toEqual(['Jalapeño Burger', 'Café Latte']);
  });
});
