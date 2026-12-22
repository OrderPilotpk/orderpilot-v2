import { afterEach, describe, expect, it, vi } from 'vitest';
import { catalogApi, categoryKey } from '../api/catalog.api';
import * as httpModule from '../api/http';

describe('categoryKey: one category written two ways is one category', () => {
  it.each([
    ['Pizza', 'Pizzas'],
    ['PIZZA', ' pizza '],
    ['Burgers', 'Burger'],
    ['Sandwiches', 'Sandwich'],
    ['Desserts!', 'dessert'],
    ['Fast  Food', 'fast food'],
    ['Pizza & Pasta', 'Pizza and Pasta'.replace(' and ', ' & ')],
  ])('%s = %s', (a, b) => {
    expect(categoryKey(a)).toBe(categoryKey(b));
  });

  it('keeps different categories apart, and non-Latin names untouched', () => {
    expect(categoryKey('Pizza')).not.toBe(categoryKey('Pasta'));
    expect(categoryKey('Drinks')).not.toBe(categoryKey('Dessert'));
    expect(categoryKey('بریانی')).toBe('بریانی');
    expect(categoryKey('Glass')).toBe('glass');
  });
});

describe('bulk import reuses a category instead of creating a second spelling of it (owner report: Pizza and Pizzas)', () => {
  afterEach(() => vi.restoreAllMocks());

  function setup(existing: Array<{ id: string; name: string }>) {
    const created: string[] = [];
    let sent: any = null;
    vi.spyOn(httpModule, 'apiClient').mockImplementation(async (endpoint: string, options?: any) => {
      if (endpoint === '/restaurant/menu/categories' && !options) {
        return { data: [...existing, ...created.map((n, i) => ({ id: `new${i}`, name: n }))].map((c) => ({ ...c, sort_order: 1, items_count: 0 })) } as any;
      }
      if (endpoint === '/restaurant/menu/categories') {
        const name = JSON.parse(options.body).name as string;
        created.push(name);
        return { data: { id: `new${created.length - 1}`, name, sort_order: 1 } } as any;
      }
      if (endpoint === '/restaurant/menu/bulk-import') {
        sent = JSON.parse(options.body);
        return { data: { items: [] } } as any;
      }
      return { data: {} } as any;
    });
    return { created, sent: () => sent };
  }

  it('maps "Pizzas" onto the existing "Pizza" and creates nothing', async () => {
    const s = setup([{ id: 'c-pizza', name: 'Pizza' }]);
    await catalogApi.bulkImportItems([{ name: 'Tikka Pizza', price: 900, categoryName: 'Pizzas' }] as any, 'k1');
    expect(s.created).toEqual([]);
    expect(s.sent().items[0].category_id).toBe('c-pizza');
  });

  it('removes a category this import created when none of its items were added (the server skipped them)', async () => {
    const deleted: string[] = [];
    vi.spyOn(httpModule, 'apiClient').mockImplementation(async (endpoint: string, options?: any) => {
      if (endpoint === '/restaurant/menu/categories' && !options) return { data: [] } as any;
      if (endpoint === '/restaurant/menu/categories') return { data: { id: `c-${JSON.parse(options.body).name}`, name: JSON.parse(options.body).name } } as any;
      if (endpoint === '/restaurant/menu/bulk-import') return { data: { items: [{ id: 'i1', name: 'Zinger', category_id: 'c-Burgers', price: 500 }] } } as any;
      if (String(endpoint).startsWith('/restaurant/menu/categories/') && options?.method === 'DELETE') { deleted.push(String(endpoint).split('/').pop()!); return { data: {} } as any; }
      return { data: {} } as any;
    });
    await catalogApi.bulkImportItems([
      { name: 'Zinger', price: 500, categoryName: 'Burgers' },
      { name: 'Existing Pizza', price: 900, categoryName: 'Pizzas' },
    ] as any, 'k3');
    expect(deleted).toEqual(['c-Pizzas']);
  });

  it('creates one category when the same import spells it two ways', async () => {
    const s = setup([]);
    await catalogApi.bulkImportItems([
      { name: 'Tikka Pizza', price: 900, categoryName: 'Pizza' },
      { name: 'Fajita Pizza', price: 950, categoryName: 'Pizzas' },
      { name: 'Zinger', price: 500, categoryName: 'Burgers' },
    ] as any, 'k2');
    expect(s.created).toEqual(['Pizza', 'Burgers']);
    const ids = s.sent().items.map((i: any) => i.category_id);
    expect(ids[0]).toBe(ids[1]);
    expect(ids[2]).not.toBe(ids[0]);
  });
});
