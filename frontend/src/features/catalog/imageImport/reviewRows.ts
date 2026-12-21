import type { MenuItem } from '../../../types';
import type { MenuImageImportItem } from '../../../api/menuImageImport.api';

/** Highest price the menu accepts (the bulk import's limit). */
export const MAX_PRICE = 10_000_000;
/** A price above this is unusual for one dish and is flagged for a second look (never blocked). */
export const UNUSUAL_PRICE = 50_000;

export interface ReviewVariant {
  name: string;
  price: string;
}

export interface ReviewRow {
  key: string;
  selected: boolean;
  name: string;
  category: string;
  description: string;
  price: string;
  variants: ReviewVariant[];
  confidence: 'high' | 'low';
  note: string;
  /** Set when an item with this name already exists; holds that item's category. */
  existingCategory: string | null;
}

export type RowIssue = 'missing_price' | 'zero_price' | 'invalid_price' | 'unusual_price' | 'low_confidence' | 'missing_name';

const norm = (s: string) => s.trim().toLowerCase();

/**
 * The AI's items as editable rows. An item whose name is already on the menu starts unticked: the bulk import never creates a second item
 * with the same name, in any category, so ticking it would do nothing.
 */
export function toReviewRows(items: MenuImageImportItem[], existing: Pick<MenuItem, 'name' | 'categoryName'>[]): ReviewRow[] {
  const byName = new Map<string, string>();
  for (const item of existing) byName.set(norm(item.name), item.categoryName || '');

  return items.map((item) => {
    const existingCategory = byName.has(norm(item.name)) ? byName.get(norm(item.name)) ?? '' : null;
    return {
      key: item.id,
      selected: existingCategory === null,
      name: item.name,
      category: item.category || 'General',
      description: item.description || '',
      price: item.price === null || item.price === undefined ? '' : String(item.price),
      variants: (item.variants || []).map((v) => ({ name: v.name, price: String(v.price) })),
      confidence: item.confidence === 'high' ? 'high' : 'low',
      note: item.note || '',
      existingCategory,
    };
  });
}

function parsePrice(value: string): number | null {
  const clean = value.replace(/,/g, '').trim();
  if (clean === '' || !/^\d+(\.\d{1,2})?$/.test(clean)) return null;
  return Number(clean);
}

/** What needs the owner's attention on a row (see blocksAdding for the ones that stop a ticked row being added). */
export function rowIssues(row: ReviewRow): RowIssue[] {
  const issues: RowIssue[] = [];
  if (row.name.trim() === '') issues.push('missing_name');
  const prices = row.variants.length > 0 ? row.variants.map((v) => v.price) : [row.price];
  if (prices.some((p) => p.trim() === '')) issues.push('missing_price');
  else {
    const parsed = prices.map(parsePrice);
    if (parsed.some((p) => p === null || p > MAX_PRICE)) issues.push('invalid_price');
    else if (parsed.some((p) => (p as number) === 0)) issues.push('zero_price');
    else if (parsed.some((p) => (p as number) > UNUSUAL_PRICE)) issues.push('unusual_price');
  }
  if (row.confidence === 'low') issues.push('low_confidence');
  return issues;
}

/** A ticked row cannot be added without a name and a usable price (0 is allowed: free items exist, it is only flagged). */
export function blocksAdding(row: ReviewRow): boolean {
  return rowIssues(row).some((i) => i === 'missing_name' || i === 'missing_price' || i === 'invalid_price');
}

/** The ticked rows in the bulk-import shape the CSV import also sends (categories are resolved or created by name). */
export function toBulkItems(rows: ReviewRow[]) {
  return rows.filter((r) => r.selected).map((r) => {
    const variants = r.variants.map((v, i) => {
      const price = parsePrice(v.price) ?? 0;
      return { id: `v_${i + 1}`, name: v.name.trim(), price, price_override: price, sort_order: i };
    });
    const price = variants.length > 0 ? Math.min(...variants.map((v) => v.price)) : parsePrice(r.price) ?? 0;
    return {
      name: r.name.trim(),
      categoryId: '',
      categoryName: r.category.trim() || 'General',
      price,
      description: r.description.trim(),
      isAvailable: true,
      variants,
      aliases: [],
      ingredients: [],
      aiDetails: { aliases: [], ingredients: [], variants, addOns: [] },
    };
  });
}

/** A stable key for one exact selection: retrying the same selection never adds twice; a changed selection is a new request. */
export function idempotencyKeyFor(importId: string, items: unknown[]): string {
  const text = JSON.stringify(items);
  let hash = 5381;
  for (let i = 0; i < text.length; i++) hash = ((hash * 33) ^ text.charCodeAt(i)) >>> 0;
  return `menu_image_${importId}_${hash.toString(36)}`;
}
