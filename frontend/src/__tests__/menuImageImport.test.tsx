// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter } from 'react-router-dom';

import { MenuImageImportDialog, enrichLine, liveLine } from '../features/catalog/MenuImageImportDialog';
import { menuImageImportApi, type MenuImageImportItem, type MenuImageImportRun } from '../api/menuImageImport.api';
import { catalogApi } from '../api/catalog.api';
import { useWorkspaceStore } from '../store/workspace.store';
import { toReviewRows, rowIssues, toBulkItems, idempotencyKeyFor, addOnState } from '../features/catalog/imageImport/reviewRows';

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('../api/menuImageImport.api', async (orig) => ({
  ...(await orig<typeof import('../api/menuImageImport.api')>()),
  menuImageImportApi: { start: vi.fn(), get: vi.fn() },
}));
vi.mock('../api/catalog.api', () => ({ catalogApi: { bulkImportItems: vi.fn() } }));
vi.mock('../hooks/useCatalog', () => ({
  useCatalog: () => ({ items: [{ id: 'm1', name: 'Seekh Kabab', categoryName: 'BBQ' }], categories: [] }),
}));
vi.mock('../features/catalog/imageImport/downscaleImage', async (orig) => ({
  ...(await orig<typeof import('../features/catalog/imageImport/downscaleImage')>()),
  downscaleImage: vi.fn(async (f: File) => new File([f], 'menu.jpg', { type: 'image/jpeg' })),
}));

const ITEMS: MenuImageImportItem[] = [
  { id: 'r1', category: 'BBQ', name: 'Chicken Tikka', description: '', price: 450, variants: [{ name: 'Half', price: 450 }, { name: 'Full', price: 850 }], confidence: 'high', note: '' },
  { id: 'r2', category: 'BBQ', name: 'Seekh Kabab', description: '4 pcs', price: 600, variants: [], confidence: 'high', note: '' },
  { id: 'r3', category: 'Karahi', name: 'Chicken Karahi', description: '', price: null, variants: [], confidence: 'low', note: '' },
  { id: 'r4', category: 'Deals', name: 'Family Deal', description: '', price: 2500, variants: [], confidence: 'high', note: 'Looks like a deal: check it' },
];

const run = (status: MenuImageImportRun['status'], items: MenuImageImportItem[], extra: Partial<MenuImageImportRun> = {}): MenuImageImportRun => ({
  id: 'imp-1', status, items, items_count: items.length, categories_count: new Set(items.map((i) => i.category)).size, image_count: 1, error_code: null, message: null, ...extra,
});

function setWorkspace(allowed: boolean) {
  useWorkspaceStore.setState({
    currentWorkspace: { id: 'biz1', name: 'Test', entitlements: { menu_image_import: { feature: 'menu_image_import', allowed, state: allowed ? 'core' : 'not_purchased', source: 'monthly_plan', reason_code: allowed ? null : 'FEATURE_NOT_IN_PLAN', addon_sku: null, ends_at: null } } } as any,
    currentUser: { id: 'u1', name: 'Owner', email: 'o@example.com', role: 'owner' } as any,
  });
}

function renderDialog(onClose = vi.fn()) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  const utils = render(
    <QueryClientProvider client={client}>
      <MemoryRouter>
        <MenuImageImportDialog isOpen onClose={onClose} />
      </MemoryRouter>
    </QueryClientProvider>,
  );
  return { ...utils, onClose };
}

async function pickAndRead() {
  const file = new File(['x'], 'menu.png', { type: 'image/png' });
  fireEvent.change(screen.getByTestId('menu-image-input'), { target: { files: [file] } });
  await screen.findByRole('list', { name: 'Selected photos' });
  fireEvent.click(screen.getByTestId('menu-image-start'));
}

function setReducedMotion(reduce: boolean) {
  window.matchMedia = ((query: string) => ({ matches: reduce && query.includes('reduce'), media: query, addEventListener() {}, removeEventListener() {}, addListener() {}, removeListener() {} })) as any;
}

beforeEach(() => {
  vi.clearAllMocks();
  setWorkspace(true);
  setReducedMotion(false);
});
afterEach(() => cleanup());

