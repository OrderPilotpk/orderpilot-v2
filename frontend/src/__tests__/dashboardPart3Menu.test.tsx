// @vitest-environment jsdom
import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MenuPage, itemMetaLine, itemPriceText } from '../features/catalog/MenuPage';
import { MenuItemForm } from '../features/catalog/MenuItemForm';
import * as catalogHook from '../hooks/useCatalog';
import * as dealsHook from '../hooks/useDeals';

/**
 * Part 3 of the dashboard redesign: the menu. A menu board the owner can edit fast on a phone: one primary action, the other tools in
 * one menu, dishes as ruled rows (never a wide table), an editor sheet with Save pinned and errors next to the fields, and only the
 * editor that is open is mounted.
 */
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn(), info: vi.fn() } }));

class ResizeObserverStub {
  observe() {}
  unobserve() {}
  disconnect() {}
}
vi.stubGlobal('ResizeObserver', ResizeObserverStub);

const CATEGORIES = [
  { id: 'cat_all', name: 'All Items', itemCount: 3, sortOrder: 0 },
  { id: 'c1', name: 'Burgers', itemCount: 2, sortOrder: 1 },
  { id: 'c2', name: 'Drinks', itemCount: 1, sortOrder: 2 },
];

const ITEMS = [
  {
    id: 'i1', name: 'Zinger Burger', categoryId: 'c1', categoryName: 'Burgers', description: 'Crispy fillet', isAvailable: true, price: 650,
    aiDetails: { aliases: ['zinger'], ingredients: [], variants: [{ id: 'v1', name: 'Regular', price: 650 }, { id: 'v2', name: 'Large', price: 850 }], addOns: [{ id: 'a1', addon_item_id: 'i3', name: 'Mint Margarita', price: 250 }], spiceLevel: 'medium', prepTimeMinutes: 15 },
  },
  {
    id: 'i2', name: 'Family Karahi', categoryId: 'c1', categoryName: 'Burgers', description: '', isAvailable: false, price: 0,
    aiDetails: { aliases: [], ingredients: [], variants: [{ id: 'v3', name: 'Half', price: 1400 }, { id: 'v4', name: 'Full', price: 2600 }] },
  },
  { id: 'i3', name: 'Mint Margarita', categoryId: 'c2', categoryName: 'Drinks', description: '', isAvailable: true, price: 250, imageUrl: 'https://img.test/m.png' },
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
    deleteItemAsync: vi.fn(),
    bulkDeleteItems: vi.fn(),
    createItem: vi.fn().mockResolvedValue({ id: 'new' }),
    updateItem: vi.fn().mockResolvedValue({}),
    isCreatingItem: false,
    isUpdatingItem: false,
    ...overrides,
  };
  vi.spyOn(catalogHook, 'useCatalog').mockReturnValue(value as any);
  return value;
}

function mockDeals() {
  vi.spyOn(dealsHook, 'useDeals').mockReturnValue({
    deals: [], groups: [], isLoading: false, isError: false, error: null, refetch: vi.fn(),
    createDealAsync: vi.fn(), isCreating: false, updateDealAsync: vi.fn(), isUpdating: false, deleteDealAsync: vi.fn(), bulkDeleteDeals: vi.fn(),
    toggleAvailability: vi.fn(), createGroupAsync: vi.fn(), renameGroupAsync: vi.fn(), deleteGroupAsync: vi.fn(),
  } as any);
}

function renderPage() {
  return render(
    <QueryClientProvider client={new QueryClient()}>
      <MemoryRouter><MenuPage /></MemoryRouter>
    </QueryClientProvider>,
  );
}

beforeEach(() => {
  vi.clearAllMocks();
  mockDeals();
});
afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

