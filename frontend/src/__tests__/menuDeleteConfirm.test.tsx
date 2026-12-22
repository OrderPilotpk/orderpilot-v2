// @vitest-environment jsdom
import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { toast } from 'sonner';
import { MenuPage } from '../features/catalog/MenuPage';
import { CategoryFormModal } from '../features/catalog/CategoryFormModal';
import { AddOnsManagementModal } from '../features/catalog/AddOnsManagementModal';
import { catalogApi } from '../api/catalog.api';
import * as catalogHook from '../hooks/useCatalog';
import * as dealsHook from '../hooks/useDeals';

/**
 * Deleting on the menu asks first and then deletes at once. It used to wait ten seconds for an undo, so a refresh in those seconds
 * cancelled it and the dish, add-on or category came back; and an add-on item was only unlinked, never deleted.
 */
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn(), info: vi.fn(), custom: vi.fn() } }));

class ResizeObserverStub {
  observe() {}
  unobserve() {}
  disconnect() {}
}
vi.stubGlobal('ResizeObserver', ResizeObserverStub);

const CATEGORIES = [
  { id: 'cat_all', name: 'All Items', itemCount: 13, sortOrder: 0 },
  { id: 'c1', name: 'Burgers', itemCount: 12, sortOrder: 1 },
  { id: 'c2', name: 'Sides', itemCount: 1, sortOrder: 2 },
];

const dish = (n: number) => ({
  id: `d${n}`, name: `Burger ${n}`, categoryId: 'c1', categoryName: 'Burgers', description: '', isAvailable: true, price: 500 + n,
  aiDetails: { aliases: [], ingredients: [], variants: [], addOns: [] },
});

const ITEMS = [
  ...Array.from({ length: 12 }, (_, i) => dish(i + 1)),
  { id: 'f1', name: 'French Fries', categoryId: 'c2', categoryName: 'Sides', description: '', isAvailable: true, price: 150, is_addon: true },
];

function mockCatalog(overrides: Record<string, unknown> = {}) {
  const value = {
    items: ITEMS,
    categories: CATEGORIES,
    isLoading: false,
    isError: false,
    error: null,
    refetch: vi.fn(),
    toggleAvailability: vi.fn(),
    deleteItemAsync: vi.fn().mockResolvedValue(undefined),
    bulkDeleteItems: vi.fn().mockResolvedValue(undefined),
    bulkDeleteCategories: vi.fn().mockResolvedValue(undefined),
    deleteCategoryAsync: vi.fn().mockResolvedValue(undefined),
    createCategory: vi.fn(),
    updateCategory: vi.fn(),
    ...overrides,
  };
  vi.spyOn(catalogHook, 'useCatalog').mockReturnValue(value as any);
  return value;
}

const wrap = (node: React.ReactNode) =>
  render(
    <QueryClientProvider client={new QueryClient()}>
      <MemoryRouter>{node}</MemoryRouter>
    </QueryClientProvider>,
  );

beforeEach(() => {
  vi.clearAllMocks();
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

describe('menu page', () => {
  it('asks before deleting one dish and deletes it at once on confirm', async () => {
    const catalog = mockCatalog();
    wrap(<MenuPage />);
    fireEvent.click(screen.getByRole('button', { name: 'Delete Burger 1' }));
    expect(screen.getByText('Delete "Burger 1"?')).toBeTruthy();
    expect(catalog.deleteItemAsync).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole('button', { name: /Delete permanently/ }));
    await waitFor(() => expect(catalog.deleteItemAsync).toHaveBeenCalledWith('d1'));
    expect(toast.custom).not.toHaveBeenCalled();
  });

  it('cancelling the warning deletes nothing', () => {
    const catalog = mockCatalog();
    wrap(<MenuPage />);
    fireEvent.click(screen.getByRole('button', { name: 'Delete Burger 2' }));
    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    expect(catalog.deleteItemAsync).not.toHaveBeenCalled();
    expect(screen.getByText('Burger 2')).toBeTruthy();
  });

  it('selects every dish on all pages and asks before deleting them', async () => {
    const catalog = mockCatalog();
    wrap(<MenuPage />);
    fireEvent.click(screen.getByRole('checkbox', { name: 'Select all dishes on this page' }));
    expect(screen.getByText('10 items selected')).toBeTruthy();
    fireEvent.click(screen.getByTestId('menu-select-all-pages'));
    expect(screen.getByText('12 items selected')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: /Delete selected \(12\)/ }));
    expect(screen.getByText('Delete 12 items?')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: /Delete permanently/ }));
    await waitFor(() => expect(catalog.bulkDeleteItems).toHaveBeenCalledTimes(1));
    expect(catalog.bulkDeleteItems.mock.calls[0][0]).toHaveLength(12);
  });

  it('"All categories" counts the categories', () => {
    mockCatalog();
    wrap(<MenuPage />);
    expect(screen.getByRole('option', { name: 'All categories (2)' })).toBeTruthy();
  });
});

describe('categories', () => {
  it('shows an add-on item in the count and names it instead of a delete that comes back', () => {
    const catalog = mockCatalog();
    wrap(<CategoryFormModal isOpen onClose={() => {}} />);
    expect(screen.getByText('0 dishes · 1 add-on')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Delete Sides' }));
    expect(toast.error).toHaveBeenCalledWith(expect.stringContaining('French Fries (add-on)'));
    expect(catalog.deleteCategoryAsync).not.toHaveBeenCalled();
  });

  it('asks before deleting an empty category and deletes it at once', async () => {
    const catalog = mockCatalog({ categories: [...CATEGORIES, { id: 'c3', name: 'Salad', itemCount: 0, sortOrder: 3 }] });
    wrap(<CategoryFormModal isOpen onClose={() => {}} />);
    fireEvent.click(screen.getByRole('button', { name: 'Delete Salad' }));
    expect(screen.getByText('Delete the category "Salad"?')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: /Delete permanently/ }));
    await waitFor(() => expect(catalog.deleteCategoryAsync).toHaveBeenCalledWith('c3'));
  });
});

describe('add-ons', () => {
  it('deleting an add-on item deletes the item, not only its links', async () => {
    mockCatalog();
    const del = vi.spyOn(catalogApi, 'deleteMenuItem').mockResolvedValue(undefined);
    const detach = vi.spyOn(catalogApi, 'detachAddOn').mockResolvedValue(undefined);
    wrap(<AddOnsManagementModal isOpen onClose={() => {}} />);
    fireEvent.click(screen.getByRole('button', { name: 'Delete add-on French Fries' }));
    expect(screen.getByText('Delete add-on "French Fries"?')).toBeTruthy();
    expect(del).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole('button', { name: /Delete permanently/ }));
    await waitFor(() => expect(del).toHaveBeenCalledWith('f1'));
    expect(detach).not.toHaveBeenCalled();
  });
});
