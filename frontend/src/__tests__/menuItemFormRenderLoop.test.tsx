// @vitest-environment jsdom
import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, renderHook } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MenuItemForm } from '../features/catalog/MenuItemForm';
import { useCatalog } from '../hooks/useCatalog';
import { catalogApi } from '../api/catalog.api';

class ResizeObserverStub {
  observe() {}
  unobserve() {}
  disconnect() {}
}
vi.stubGlobal('ResizeObserver', ResizeObserverStub);

function withClient(children: React.ReactNode) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

  return <QueryClientProvider client={client}>{children}</QueryClientProvider>;
}

beforeEach(() => {
  // The menu never answers (a slow network, or an error): `data` stays undefined, which is exactly when the loop happened.
  vi.spyOn(catalogApi, 'getMenuItems').mockReturnValue(new Promise(() => {}) as never);
  vi.spyOn(catalogApi, 'getCategories').mockReturnValue(new Promise(() => {}) as never);
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

describe('Menu item form: no render loop while the catalog is loading', () => {
  it('useCatalog returns the SAME empty arrays on every render until data arrives', () => {
    const wrapper = ({ children }: { children: React.ReactNode }) => withClient(children);
    const { result, rerender } = renderHook(() => useCatalog(), { wrapper: ({ children }) => withClient(wrapper({ children })) });
    const first = result.current;
    rerender();
    // An identity change here is what made the form's reset effect run, set state and render again, forever.
    expect(result.current.items).toBe(first.items);
    expect(result.current.categories).toBe(first.categories);
    expect(first.items).toEqual([]);
    expect(first.categories).toEqual([]);
  });

  it('opening the form for a new dish while the menu is still loading does not trigger "Maximum update depth exceeded"', () => {
    const errors: string[] = [];
    vi.spyOn(console, 'error').mockImplementation((...args: unknown[]) => {
      errors.push(args.map(String).join(' '));
    });
    render(withClient(<MenuItemForm isOpen initialItem={null} onClose={() => undefined} />));

    expect(errors.filter((message) => /Maximum update depth exceeded/i.test(message))).toEqual([]);
  });
});