describe('the menu header', () => {
  it('has one primary action, and every other tool sits in one menu', async () => {
    mockCatalog();
    renderPage();
    expect(screen.getByRole('heading', { name: 'Menu', level: 1 })).toBeTruthy();
    expect(screen.getByTestId('menu-add-item').textContent).toContain('Add item');
    // The old header had six competing buttons; none of those survive as page buttons.
    for (const old of ['Manage Deals', 'Manage Categories', 'Manage Add-ons', 'Import CSV', 'Upload Flyer', 'Add Menu Item']) {
      expect(screen.queryByRole('button', { name: old })).toBeNull();
    }

    const more = screen.getByRole('button', { name: 'More menu tools' });
    fireEvent.keyDown(more, { key: 'Enter' });
    const list = await screen.findByTestId('menu-more-list');
    const labels = within(list).getAllByRole('menuitem').map((el) => el.textContent?.trim());
    expect(labels).toEqual(['Categories', 'Add-ons', 'Import from photos', 'Import from CSV', 'Upload a menu flyer']);
  });

  it('offers to remove categories that hold no item, and removes exactly those', async () => {
    const bulkDeleteCategories = vi.fn().mockResolvedValue(undefined);
    mockCatalog({ categories: [...CATEGORIES, { id: 'c9', name: 'Pizza', itemCount: 0, sortOrder: 3 }, { id: 'c8', name: 'Rolls', itemCount: 0, sortOrder: 4 }], bulkDeleteCategories });
    renderPage();
    fireEvent.keyDown(screen.getByRole('button', { name: 'More menu tools' }), { key: 'Enter' });
    const entry = await screen.findByTestId('menu-remove-empty-categories');
    expect(entry.textContent).toContain('Remove 2 empty categories');
    fireEvent.click(entry);
    await waitFor(() => expect(bulkDeleteCategories).toHaveBeenCalledWith(['c9', 'c8']));
  });

  it('does not offer it when every category has items', async () => {
    mockCatalog({ bulkDeleteCategories: vi.fn() });
    renderPage();
    fireEvent.keyDown(screen.getByRole('button', { name: 'More menu tools' }), { key: 'Enter' });
    await screen.findByTestId('menu-more-list');
    expect(screen.queryByTestId('menu-remove-empty-categories')).toBeNull();
  });

  it('summarises the menu in one line from real counts', () => {
    mockCatalog();
    renderPage();
    expect(screen.getByTestId('menu-summary').textContent).toBe('3 dishes in 2 categories · 1 sold out');
  });
});

describe('dish rows', () => {
  it('are a ruled list on every screen size, never a table', () => {
    mockCatalog();
    const { container } = renderPage();
    expect(container.querySelector('table')).toBeNull();
    expect(screen.getAllByTestId('menu-row')).toHaveLength(3);
  });

  it('say sizes, add-ons, spice and prep time in one quiet line, and price sizes-only dishes from the cheapest size', () => {
    expect(itemMetaLine(ITEMS[0] as any, true)).toBe('Burgers · 2 sizes · 1 add-on · Medium · 15 min');
    expect(itemMetaLine(ITEMS[0] as any, false)).toBe('2 sizes · 1 add-on · Medium · 15 min');
    expect(itemPriceText(ITEMS[0] as any)).toBe('PKR 650');
    expect(itemPriceText(ITEMS[1] as any)).toBe('From PKR 1,400');
    expect(itemPriceText({ ...ITEMS[1], aiDetails: { variants: [] } } as any)).toBe('No price');
  });

  it('show a picture only when the dish has one', () => {
    mockCatalog();
    renderPage();
    const rows = screen.getAllByTestId('menu-row');
    expect(rows[0].querySelector('img')).toBeNull();
    expect(rows[2].querySelector('img')?.getAttribute('src')).toBe('https://img.test/m.png');
  });

  it('has an availability switch named after the dish, with a 44px tap area, that calls the same API', () => {
    const catalog = mockCatalog();
    renderPage();
    const sw = screen.getByRole('switch', { name: 'Zinger Burger available to order' });
    expect(sw.className).toMatch(/\bh-11\b/); // the control itself is 44px tall (the drawn track inside stays 24px)
    fireEvent.click(sw);
    expect(catalog.toggleAvailability).toHaveBeenCalledWith('i1', false);
    expect(screen.getByRole('switch', { name: 'Family Karahi available to order' }).getAttribute('aria-checked')).toBe('false');
  });

  it('has named row actions: edit and delete per dish, and a select box per dish', () => {
    mockCatalog();
    renderPage();
    expect(screen.getByRole('button', { name: 'Edit Zinger Burger' })).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Delete Zinger Burger' })).toBeTruthy();
    expect(screen.getByRole('checkbox', { name: 'Select Zinger Burger' })).toBeTruthy();
  });

  it('counts the categories on "All categories" and the dishes on each category', () => {
    mockCatalog();
    renderPage();
    expect(screen.queryByTestId('menu-categories')).toBeNull();
    const select = screen.getByTestId('menu-category-select') as HTMLSelectElement;
    const options = within(select).getAllByRole('option').map((o) => o.textContent);
    expect(options).toEqual(['All categories (2)', 'Burgers (2)', 'Drinks (1)']);
    fireEvent.change(select, { target: { value: 'c1' } });
    expect(select.value).toBe('c1');
  });

  it('keeps the same sorting choices in words, and sorts by price', () => {
    mockCatalog();
    renderPage();
    fireEvent.change(screen.getByTestId('menu-sort'), { target: { value: 'price-desc' } });
    const names = screen.getAllByTestId('menu-row').map((r) => r.querySelector('p')?.textContent);
    // Family Karahi is sold by size only ("From Rs 1,400"): it sorts at its cheapest size, not as 0.
    expect(names).toEqual(['Family Karahi', 'Zinger Burger', 'Mint Margarita']);
  });
});

