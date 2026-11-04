// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MenuPage, MENU_PAGE_SIZE } from '../features/catalog/MenuPage';
import { pageNumbers } from '../components/shared/ListPagination';
import * as catalogHook from '../hooks/useCatalog';

class ResizeObserverStub {
  observe() {}
  unobserve() {}
  disconnect() {}
}
vi.stubGlobal('ResizeObserver', ResizeObserverStub);

const dish = (n: number, extra: Record<string, unknown> = {}) => ({
  id: `id-${n}`,
  name: `Dish ${String(n).padStart(2, '0')}`,
  categoryId: 'c1',
  categoryName: 'Burgers',
  description: '',
  isAvailable: true,
  price: 100 + n,
  ...extra,
});

function mockItems(count: number) {
  vi.spyOn(catalogHook, 'useCatalog').mockReturnValue({
    items: Array.from({ length: count }, (_, i) => dish(i + 1)),
    categories: [{ id: 'c1', name: 'Burgers' }],
    isLoading: false,
    isError: false,
    error: null,
    refetch: vi.fn(),
    toggleAvailability: vi.fn(),
    deleteItemAsync: vi.fn(),
    bulkDeleteItems: vi.fn(),
  } as any);
}

function renderPage() {
  return render(
    <QueryClientProvider client={new QueryClient()}>
      <MemoryRouter><MenuPage /></MemoryRouter>
    </QueryClientProvider>
  );
}

const shown = () => screen.queryAllByText(/^Dish \d\d$/).map((e) => e.textContent);

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

describe('menu page pagination', () => {
  it('shows ten dishes at a time', () => {
    mockItems(25);

    renderPage();

    expect(MENU_PAGE_SIZE).toBe(10);
    expect(shown()).toHaveLength(10);
    expect(shown()[0]).toBe('Dish 01');
    expect(screen.getByRole('navigation', { name: 'Pagination' }).textContent).toContain('Showing 1–10 of 25');
  });

  it('moves between pages and shows the short last page', () => {
    mockItems(25);
    renderPage();

    fireEvent.click(screen.getByRole('button', { name: 'Next' }));
    expect(shown()[0]).toBe('Dish 11');
    expect(screen.getByRole('navigation', { name: 'Pagination' }).textContent).toContain('Showing 11–20 of 25');

    fireEvent.click(screen.getByRole('button', { name: 'Page 3' }));
    expect(shown()).toEqual(['Dish 21', 'Dish 22', 'Dish 23', 'Dish 24', 'Dish 25']);
    expect((screen.getByRole('button', { name: 'Next' }) as HTMLButtonElement).disabled).toBe(true);

    fireEvent.click(screen.getByRole('button', { name: 'Previous' }));
    expect(shown()[0]).toBe('Dish 11');
  });

  it('goes back to page 1 when the search changes', () => {
    mockItems(25);
    renderPage();
    fireEvent.click(screen.getByRole('button', { name: 'Page 2' }));

    fireEvent.change(screen.getByPlaceholderText('Search items or aliases...'), { target: { value: 'Dish' } });

    expect(shown()[0]).toBe('Dish 01');
    expect(screen.getByRole('navigation', { name: 'Pagination' }).textContent).toContain('Showing 1–10 of 25');
  });

  it('has no pagination bar when everything fits on one page', () => {
    mockItems(10);

    renderPage();

    expect(screen.queryByRole('navigation', { name: 'Pagination' })).toBeNull();
    expect(shown()).toHaveLength(10);
  });

  it('selects only the dishes on the page when "select all" is used', () => {
    mockItems(25);
    renderPage();

    fireEvent.click(screen.getAllByRole('checkbox')[0]);

    expect(screen.getByText('10 items selected')).toBeTruthy();
  });
});

describe('page numbers', () => {
  it('shows the ends and the neighbours with gaps', () => {
    expect(pageNumbers(1, 3)).toEqual([1, 2, 3]);
    expect(pageNumbers(8, 16)).toEqual([1, 'gap', 7, 8, 9, 'gap', 16]);
    expect(pageNumbers(2, 16)).toEqual([1, 2, 3, 'gap', 16]);
  });
});
