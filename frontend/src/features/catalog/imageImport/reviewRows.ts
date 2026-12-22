import type { MenuItem } from '../../../types';
import type { MenuImageImportDetails, MenuImageImportItem } from '../../../api/menuImageImport.api';

/** Highest price the menu accepts (the bulk import's limit). */
export const MAX_PRICE = 10_000_000;
/** A price above this is unusual for one dish and is flagged for a second look (never blocked). */
export const UNUSUAL_PRICE = 50_000;

export interface ReviewVariant {
  name: string;
  price: string;
}

/** The menu item form's options ("Details for the assistant"), same values and labels. */
export const SPICE_OPTIONS = [
  { value: 'none', label: 'None' },
  { value: 'mild', label: 'Mild' },
  { value: 'medium', label: 'Medium' },
  { value: 'hot', label: 'Hot' },
] as const;
export const DIETARY_OPTIONS = [
  { value: 'halal', label: 'Halal' },
  { value: 'vegetarian', label: 'Vegetarian' },
  { value: 'non_vegetarian', label: 'Non-vegetarian' },
  { value: 'vegan', label: 'Vegan' },
  { value: 'other', label: 'Other' },
] as const;

/**
 * A suggested add-on in the review. Linked ones carry a real price: `itemId` an item already on the menu (its menu price), `row` an
 * item of this import (that row's price, as the owner edits it). An unlinked one has only the price the owner types: it starts
 * unticked and is never sent without a price.
 */
export interface ReviewAddOn {
  key: string;
  name: string;
  price: string;
  selected: boolean;
  itemId: string | null;
  itemPrice: number | null;
  row: string | null;
  side: boolean;
}

/** The editable "details for the assistant" of one row, as the AI suggested them (text fields like the menu item form). */
export interface ReviewDetails {
  description: string;
  aliases: string;
  ingredients: string;
  spiceLevel: string;
  dietaryType: string;
  servingSize: string;
  prepTime: string;
  addOns: ReviewAddOn[];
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
  /** The item with this name exists as an add-on item (it is not listed among the dishes). */
  existingAddon: boolean;
  /** AI-suggested details, or null when none arrived for this item. */
  details: ReviewDetails | null;
}

export function toReviewDetails(details: MenuImageImportDetails | null | undefined, rowKey: string): ReviewDetails | null {
  if (!details) return null;
  return {
    description: details.description || '',
    aliases: (details.aliases || []).join(', '),
    ingredients: (details.ingredients || []).join(', '),
    spiceLevel: details.spice_level || '',
    dietaryType: details.dietary_type || '',
    servingSize: details.serving_size || '',
    prepTime: details.prep_time_minutes === null || details.prep_time_minutes === undefined ? '' : String(details.prep_time_minutes),
    addOns: (details.add_ons || []).map((a, i) => {
      const itemId = a.item_id ?? null;
      const row = itemId ? null : a.row ?? null;
      return {
        key: `${rowKey}-a${i + 1}`,
        name: a.name,
        price: '',
        selected: Boolean(itemId || row),
        itemId,
        itemPrice: itemId && typeof a.price === 'number' ? a.price : null,
        row,
        side: Boolean(a.side),
      };
    }),
  };
}

export type RowIssue = 'missing_price' | 'zero_price' | 'invalid_price' | 'unusual_price' | 'low_confidence' | 'missing_name';

const norm = (s: string) => s.trim().toLowerCase();

/**
 * The AI's items as editable rows. An item whose name is already on the menu starts unticked: the bulk import never creates a second item
 * with the same name, in any category, so ticking it would do nothing.
 */