describe('downscaling before upload', () => {
  it('fits the long edge and the pixel budget, never enlarging', async () => {
    const { targetSize, MAX_EDGE_PX } = await vi.importActual<typeof import('../features/catalog/imageImport/downscaleImage')>('../features/catalog/imageImport/downscaleImage');
    expect(targetSize(4000, 1000).width).toBe(MAX_EDGE_PX);
    const big = targetSize(4032, 3024);
    expect(big.width * big.height).toBeLessThanOrEqual(1_150_000);
    expect(targetSize(800, 600)).toEqual({ width: 800, height: 600 });
  });

  it('re-encodes the picture as a smaller JPEG through a canvas', async () => {
    const { downscaleImage } = await vi.importActual<typeof import('../features/catalog/imageImport/downscaleImage')>('../features/catalog/imageImport/downscaleImage');
    const close = vi.fn();
    (globalThis as any).createImageBitmap = vi.fn(async () => ({ width: 3000, height: 2000, close }));
    const drawImage = vi.fn();
    const getContext = vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue({ drawImage, fillRect: vi.fn(), fillStyle: '' } as any);
    const toBlob = vi.spyOn(HTMLCanvasElement.prototype, 'toBlob').mockImplementation(function (this: HTMLCanvasElement, cb: BlobCallback, type?: string, quality?: any) {
      expect(type).toBe('image/jpeg');
      expect(quality).toBe(0.85);
      cb(new Blob(['small'], { type: 'image/jpeg' }));
    });

    const out = await downscaleImage(new File(['big'], 'menu.png', { type: 'image/png' }));

    expect(out.type).toBe('image/jpeg');
    expect(out.name).toBe('menu.jpg');
    const [, , , w, h] = drawImage.mock.calls[0];
    expect(Math.max(w, h)).toBeLessThanOrEqual(1568);
    expect(close).toHaveBeenCalled();
    await expect(downscaleImage(new File(['x'], 'menu.gif', { type: 'image/gif' }))).rejects.toThrow(/JPG, PNG and WebP/);
    getContext.mockRestore();
    toBlob.mockRestore();
    delete (globalThis as any).createImageBitmap;
  });
});

describe('live reading', () => {
  it('shows items as they arrive, then stops polling and opens the review', async () => {
    (menuImageImportApi.start as any).mockResolvedValue({ run: run('reading', []), reused: false });
    (menuImageImportApi.get as any)
      .mockResolvedValueOnce(run('reading', ITEMS.slice(0, 2)))
      .mockResolvedValue(run('done', ITEMS));
    renderDialog();

    await pickAndRead();

    expect(await screen.findByText('Reading your menu… found 1 category, 2 items', {}, { timeout: 3000 })).toBeTruthy();
    expect(screen.getByText('Chicken Tikka')).toBeTruthy();
    expect(screen.getByTestId('menu-import-scan')).toBeTruthy();
    expect(screen.getByTestId('menu-import-found').querySelector('.menu-import-item-in')).toBeTruthy();

    await screen.findByTestId('menu-review-summary', {}, { timeout: 3000 });
    const calls = (menuImageImportApi.get as any).mock.calls.length;
    await new Promise((r) => setTimeout(r, 1300));
    expect((menuImageImportApi.get as any).mock.calls.length).toBe(calls);
  }, 10_000);

  it('stops polling when the dialog is closed', async () => {
    (menuImageImportApi.start as any).mockResolvedValue({ run: run('reading', []), reused: false });
    (menuImageImportApi.get as any).mockResolvedValue(run('reading', ITEMS.slice(0, 1)));
    const { unmount } = renderDialog();
    await pickAndRead();
    await screen.findByText(/found 1 category, 1 item/, {}, { timeout: 3000 });

    unmount();
    const calls = (menuImageImportApi.get as any).mock.calls.length;
    await new Promise((r) => setTimeout(r, 1300));
    expect((menuImageImportApi.get as any).mock.calls.length).toBe(calls);
  }, 10_000);

  it('ends the wait with the server message when polling keeps failing', async () => {
    (menuImageImportApi.start as any).mockResolvedValue({ run: run('reading', []), reused: false });
    (menuImageImportApi.get as any).mockRejectedValue(new Error('This feature is not included in your current plan.'));
    renderDialog();
    await pickAndRead();

    expect(await screen.findByText('This feature is not included in your current plan.', {}, { timeout: 8000 })).toBeTruthy();
    expect(screen.queryByTestId('menu-import-scan')).toBeNull();
    expect(screen.getByRole('button', { name: 'Back to photos' })).toBeTruthy();
  }, 12_000);

  it('shows the friendly message when no menu was found', async () => {
    (menuImageImportApi.start as any).mockResolvedValue({ run: run('failed', [], { error_code: 'no_menu_items', message: "We couldn't find menu items in this image." }), reused: false });
    renderDialog();
    await pickAndRead();

    expect(await screen.findByText("We couldn't find menu items in this image.")).toBeTruthy();
    expect(menuImageImportApi.get).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole('button', { name: 'Back to photos' }));
    expect(screen.getByTestId('menu-image-start')).toBeTruthy();
  });

  it('shows the daily-limit refusal and stays on the photos', async () => {
    (menuImageImportApi.start as any).mockRejectedValue(new Error('You can import up to 10 menus from pictures a day. Please try again tomorrow.'));
    renderDialog();
    await pickAndRead();

    expect((await screen.findByRole('alert')).textContent).toContain('up to 10 menus');
    expect(screen.getByTestId('menu-image-start')).toBeTruthy();
  });

  it('respects reduced motion: no scan line and no fade-in', async () => {
    setReducedMotion(true);
    (menuImageImportApi.start as any).mockResolvedValue({ run: run('reading', ITEMS.slice(0, 1)), reused: false });
    (menuImageImportApi.get as any).mockResolvedValue(run('reading', ITEMS.slice(0, 1)));
    renderDialog();
    await pickAndRead();

    await screen.findByText(/found 1 category, 1 item/);
    expect(screen.queryByTestId('menu-import-scan')).toBeNull();
    expect(screen.getByTestId('menu-import-found').querySelector('.menu-import-item-in')).toBeNull();
    expect(document.querySelector('[data-reduced-motion="true"]')).toBeTruthy();
  });

  it('words the live line for each state', () => {
    expect(liveLine(undefined, true)).toBe('Uploading your photos…');
    expect(liveLine(run('queued', []), false)).toBe('Getting ready to read your menu…');
    expect(liveLine(run('reading', []), false)).toBe('Reading your menu…');
    expect(liveLine(run('reading', ITEMS), false)).toBe('Reading your menu… found 3 categories, 4 items');
  });
});

