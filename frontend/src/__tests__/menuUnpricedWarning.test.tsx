// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MenuPage } from '../features/catalog/MenuPage';
import * as catalogHook from '../hooks/useCatalog';

class ResizeObserverStub {
  observe() {}
  unobserve() {}
  disconnect() {}
}
vi.stubGlobal('ResizeObserver', ResizeObserverStub);

const base = { categoryId: 'c1', categoryName: 'Burgers', description: '', isAvailable: true };

function mockItems(items: any[]) {
  vi.spyOn(catalogHook, 'useCatalog').mockReturnValue({
    items,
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

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

describe('items without a price', () => {
  it('are named in a warning, because they will not be sold', () => {
    mockItems([
      { ...base, id: '1', name: 'Zinger Burger', price: 0 },
      { ...base, id: '2', name: 'Arabian Fillet Burger', price: 0 },
      { ...base, id: '3', name: 'Fries', price: 300 },
    ]);

    renderPage();

    const alert = screen.getByRole('alert');
    expect(alert.textContent).toContain('2 items have no price');
    expect(alert.textContent).toContain('Zinger Burger, Arabian Fillet Burger');
  });

  it('are not warned about when every dish has a price or a priced option', () => {
    mockItems([
      { ...base, id: '1', name: 'Pizza', price: 0, aiDetails: { aliases: [], ingredients: [], variants: [{ name: 'Large', price: 3000 }], addOns: [] } },
      { ...base, id: '2', name: 'Fries', price: 300 },
      { ...base, id: '3', name: 'Free napkin', price: 0, is_addon: true },
    ]);

    renderPage();

    expect(screen.queryByRole('alert')).toBeNull();
  });
});
