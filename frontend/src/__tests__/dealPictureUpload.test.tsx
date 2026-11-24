// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

import { DealsManagementSection } from '../features/catalog/DealsManagementSection';
import * as dealsHook from '../hooks/useDeals';
import * as catalogHook from '../hooks/useCatalog';
import { dealsApi } from '../api/deals.api';
import * as menuImage from '../lib/menuImage';

class ResizeObserverStub {
  observe() {}
  unobserve() {}
  disconnect() {}
}
vi.stubGlobal('ResizeObserver', ResizeObserverStub);

const shrunk = new File([new Uint8Array([1, 2, 3])], 'deal.jpg', { type: 'image/jpeg' });

const existingDeal = {
  id: 'deal-1',
  group_name: 'Special Deals',
  name: 'Family Combo',
  description: '',
  price: 1500,
  is_available: true,
  image_url: 'https://api.orderpilot.pk/api/v1/media/menu-deals/deal-1?v=abc',
  items: [{ id: 'di-1', menu_item_id: 'item-1', name: 'Zinger Burger', quantity: 2, price: 550 }],
  items_count: 1,
};

let createDealAsync: ReturnType<typeof vi.fn>;
let updateDealAsync: ReturnType<typeof vi.fn>;

function mockHooks(deals: any[]) {
  createDealAsync = vi.fn().mockResolvedValue({ id: 'new-deal' });
  updateDealAsync = vi.fn().mockResolvedValue({});
  vi.spyOn(dealsHook, 'useDeals').mockReturnValue({
    deals,
    groups: ['Special Deals'],
    isLoading: false,
    isError: false,
    error: null,
    refetch: vi.fn(),
    createDealAsync,
    isCreating: false,
    updateDealAsync,
    isUpdating: false,
    deleteDealAsync: vi.fn(),
    bulkDeleteDeals: vi.fn(),
    toggleAvailability: vi.fn(),
    createGroupAsync: vi.fn(),
    renameGroupAsync: vi.fn(),
    deleteGroupAsync: vi.fn(),
  } as any);
  vi.spyOn(catalogHook, 'useCatalog').mockReturnValue({
    categories: [],
    items: [{ id: 'item-1', name: 'Zinger Burger', price: 550, isAvailable: true, categoryName: 'Burgers' }],
  } as any);
}