describe('review', () => {
  async function openReview() {
    (menuImageImportApi.start as any).mockResolvedValue({ run: run('done', ITEMS), reused: true });
    renderDialog();
    await pickAndRead();
    await screen.findByTestId('menu-review-summary');
  }

  it('unticks items already in the menu and highlights the ones to check', async () => {
    await openReview();

    const dup = screen.getByTestId('review-row-r2');
    expect((within(dup).getByRole('checkbox') as HTMLInputElement).checked).toBe(false);
    expect(within(dup).getByText('Already in your menu')).toBeTruthy();

    const low = screen.getByTestId('review-row-r3');
    expect(low.getAttribute('data-flagged')).toBe('true');
    expect(within(low).getByText('Check this')).toBeTruthy();
    expect(within(low).getByText('Add a price')).toBeTruthy();
    expect(screen.getByTestId('review-row-r1').getAttribute('data-flagged')).toBe('false');
    expect(within(screen.getByTestId('review-row-r4')).getByText('Looks like a deal: check it')).toBeTruthy();

    // A ticked item without a price blocks adding until it is fixed or unticked.
    expect((screen.getByTestId('menu-review-add') as HTMLButtonElement).disabled).toBe(true);
    fireEvent.change(within(low).getByLabelText('Price'), { target: { value: '1200' } });
    expect((screen.getByTestId('menu-review-add') as HTMLButtonElement).disabled).toBe(false);
    expect(screen.getByTestId('menu-review-add').textContent).toContain('Add 3 items to menu');
  });

  it('edits and deletes rows, then adds them through the bulk import with a stable key', async () => {
    (catalogApi.bulkImportItems as any).mockResolvedValue([{ id: 'a' }, { id: 'b' }]);
    await openReview();

    fireEvent.change(within(screen.getByTestId('review-row-r1')).getByLabelText('Item name'), { target: { value: 'Chicken Tikka Boti' } });
    fireEvent.click(screen.getByRole('button', { name: 'Delete Chicken Karahi' }));
    expect(screen.queryByTestId('review-row-r3')).toBeNull();

    fireEvent.click(screen.getByTestId('menu-review-add'));
    expect(await screen.findByText('Added 2 items to your menu')).toBeTruthy();

    const [items, key] = (catalogApi.bulkImportItems as any).mock.calls[0];
    expect(items.map((i: any) => i.name)).toEqual(['Chicken Tikka Boti', 'Family Deal']);
    expect(items[0]).toMatchObject({ categoryName: 'BBQ', price: 450, variants: [{ name: 'Half', price_override: 450 }, { name: 'Full', price_override: 850 }] });
    expect(key).toMatch(/^menu_image_imp-1_[a-z0-9]+_[a-z0-9]+$/);
    expect(key.endsWith(idempotencyKeyFor('imp-1', items).split('_').pop()!)).toBe(true);
  });

  it('keeps the review and shows the error when adding fails', async () => {
    (catalogApi.bulkImportItems as any).mockRejectedValue(new Error('Server unavailable'));
    await openReview();
    fireEvent.click(screen.getByRole('checkbox', { name: 'Add Chicken Karahi' }));
    fireEvent.click(screen.getByTestId('menu-review-add'));

    expect((await screen.findByRole('alert')).textContent).toContain('Server unavailable');
    expect(screen.getByTestId('menu-review-summary')).toBeTruthy();
  });

  it('row logic: zero and unusual prices are flagged; the key changes with the selection', () => {
    const rows = toReviewRows([{ ...ITEMS[1], id: 'z', name: 'Water', price: 0 }, { ...ITEMS[1], id: 'u', name: 'Platter', price: 75_000 }], []);
    expect(rowIssues(rows[0])).toContain('zero_price');
    expect(rowIssues(rows[1])).toContain('unusual_price');
    const a = toBulkItems(rows);
    const b = toBulkItems([{ ...rows[0], selected: false }, rows[1]]);
    expect(idempotencyKeyFor('i', a)).toBe(idempotencyKeyFor('i', toBulkItems(rows)));
    expect(idempotencyKeyFor('i', a)).not.toBe(idempotencyKeyFor('i', b));
    expect(idempotencyKeyFor('i', a, 's1')).not.toBe(idempotencyKeyFor('i', a, 's2'));
  });
});

