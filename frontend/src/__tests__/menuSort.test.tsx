// @vitest-environment jsdom
import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MenuPage } from '../features/catalog/MenuPage';
import * as catalogHook from '../hooks/useCatalog';
import * as dealsHook from '../hooks/useDeals';

/**
 * Sorting the dish list. "Newest first" used to keep the API order, which is by position and name, so a new dish landed in the
 * alphabet instead of on top.
 */
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn(), info: vi.fn(), custom: vi.fn() } }));

class ResizeObserverStub {
  observe() {}
  unobserve() {}
  disconnect() {}
}
vi.stubGlobal('ResizeObserver', ResizeObserverStub);

const CATEGORIES = [
  { id: 'cat_all', name: 'All Items', itemCount: 4, sortOrder: 0 },
  { id: 'c1', name: 'Burgers', itemCount: 2, sortOrder: 1 },
  { id: 'c2', name: 'Karahi', itemCount: 2, sortOrder: 2 },
];

const item = (id: string, name: string, cat: 'c1' | 'c2', price: number, created: string, extra: Record<string, unknown> = {}) => ({
  id, name, categoryId: cat, categoryName: cat === 'c1' ? 'Burgers' : 'Karahi', description: '', isAvailable: true, price,
  created_at: created, aiDetails: { aliases: [], ingredients: [], variants: [], addOns: [] }, ...extra,
});

// API order: by position, then name (Apple, Beef, Chicken, Zinger), never by date.
const ITEMS = [
  item('a', 'Apple Burger', 'c1', 500, '2026-12-01T10:00:00Z'),
  item('b', 'Beef Karahi', 'c2', 0, '2026-12-10T10:00:00Z', {
    aiDetails: { aliases: [], ingredients: [], variants: [{ id: 'v1', name: 'Half', price: 900 }, { id: 'v2', name: 'Full', price: 1700 }], addOns: [] },
  }),
  item('c', 'Chicken Karahi', 'c2', 1200, '2026-12-05T10:00:00Z', { isAvailable: false }),
  item('z', 'Zinger Burger', 'c1', 650, '2026-12-22T09:00:00Z'),
];

function mockCatalog() {
  vi.spyOn(catalogHook, 'useCatalog').mockReturnValue({
    items: ITEMS, categories: CATEGORIES, isLoading: false, isError: false, error: null, refetch: vi.fn(), toggleAvailability: vi.fn(),
    deleteItemAsync: vi.fn(), bulkDeleteItems: vi.fn(), bulkDeleteCategories: vi.fn(),
  } as any);
}

const wrap = (node: React.ReactNode) =>
  render(
    <QueryClientProvider client={new QueryClient()}>
      <MemoryRouter>{node}</MemoryRouter>
    </QueryClientProvider>,
  );

beforeEach(() => {
  vi.spyOn(dealsHook, 'useDeals').mockReturnValue({
    deals: [], groups: [], isLoading: false, isError: false, error: null, refetch: vi.fn(),
    createDealAsync: vi.fn(), isCreating: false, updateDealAsync: vi.fn(), isUpdating: false, deleteDealAsync: vi.fn(), bulkDeleteDeals: vi.fn(),
    toggleAvailability: vi.fn(), createGroupAsync: vi.fn(), renameGroupAsync: vi.fn(), deleteGroupAsync: vi.fn(),
  } as any);
});
afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

const order = () =>
  screen.getAllByRole('checkbox').map((c) => c.getAttribute('aria-label') ?? '').filter((l) => l.startsWith('Select ') && !l.startsWith('Select all')).map((l) => l.slice(7));

const sortBy = (value: string) => fireEvent.change(screen.getByTestId('menu-sort'), { target: { value } });

describe('menu sort', () => {
  it('newest first puts the dish added last on top', () => {
    mockCatalog();
    wrap(<MenuPage />);
    expect(order()).toEqual(['Zinger Burger', 'Beef Karahi', 'Chicken Karahi', 'Apple Burger']);
  });

  it('name A to Z and Z to A', () => {
    mockCatalog();
    wrap(<MenuPage />);
    sortBy('name-asc');
    expect(order()).toEqual(['Apple Burger', 'Beef Karahi', 'Chicken Karahi', 'Zinger Burger']);
    sortBy('name-desc');
    expect(order()).toEqual(['Zinger Burger', 'Chicken Karahi', 'Beef Karahi', 'Apple Burger']);
  });

  it('price sorts a dish sold by size at its cheapest size', () => {
    mockCatalog();
    wrap(<MenuPage />);
    sortBy('price-asc');
    expect(order()).toEqual(['Apple Burger', 'Zinger Burger', 'Beef Karahi', 'Chicken Karahi']);
    sortBy('price-desc');
    expect(order()).toEqual(['Chicken Karahi', 'Beef Karahi', 'Zinger Burger', 'Apple Burger']);
  });

  it('category, then name inside it', () => {
    mockCatalog();
    wrap(<MenuPage />);
    sortBy('category-asc');
    expect(order()).toEqual(['Apple Burger', 'Zinger Burger', 'Beef Karahi', 'Chicken Karahi']);
  });

  it('sold out first and available first', () => {
    mockCatalog();
    wrap(<MenuPage />);
    sortBy('stock-asc');
    expect(order()[0]).toBe('Chicken Karahi');
    sortBy('stock-desc');
    expect(order()[3]).toBe('Chicken Karahi');
  });

  it('a category filter keeps the sort', () => {
    mockCatalog();
    wrap(<MenuPage />);
    fireEvent.change(screen.getByTestId('menu-category-select'), { target: { value: 'c1' } });
    expect(order()).toEqual(['Zinger Burger', 'Apple Burger']);
  });
});