describe('empty states', () => {
  it('an empty menu says what to do, with the two ways to start', () => {
    mockCatalog({ items: [], categories: [CATEGORIES[0]] });
    renderPage();
    const empty = screen.getByTestId('menu-empty');
    expect(empty.textContent).toContain('Your menu is empty');
    expect(within(empty).getByRole('button', { name: 'Add item' })).toBeTruthy();
    expect(within(empty).getByRole('button', { name: 'Import from CSV' })).toBeTruthy();
  });

  it('a search with no match says so and offers to clear it', () => {
    mockCatalog();
    renderPage();
    fireEvent.change(screen.getByLabelText('Search dishes'), { target: { value: 'nihari' } });
    const none = screen.getByTestId('menu-no-match');
    expect(none.textContent).toContain('No dish matches "nihari".');
    fireEvent.click(within(none).getByRole('button', { name: 'Clear search' }));
    expect(screen.getAllByTestId('menu-row')).toHaveLength(3);
  });
});

describe('only one editor is mounted at a time', () => {
  it('the dish view does not mount the deal editor, and the item sheet is mounted only while open', () => {
    mockCatalog();
    renderPage();
    expect(screen.queryByPlaceholderText('e.g. Midnight Deal 1, Family Feast Combo')).toBeNull();
    expect(screen.queryByTestId('menu-item-sheet')).toBeNull();

    fireEvent.click(screen.getByTestId('menu-add-item'));
    expect(screen.getByTestId('menu-item-sheet')).toBeTruthy();
    expect(screen.queryByPlaceholderText('e.g. Midnight Deal 1, Family Feast Combo')).toBeNull();
  });

  it('the deals view mounts the deal list (its editor opens on demand) and unmounts the dish list', () => {
    mockCatalog();
    renderPage();
    fireEvent.click(screen.getByRole('tab', { name: 'Deals' }));
    expect(screen.getByTestId('deals-page')).toBeTruthy();
    expect(screen.queryByTestId('menu-list')).toBeNull();
    expect(screen.queryByTestId('menu-add-item')).toBeNull();
    // The deal editor is not mounted until the owner asks for it, and then only it.
    expect(screen.queryByPlaceholderText('e.g. Midnight Deal 1, Family Feast Combo')).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'New deal' }));
    expect(screen.getByPlaceholderText('e.g. Midnight Deal 1, Family Feast Combo')).toBeTruthy();
    expect(screen.queryByTestId('menu-item-sheet')).toBeNull();
  });
});