describe('plan lock', () => {
  it('shows the locked state and no upload when the feature is not in the plan', () => {
    setWorkspace(false);
    renderDialog();

    expect(screen.getByTestId('menu-image-import-locked')).toBeTruthy();
    expect(screen.queryByTestId('menu-image-input')).toBeNull();
    expect(menuImageImportApi.start).not.toHaveBeenCalled();
  });
});

// ---- Phase 2: details for the assistant -----------------------------------------------------------------------------------------------

const DETAILS = {
  description: 'Rice layered with spiced chicken.',
  aliases: ['biryani', 'chicken biryani rice', 'biryaani'],
  ingredients: ['rice', 'chicken', 'yogurt'],
  spice_level: 'medium',
  dietary_type: 'non_vegetarian',
  serving_size: '1 person',
  prep_time_minutes: 25,
  add_ons: [{ name: 'Raita', row: 'r6', side: true }, { name: 'Salad' }, { name: 'Sweet Lassi', item_id: 'm9', price: 180 }],
};
const D_ITEMS: MenuImageImportItem[] = [
  { id: 'r5', category: 'Rice', name: 'Chicken Biryani', description: '', price: 450, variants: [], confidence: 'high', note: '', details: DETAILS },
  { id: 'r6', category: 'Sides', name: 'Raita', description: '', price: 80, variants: [], confidence: 'high', note: '', details: null },
];

