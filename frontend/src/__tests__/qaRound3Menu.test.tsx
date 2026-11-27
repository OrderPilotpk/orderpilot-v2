// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MenuPage } from '../features/catalog/MenuPage';
import { TouchCheckbox } from '../components/ui/touch-checkbox';
import * as catalogHook from '../hooks/useCatalog';

vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} });

const dish = (n: number) => ({
  id: `id-${n}`, name: `Dish ${n}`, categoryId: 'c1', categoryName: 'Burgers', description: '', isAvailable: true, price: 100 + n,
});

function renderPage() {
  vi.spyOn(catalogHook, 'useCatalog').mockReturnValue({
    items: [dish(1), dish(2)], categories: [{ id: 'c1', name: 'Burgers' }], isLoading: false, isError: false, error: null,
    refetch: vi.fn(), toggleAvailability: vi.fn(), deleteItemAsync: vi.fn(), bulkDeleteItems: vi.fn(),
  } as any);
  return render(<QueryClientProvider client={new QueryClient()}><MemoryRouter><MenuPage /></MemoryRouter></QueryClientProvider>);
}

afterEach(() => { cleanup(); vi.restoreAllMocks(); });

describe('Menu page: touch targets of at least 44 px', () => {
  it('the select boxes are 44 px targets (the drawn box stays small)', () => {
    renderPage();
    const boxes = [screen.getByLabelText('Select all dishes on this page'), screen.getByLabelText('Select Dish 1'), screen.getByLabelText('Select Dish 2')];
    for (const box of boxes) {
      expect(box.className).toMatch(/\bh-11\b/);
      expect(box.className).toMatch(/\bw-11\b/);
      expect(box.className).toMatch(/\bmin-h-11\b/);
    }
  });

  it('the availability switch and its label are 44 px tall targets', () => {
    renderPage();
    const toggle = screen.getByRole('switch', { name: 'Dish 1 available to order' });
    expect(toggle.className).toMatch(/\bh-11\b/);
    const label = screen.getAllByText('Available')[0];
    expect(label.className).toMatch(/\bmin-h-11\b/);
  });

  it('a checkbox still works as a checkbox', () => {
    const onChange = vi.fn();
    render(<TouchCheckbox aria-label="Pick" onChange={onChange} />);
    const input = screen.getByRole('checkbox', { name: 'Pick' }) as HTMLInputElement;
    fireEvent.click(input);
    expect(onChange).toHaveBeenCalledTimes(1);
    expect(input.checked).toBe(true);
  });
});
