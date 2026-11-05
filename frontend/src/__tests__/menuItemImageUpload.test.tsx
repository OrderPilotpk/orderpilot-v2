// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MenuItemForm } from '../features/catalog/MenuItemForm';
import * as catalogHook from '../hooks/useCatalog';
import { catalogApi } from '../api/catalog.api';
import * as menuImage from '../lib/menuImage';
import { MENU_IMAGE_MAX_SOURCE_BYTES, fitWithin, prepareMenuImage } from '../lib/menuImage';

class ResizeObserverStub {
  observe() {}
  unobserve() {}
  disconnect() {}
}
vi.stubGlobal('ResizeObserver', ResizeObserverStub);

const shrunk = new File([new Uint8Array([1, 2, 3])], 'dish.jpg', { type: 'image/jpeg' });

const existing = {
  id: 'item-1',
  name: 'Zinger Burger',
  categoryId: 'c1',
  categoryName: 'Burgers',
  description: 'Crispy',
  price: 550,
  isAvailable: true,
  imageUrl: 'https://api.orderpilot.pk/api/v1/media/menu-items/item-1?v=abc',
};

let createItem: ReturnType<typeof vi.fn>;
let updateItem: ReturnType<typeof vi.fn>;

beforeEach(() => {
  createItem = vi.fn().mockResolvedValue({ id: 'new-1' });
  updateItem = vi.fn().mockResolvedValue({});
  vi.spyOn(catalogHook, 'useCatalog').mockReturnValue({
    categories: [{ id: 'c1', name: 'Burgers' }],
    items: [existing],
    createItem,
    updateItem,
    isCreatingItem: false,
    isUpdatingItem: false,
  } as any);
  vi.spyOn(menuImage, 'prepareMenuImage').mockResolvedValue(shrunk);
  vi.stubGlobal('URL', Object.assign(URL, { createObjectURL: vi.fn(() => 'blob:preview'), revokeObjectURL: vi.fn() }));
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

function renderForm(initialItem: any = null) {
  return render(
    <QueryClientProvider client={new QueryClient()}>
      <MenuItemForm initialItem={initialItem} isOpen onClose={vi.fn()} />
    </QueryClientProvider>
  );
}

describe('the picture of a dish', () => {
  it('is uploaded, there is no link box any more', () => {
    renderForm();

    expect(screen.queryByText('Image URL')).toBeNull();
    expect(screen.queryByPlaceholderText(/unsplash/i)).toBeNull();
    expect(screen.getByRole('button', { name: 'Upload picture' })).toBeTruthy();
  });

  it('is sent after a new dish is saved, to the new dish', async () => {
    const upload = vi.spyOn(catalogApi, 'uploadMenuItemImage').mockResolvedValue('https://x/y');
    renderForm();

    fireEvent.change(screen.getByPlaceholderText('e.g. Chicken Biryani'), { target: { value: 'Chicken Roll' } });
    fireEvent.change(screen.getAllByRole('spinbutton')[0], { target: { value: '300' } });
    fireEvent.change(screen.getByTestId('menu-image-input'), { target: { files: [new File(['x'], 'roll.png', { type: 'image/png' })] } });
    await waitFor(() => expect(screen.getByRole('button', { name: 'Replace picture' })).toBeTruthy());
    fireEvent.click(screen.getByRole('button', { name: /save item|add item|create/i }));

    await waitFor(() => expect(createItem).toHaveBeenCalled());
    expect(createItem.mock.calls[0][0]).not.toHaveProperty('imageUrl');
    await waitFor(() => expect(upload).toHaveBeenCalledWith('new-1', shrunk));
  });

  it('shows the picture a dish has and can remove it', async () => {
    const remove = vi.spyOn(catalogApi, 'deleteMenuItemImage').mockResolvedValue(null);
    renderForm(existing);

    expect((screen.getByAltText('Dish picture') as HTMLImageElement).src).toContain('/api/v1/media/menu-items/item-1');
    fireEvent.click(screen.getByRole('button', { name: 'Remove' }));
    expect(screen.queryByAltText('Dish picture')).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: /save item|update|save changes/i }));

    await waitFor(() => expect(updateItem).toHaveBeenCalled());
    expect(updateItem.mock.calls[0][0].updates).not.toHaveProperty('imageUrl');
    await waitFor(() => expect(remove).toHaveBeenCalledWith('item-1'));
  });

  it('is left alone when nothing was changed', async () => {
    const upload = vi.spyOn(catalogApi, 'uploadMenuItemImage');
    const remove = vi.spyOn(catalogApi, 'deleteMenuItemImage');
    renderForm(existing);

    fireEvent.click(screen.getByRole('button', { name: /save item|update|save changes/i }));

    await waitFor(() => expect(updateItem).toHaveBeenCalled());
    expect(upload).not.toHaveBeenCalled();
    expect(remove).not.toHaveBeenCalled();
  });

  it('a refused file is explained and nothing is uploaded', async () => {
    vi.spyOn(menuImage, 'prepareMenuImage').mockRejectedValue(new menuImage.MenuImageError('Please choose a JPG, PNG or WebP picture.'));
    renderForm();

    fireEvent.change(screen.getByTestId('menu-image-input'), { target: { files: [new File(['x'], 'menu.pdf', { type: 'application/pdf' })] } });

    expect((await screen.findByRole('alert')).textContent).toContain('JPG, PNG or WebP');
  });
});

describe('preparing a picture', () => {
  it('keeps the shape and makes the longer side at most 900 px', () => {
    expect(fitWithin(4000, 3000)).toEqual({ width: 900, height: 675 });
    expect(fitWithin(3000, 4000)).toEqual({ width: 675, height: 900 });
    expect(fitWithin(600, 400)).toEqual({ width: 600, height: 400 });
  });

  it('refuses a file that is not a JPG, PNG or WebP', async () => {
    vi.restoreAllMocks();
    await expect(prepareMenuImage(new File(['%PDF'], 'menu.pdf', { type: 'application/pdf' }))).rejects.toThrow('JPG, PNG or WebP');
  });

  it('refuses a picture over 15 MB', async () => {
    vi.restoreAllMocks();
    const big = new File([new Uint8Array(1)], 'big.jpg', { type: 'image/jpeg' });
    Object.defineProperty(big, 'size', { value: MENU_IMAGE_MAX_SOURCE_BYTES + 1 });

    await expect(prepareMenuImage(big)).rejects.toThrow('too large');
  });
});