describe('the dish editor sheet', () => {
  function renderForm(item: any = null) {
    return render(
      <QueryClientProvider client={new QueryClient()}>
        <MenuItemForm initialItem={item} isOpen onClose={vi.fn()} />
      </QueryClientProvider>,
    );
  }

  it('keeps Save outside the scrolling form, pinned at the bottom', () => {
    mockCatalog();
    renderForm();
    const actions = screen.getByTestId('menu-item-actions');
    const form = document.querySelector('form')!;
    expect(form.contains(actions)).toBe(false);
    expect(form.className).toMatch(/overflow-y-auto/);
    expect(actions.className).toMatch(/shrink-0/);
    const save = within(actions).getByRole('button', { name: 'Save item' });
    expect((save as HTMLButtonElement).disabled).toBe(false); // never silently disabled
    expect(save.getAttribute('form')).toBe(form.id);
  });

  it('says what is missing next to each field and at Save, focuses the first problem, and saves nothing', async () => {
    const catalog = mockCatalog();
    renderForm();
    fireEvent.click(screen.getByTestId('menu-item-save'));

    const name = screen.getByLabelText('Name');
    expect(name.getAttribute('aria-invalid')).toBe('true');
    expect(document.getElementById(name.getAttribute('aria-describedby')!)?.textContent).toBe('Add the dish name.');
    expect(screen.getByLabelText('Price').getAttribute('aria-invalid')).toBe('true');
    const problems = screen.getByTestId('menu-item-problems');
    expect(problems.getAttribute('role')).toBe('alert');
    expect(problems.textContent).toContain('Add the dish name.');
    expect(problems.textContent).toContain('Add the price in PKR.');
    expect(document.activeElement).toBe(name);
    expect(catalog.createItem).not.toHaveBeenCalled();

    // Fixing a field clears its message.
    fireEvent.change(name, { target: { value: 'Chicken Roll' } });
    expect(screen.getByLabelText('Name').getAttribute('aria-invalid')).toBe('false');
  });

  it('saves the same payload as before once the fields are filled', async () => {
    const catalog = mockCatalog();
    renderForm();
    fireEvent.change(screen.getByLabelText('Name'), { target: { value: 'Chicken Roll' } });
    fireEvent.change(screen.getByLabelText('Price'), { target: { value: '300' } });
    fireEvent.click(screen.getByTestId('menu-item-save'));
    await waitFor(() => expect(catalog.createItem).toHaveBeenCalledTimes(1));
    expect(catalog.createItem.mock.calls[0][0]).toMatchObject({ name: 'Chicken Roll', categoryId: 'c1', categoryName: 'Burgers', price: 300, isAvailable: true });
  });

  it('groups the form into sections and names every size and add-on control', () => {
    mockCatalog();
    renderForm(ITEMS[0]);
    for (const title of ['Basics', 'Price and sizes', 'Add-ons', 'Picture']) {
      expect(screen.getByRole('heading', { name: title })).toBeTruthy();
    }
    expect(screen.getByLabelText('Size 1 name')).toBeTruthy();
    expect(screen.getByLabelText('Size 2 price')).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Remove size Large' })).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Remove Mint Margarita' })).toBeTruthy();
    expect(screen.getByRole('switch', { name: 'Available to order' })).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Save changes' })).toBeTruthy();
  });

  it('uses only a single category dropdown even when a catalog has many categories', () => {
    const manyCategories = [
      { id: 'cat_all', name: 'All' },
      ...Array.from({ length: 12 }, (_, idx) => ({ id: `cat_${idx}`, name: `Category ${idx + 1}` })),
    ];
    mockCatalog({ categories: manyCategories });
    renderPage();
    expect(screen.queryByTestId('menu-categories')).toBeNull();
    const selects = screen.getAllByTestId('menu-category-select') as HTMLSelectElement[];
    expect(selects).toHaveLength(1);
    const select = selects[0];
    expect(within(select).getByRole('option', { name: 'All categories (12)' })).toBeTruthy();
    fireEvent.change(select, { target: { value: 'cat_3' } });
    expect(select.value).toBe('cat_3');
  });
});