describe('details for the assistant', () => {
  it('shows the second stage with real progress, marks rows as their details arrive, then opens the review', async () => {
    const half = [{ ...D_ITEMS[0] }, { ...D_ITEMS[1] }];
    (menuImageImportApi.start as any).mockResolvedValue({ run: run('reading', []), reused: false });
    (menuImageImportApi.get as any)
      .mockResolvedValueOnce(run('enriching', [{ ...D_ITEMS[0], details: null }, D_ITEMS[1]], { enrich_total: 2, enriched_count: 0 }))
      .mockResolvedValueOnce(run('enriching', half, { enrich_total: 2, enriched_count: 1 }))
      .mockResolvedValue(run('done', half, { enrich_total: 2, enriched_count: 1, enrich_error_code: 'enrich_partial', enrich_message: 'Details could not be added to every item; you can add the rest later.' }));
    renderDialog();
    await pickAndRead();

    expect((await screen.findByTestId('menu-import-enrich-live', {}, { timeout: 3000 })).textContent).toContain('Adding details for the assistant… 0 of 2');
    expect(screen.getByTestId('menu-import-live').textContent).toBe('Found 2 items in 2 categories');
    expect(screen.queryByTestId('menu-import-scan')).toBeNull();
    expect(screen.queryByTestId('details-added-r5')).toBeNull();

    await waitFor(() => expect(screen.getByTestId('menu-import-enrich-live').textContent).toContain('1 of 2'), { timeout: 3000 });
    expect(screen.getByTestId('details-added-r5').textContent).toContain('Details added');
    expect(screen.queryByTestId('details-added-r6')).toBeNull();

    await screen.findByTestId('menu-review-summary', {}, { timeout: 3000 });
    expect(screen.getByText('Details could not be added to every item; you can add the rest later.')).toBeTruthy();
    expect(menuImageImportApi.get).toHaveBeenCalledTimes(3);
  }, 12_000);

  async function openReview() {
    (menuImageImportApi.start as any).mockResolvedValue({ run: run('done', D_ITEMS, { enrich_total: 2, enriched_count: 1 }), reused: true });
    (catalogApi.bulkImportItems as any).mockResolvedValue([{ id: 'a' }, { id: 'b' }]);
    renderDialog();
    await pickAndRead();
    await screen.findByTestId('menu-review-summary');
  }

  it('edits every detail with the form options, and says the ingredients are a guess', async () => {
    await openReview();
    expect(screen.getByText(/AI suggested, please check/)).toBeTruthy();
    expect(within(screen.getByTestId('review-row-r6')).queryByRole('button', { name: /Details for the assistant/ })).toBeNull();

    fireEvent.click(within(screen.getByTestId('review-row-r5')).getByRole('button', { name: /Details for the assistant/ }));
    const editor = screen.getByTestId('details-editor-r5');
    expect((within(editor).getByLabelText('Other names customers use') as HTMLInputElement).value).toBe('biryani, chicken biryani rice, biryaani');
    expect(within(editor).getByText(/Typical ingredients, guessed by AI/)).toBeTruthy();
    const spice = within(editor).getByLabelText('Spice') as HTMLSelectElement;
    expect(spice.value).toBe('medium');
    expect(Array.from(spice.options).map((o) => o.value)).toEqual(['', 'none', 'mild', 'medium', 'hot']);
    const diet = within(editor).getByLabelText('Dietary type') as HTMLSelectElement;
    expect(Array.from(diet.options).map((o) => o.value)).toEqual(['', 'halal', 'vegetarian', 'non_vegetarian', 'vegan', 'other']);

    fireEvent.change(within(editor).getByLabelText('Other names customers use'), { target: { value: 'biryani, biryani , briyani' } });
    fireEvent.change(within(editor).getByLabelText('Ingredients'), { target: { value: 'basmati rice, chicken' } });
    fireEvent.change(spice, { target: { value: 'hot' } });
    fireEvent.change(diet, { target: { value: 'halal' } });
    fireEvent.change(within(editor).getByLabelText('Serves'), { target: { value: '2 people' } });
    fireEvent.change(within(editor).getByLabelText('Prep time (minutes)'), { target: { value: '30' } });
    fireEvent.change(within(editor).getByLabelText('Description'), { target: { value: 'Chicken biryani.' } });

    fireEvent.click(screen.getByTestId('menu-review-add'));
    await screen.findByTestId('menu-import-done');
    const [items] = (catalogApi.bulkImportItems as any).mock.calls[0];
    expect(items[0]).toMatchObject({
      name: 'Chicken Biryani', description: 'Chicken biryani.', aliases: ['biryani', 'briyani'], ingredients: ['basmati rice', 'chicken'],
      spice_level: 'hot', dietary_type: 'halal', serving_size: '2 people', prep_time_minutes: 30,
    });
  });

  it('keeps an add-on without a price out until the owner enters one; linked ones use the real price', async () => {
    await openReview();
    fireEvent.click(within(screen.getByTestId('review-row-r5')).getByRole('button', { name: /Details for the assistant/ }));
    const salad = screen.getByTestId('addon-r5-a2');
    expect((within(salad).getByRole('checkbox') as HTMLInputElement).checked).toBe(false);
    expect(salad.getAttribute('data-included')).toBe('false');
    expect(within(screen.getByTestId('addon-r5-a3')).getByText(/on your menu/)).toBeTruthy();
    expect(within(screen.getByTestId('addon-r5-a1')).getByText(/from this import/)).toBeTruthy();

    // Ticked but unpriced: still out, and says why.
    fireEvent.click(within(salad).getByRole('checkbox'));
    expect(salad.getAttribute('data-included')).toBe('false');
    expect(within(salad).getByText('Add a price to include it.')).toBeTruthy();

    fireEvent.click(screen.getByTestId('menu-review-add'));
    await screen.findByTestId('menu-import-done');
    let [items] = (catalogApi.bulkImportItems as any).mock.calls[0];
    expect(items[0].add_ons).toEqual([{ name: 'Raita', price: 80, link: true }, { addon_item_id: 'm9', name: 'Sweet Lassi', price: 180 }]);
    expect(items[1]).toMatchObject({ name: 'Raita' });
    expect(items[1].is_addon).toBeUndefined();

    cleanup();
    vi.clearAllMocks();
    await openReview();
    fireEvent.click(within(screen.getByTestId('review-row-r5')).getByRole('button', { name: /Details for the assistant/ }));
    fireEvent.change(within(screen.getByTestId('addon-r5-a2')).getByLabelText('Salad price'), { target: { value: '120' } });
    expect(screen.getByTestId('addon-r5-a2').getAttribute('data-included')).toBe('true');
    fireEvent.click(screen.getByTestId('menu-review-add'));
    await screen.findByTestId('menu-import-done');
    [items] = (catalogApi.bulkImportItems as any).mock.calls[0];
    expect(items[0].add_ons).toContainEqual({ name: 'Salad', price: 120 });
  });

  it('sends no AI details when "Include AI details" is off', async () => {
    await openReview();
    fireEvent.click(screen.getByTestId('menu-import-include-ai'));
    expect(within(screen.getByTestId('review-row-r5')).queryByRole('button', { name: /Details for the assistant/ })).toBeNull();

    fireEvent.click(screen.getByTestId('menu-review-add'));
    await screen.findByTestId('menu-import-done');
    const [items] = (catalogApi.bulkImportItems as any).mock.calls[0];
    expect(items[0]).toMatchObject({ description: '', aliases: [], ingredients: [], aiDetails: { aliases: [], ingredients: [], addOns: [] } });
    for (const key of ['spice_level', 'dietary_type', 'serving_size', 'prep_time_minutes', 'add_ons', 'is_addon']) {
      expect(items[0]).not.toHaveProperty(key);
      expect(items[1]).not.toHaveProperty(key);
    }
  });

  it('payload shape: an add-on to a deleted or unpriced row needs its own price; the wording of the stage', () => {
    const rows = toReviewRows(D_ITEMS, []);
    const raita = rows[0].details!.addOns[0];
    expect(addOnState(raita, [rows[0], { ...rows[1], price: '' }])).toMatchObject({ included: false, reason: 'row_needs_price' });
    expect(addOnState(raita, [rows[0]])).toMatchObject({ included: false, reason: 'needs_price' });
    expect(addOnState({ ...raita, price: '75' }, [rows[0]])).toMatchObject({ included: true, payload: { name: 'Raita', price: 75 } });

    const [biryani] = toBulkItems(rows, true);
    expect(Object.keys(biryani).sort()).toEqual(
      ['add_ons', 'aiDetails', 'aliases', 'categoryId', 'categoryName', 'description', 'dietary_type', 'ingredients', 'isAvailable', 'name', 'prep_time_minutes', 'price', 'serving_size', 'spice_level', 'variants'].sort(),
    );
    expect(biryani.description).toBe('Rice layered with spiced chicken.');
    expect(biryani.aiDetails.addOns).toEqual(biryani.add_ons);

    expect(enrichLine(run('enriching', D_ITEMS, { enrich_total: 42, enriched_count: 18 }))).toBe('Adding details for the assistant… 18 of 42');
    expect(enrichLine(run('done', D_ITEMS))).toBeNull();
    expect(liveLine(run('enriching', D_ITEMS), false)).toBe('Found 2 items in 2 categories');
  });
});

describe('existing items that are add-on items (not listed among the dishes)', () => {
  it('says so instead of a plain "already in your menu"', () => {
    const rows = toReviewRows([{ ...ITEMS[0], id: 'a', name: 'French Fries' }, { ...ITEMS[0], id: 'b', name: 'Daal' }],
      [{ name: 'french fries', categoryName: 'Sides', is_addon: true }, { name: 'Daal', categoryName: 'Mains', is_addon: false }] as any);
    expect(rows[0]).toMatchObject({ selected: false, existingAddon: true });
    expect(rows[1]).toMatchObject({ selected: false, existingAddon: false });
  });
});