beforeEach(() => {
  vi.spyOn(menuImage, 'prepareMenuImage').mockResolvedValue(shrunk);
  vi.stubGlobal('URL', Object.assign(URL, { createObjectURL: vi.fn(() => 'blob:preview'), revokeObjectURL: vi.fn() }));
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

function renderSection() {
  return render(
    <QueryClientProvider client={new QueryClient()}>
      <DealsManagementSection onBackToMenu={vi.fn()} />
    </QueryClientProvider>,
  );
}

describe('the picture of a deal', () => {
  it('can be chosen while creating a deal', () => {
    mockHooks([]);
    renderSection();
    // The list is the page; the editor opens from New deal.
    expect(screen.queryByRole('button', { name: 'Upload picture' })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'New deal' }));
    expect(screen.getByRole('button', { name: 'Upload picture' })).toBeTruthy();
  });

  it('is sent after a new deal is saved, to the new deal', async () => {
    mockHooks([]);
    const upload = vi.spyOn(dealsApi, 'uploadDealImage').mockResolvedValue('https://x/y');
    renderSection();
    fireEvent.click(screen.getByRole('button', { name: 'New deal' }));

    fireEvent.change(screen.getByPlaceholderText('e.g. Midnight Deal 1, Family Feast Combo'), { target: { value: 'Lunch Box' } });
    fireEvent.change(screen.getByPlaceholderText('699'), { target: { value: '699' } });
    fireEvent.click(screen.getByRole('button', { name: /Add Item to Deal/i }));
    fireEvent.click(await screen.findByRole('button', { name: /Add$/ }));
    fireEvent.change(screen.getByTestId('deal-image-input'), { target: { files: [new File(['x'], 'lunch.png', { type: 'image/png' })] } });
    await waitFor(() => expect(screen.getByRole('button', { name: 'Replace picture' })).toBeTruthy());

    fireEvent.click(screen.getByRole('button', { name: /Save & Publish Deal/i }));

    await waitFor(() => expect(createDealAsync).toHaveBeenCalled());
    // the picture is not part of the deal data, it is uploaded separately once the deal has an id
    expect(createDealAsync.mock.calls[0][0]).not.toHaveProperty('image_url');
    await waitFor(() => expect(upload).toHaveBeenCalledWith('new-deal', shrunk));
  });

  it('shows the current picture when editing, and can replace it', async () => {
    mockHooks([existingDeal]);
    const upload = vi.spyOn(dealsApi, 'uploadDealImage').mockResolvedValue('https://x/y');
    renderSection();

    fireEvent.click(screen.getByRole('button', { name: 'Edit Family Combo' }));
    // The editor is a sheet (rendered in a portal), so look in the whole document.
    await waitFor(() => expect(document.querySelector(`img[src="${existingDeal.image_url}"]`)).not.toBeNull());

    fireEvent.change(screen.getByTestId('deal-image-input'), { target: { files: [new File(['x'], 'new.png', { type: 'image/png' })] } });
    await waitFor(() => expect(screen.getByRole('button', { name: 'Replace picture' })).toBeTruthy());
    fireEvent.click(screen.getByRole('button', { name: /Update Deal Offer/i }));

    await waitFor(() => expect(updateDealAsync).toHaveBeenCalled());
    await waitFor(() => expect(upload).toHaveBeenCalledWith('deal-1', shrunk));
  });

  it('can be removed from a deal', async () => {
    mockHooks([existingDeal]);
    const remove = vi.spyOn(dealsApi, 'deleteDealImage').mockResolvedValue(null);
    renderSection();

    fireEvent.click(screen.getByRole('button', { name: 'Edit Family Combo' }));
    fireEvent.click(await screen.findByText('Remove', { selector: 'button' }));
    fireEvent.click(screen.getByRole('button', { name: /Update Deal Offer/i }));

    await waitFor(() => expect(remove).toHaveBeenCalledWith('deal-1'));
  });

  it('does not touch the picture when none was changed', async () => {
    mockHooks([existingDeal]);
    const upload = vi.spyOn(dealsApi, 'uploadDealImage').mockResolvedValue('x');
    const remove = vi.spyOn(dealsApi, 'deleteDealImage').mockResolvedValue(null);
    renderSection();

    fireEvent.click(screen.getByRole('button', { name: 'Edit Family Combo' }));
    fireEvent.click(await screen.findByRole('button', { name: /Update Deal Offer/i }));

    await waitFor(() => expect(updateDealAsync).toHaveBeenCalled());
    expect(upload).not.toHaveBeenCalled();
    expect(remove).not.toHaveBeenCalled();
  });

  it('a failed picture does not undo the saved deal, and says so', async () => {
    mockHooks([]);
    vi.spyOn(dealsApi, 'uploadDealImage').mockRejectedValue(new Error('The picture is larger than 5 MB.'));
    renderSection();
    fireEvent.click(screen.getByRole('button', { name: 'New deal' }));

    fireEvent.change(screen.getByPlaceholderText('e.g. Midnight Deal 1, Family Feast Combo'), { target: { value: 'Lunch Box' } });
    fireEvent.change(screen.getByPlaceholderText('699'), { target: { value: '699' } });
    fireEvent.click(screen.getByRole('button', { name: /Add Item to Deal/i }));
    fireEvent.click(await screen.findByRole('button', { name: /Add$/ }));
    fireEvent.change(screen.getByTestId('deal-image-input'), { target: { files: [new File(['x'], 'big.png', { type: 'image/png' })] } });
    await waitFor(() => expect(screen.getByRole('button', { name: 'Replace picture' })).toBeTruthy());
    fireEvent.click(screen.getByRole('button', { name: /Save & Publish Deal/i }));

    await waitFor(() => expect(createDealAsync).toHaveBeenCalled());
    await screen.findByText(/The deal was saved, but its picture was not/);
  });
});