export function toReviewRows(items: MenuImageImportItem[], existing: Pick<MenuItem, 'name' | 'categoryName' | 'is_addon'>[]): ReviewRow[] {
  const byName = new Map<string, string>();
  const addonNames = new Set<string>();
  for (const item of existing) {
    byName.set(norm(item.name), item.categoryName || '');
    if (item.is_addon) addonNames.add(norm(item.name));
  }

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
      existingAddon: existingCategory !== null && addonNames.has(norm(item.name)),
      details: toReviewDetails(item.details, item.id),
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

/** The price a row is added at (its lowest variant when it has sizes), or null when it has none yet. */
export function rowPrice(row: ReviewRow): number | null {
  if (row.variants.length > 0) {
    const prices = row.variants.map((v) => parsePrice(v.price));
    return prices.some((p) => p === null) ? null : Math.min(...(prices as number[]));
  }
  return parsePrice(row.price);
}

export type AddOnState =
  | { included: true; price: number; payload: Record<string, unknown> }
  | { included: false; price: number | null; reason: 'unticked' | 'needs_price' | 'needs_name' | 'row_needs_price' };

/**
 * Whether a suggested add-on is sent, at which price. A linked add-on uses its item's price (the server applies the real one); an
 * unlinked one, or one whose import row was deleted, only goes with a price the owner entered.
 */
export function addOnState(addOn: ReviewAddOn, rows: ReviewRow[]): AddOnState {
  if (addOn.itemId && addOn.itemPrice !== null) {
    return addOn.selected
      ? { included: true, price: addOn.itemPrice, payload: { addon_item_id: addOn.itemId, name: addOn.name, price: addOn.itemPrice } }
      : { included: false, price: addOn.itemPrice, reason: 'unticked' };
  }
  const target = addOn.row ? rows.find((r) => r.key === addOn.row) : undefined;
  if (target) {
    const price = rowPrice(target);
    if (!addOn.selected) return { included: false, price, reason: 'unticked' };
    if (price === null || target.name.trim() === '') return { included: false, price, reason: 'row_needs_price' };
    return { included: true, price, payload: { name: target.name.trim(), price, link: true } };
  }
  const price = parsePrice(addOn.price);
  if (!addOn.selected) return { included: false, price, reason: 'unticked' };
  if (addOn.name.trim() === '') return { included: false, price, reason: 'needs_name' };
  if (price === null || price > MAX_PRICE) return { included: false, price, reason: 'needs_price' };
  return { included: true, price, payload: { name: addOn.name.trim(), price } };
}

/** Comma-separated text to a list, like the menu item form: trimmed, no blanks, no repeats. */
function splitList(text: string): string[] {
  const out: string[] = [];
  const seen = new Set<string>();
  for (const part of text.split(',')) {
    const value = part.trim();
    if (value === '' || seen.has(value.toLowerCase())) continue;
    seen.add(value.toLowerCase());
    out.push(value);
  }
  return out;
}

export interface BulkItem {
  name: string;
  categoryId: string;
  categoryName: string;
  price: number;
  description: string;
  isAvailable: boolean;
  variants: Array<{ id: string; name: string; price: number; price_override: number; sort_order: number }>;
  aliases: string[];
  ingredients: string[];
  spice_level?: string | null;
  dietary_type?: string | null;
  serving_size?: string | null;
  prep_time_minutes?: number | null;
  add_ons?: Array<Record<string, unknown>>;
  is_addon?: boolean;
  aiDetails: { aliases: string[]; ingredients: string[]; variants: BulkItem['variants']; addOns: Array<Record<string, unknown>> };
}

/**
 * The ticked rows in the bulk-import shape the CSV import also sends (categories are resolved or created by name). With
 * `includeAi` off, nothing the AI suggested is sent: only what was read from the menu.
 */
export function toBulkItems(rows: ReviewRow[], includeAi = false): BulkItem[] {
  // A row named as a typical side (raita, naan, drinks) by an add-on the owner kept ticked becomes an add-on item too.
  const sides = new Set<string>();
  if (includeAi) {
    for (const r of rows) {
      if (!r.selected || !r.details) continue;
      for (const a of r.details.addOns) if (a.row && a.side && addOnState(a, rows).included) sides.add(a.row);
    }
  }
  return rows.filter((r) => r.selected).map((r) => {
    const variants = r.variants.map((v, i) => {
      const price = parsePrice(v.price) ?? 0;
      return { id: `v_${i + 1}`, name: v.name.trim(), price, price_override: price, sort_order: i };
    });
    const price = variants.length > 0 ? Math.min(...variants.map((v) => v.price)) : parsePrice(r.price) ?? 0;
    const d = includeAi ? r.details : null;
    const item: BulkItem = {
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
    // A side (raita, naan...) stays a normal dish the owner can see and delete; only the link to the main item is made. (It used to become a
    // hidden add-on item, which "Delete all" did not remove and which later showed up as "already in your menu".)
    if (!d) return item;

    const aliases = splitList(d.aliases);
    const ingredients = splitList(d.ingredients);
    const addOns = d.addOns.map((a) => addOnState(a, rows)).flatMap((s) => (s.included ? [s.payload] : []));
    const prep = /^\d{1,4}$/.test(d.prepTime.trim()) ? Number(d.prepTime.trim()) : null;
    return {
      ...item,
      description: item.description || d.description.trim(),
      aliases,
      ingredients,
      spice_level: d.spiceLevel || null,
      dietary_type: d.dietaryType || null,
      serving_size: d.servingSize.trim().slice(0, 100) || null,
      prep_time_minutes: prep,
      add_ons: addOns,
      aiDetails: { aliases, ingredients, variants, addOns },
    };
  });
}

/**
 * A stable key for one exact selection in one review session: retrying the same selection never adds twice; a changed selection
 * is a new request. The session part matters because the same photos re-uploaded within a day return the same import id: without
 * it, a second session (for example after deleting the items) replayed the first one and "added 0".
 */
export function idempotencyKeyFor(importId: string, items: unknown[], session = ''): string {
  const text = JSON.stringify(items);
  let hash = 5381;
  for (let i = 0; i < text.length; i++) hash = ((hash * 33) ^ text.charCodeAt(i)) >>> 0;
  return `menu_image_${importId}_${session ? `${session}_` : ''}${hash.toString(36)}`;
}

/** A short random id for one review session. */
export function newReviewSession(): string {
  return Math.random().toString(36).slice(2, 10);
}
