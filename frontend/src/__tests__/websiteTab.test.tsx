// @vitest-environment happy-dom
// @vitest-environment-options {"settings": {"disableIframePageLoading": true}}
import { describe, expect, it, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor, cleanup, act } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter } from 'react-router-dom';
import { WebsitePage } from '../features/website/WebsitePage';
import { websiteApi } from '../api/website.api';
import { useWorkspaceStore } from '../store/workspace.store';
import { toast } from 'sonner';

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

vi.mock('../api/website.api', async (importOriginal) => ({
  ...(await importOriginal<typeof import('../api/website.api')>()),
  websiteApi: {
    get: vi.fn(),
    save: vi.fn(),
    uploadBanner: vi.fn(),
    deleteBanner: vi.fn(),
  },
}));

const DEFAULTS = {
  accent: '#15803d',
  headingFont: 'poppins',
  bodyFont: 'dm-sans',
  banners: [] as { id: string; url: string }[],
  announcement: { enabled: false, text: '' },
};

function serverState(settings: Partial<typeof DEFAULTS> = {}) {
  return { settings: { ...DEFAULTS, ...settings }, defaults: DEFAULTS, storefrontUrl: 'https://turkish-hub.orderpilot.pk' };
}

function renderPage() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter>
        <WebsitePage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

beforeEach(() => {
  vi.clearAllMocks();
});
afterEach(cleanup);

describe('Website tab: controls, save, reset and the unsaved warning', () => {
  it('shows the saved values', async () => {
    vi.mocked(websiteApi.get).mockResolvedValue(
      serverState({ accent: '#6b21a8', headingFont: 'playfair-display', bodyFont: 'inter', announcement: { enabled: true, text: 'Free delivery' } }) as any,
    );
    renderPage();

    expect(((await screen.findByLabelText('Brand colour (hex)')) as HTMLInputElement).value).toBe('#6b21a8');
    expect((screen.getByLabelText('Heading font') as HTMLSelectElement).value).toBe('playfair-display');
    expect((screen.getByLabelText('Body font') as HTMLSelectElement).value).toBe('inter');
    expect((screen.getByLabelText('Announcement text') as HTMLInputElement).value).toBe('Free delivery');
    expect(screen.getByRole('switch', { name: 'Show announcement bar' }).getAttribute('aria-checked')).toBe('true');
  });

  it('never paints the colour box empty before it shows the saved colour (the cause of the intermittent failure above)', async () => {
    vi.mocked(websiteApi.get).mockResolvedValue(serverState({ accent: '#6b21a8' }) as any);
    const seen: string[] = [];
    const observer = new MutationObserver(() => {
      const el = document.querySelector('[aria-label="Brand colour (hex)"]') as HTMLInputElement | null;
      if (el) seen.push(el.value);
    });
    observer.observe(document.body, { childList: true, subtree: true, attributes: true });
    renderPage();
    await screen.findByLabelText('Brand colour (hex)');
    await waitFor(() => expect(seen.length).toBeGreaterThan(0));
    observer.disconnect();
    expect(seen.every((value) => value === '#6b21a8')).toBe(true);
  });

  it('enables Save once something changes and saves the new colour', async () => {
    vi.mocked(websiteApi.get).mockResolvedValue(serverState() as any);
    vi.mocked(websiteApi.save).mockResolvedValue(serverState({ accent: '#1d4ed8' }) as any);
    renderPage();
    const save = await screen.findByRole('button', { name: 'Save Changes' });
    expect((save as HTMLButtonElement).disabled).toBe(true);

    fireEvent.change(screen.getByLabelText('Brand colour (hex)'), { target: { value: '#1d4ed8' } });
    expect((save as HTMLButtonElement).disabled).toBe(false);
    fireEvent.click(save);

    await waitFor(() => expect(websiteApi.save).toHaveBeenCalledTimes(1));
    expect(vi.mocked(websiteApi.save).mock.calls[0][0]).toMatchObject({ accent: '#1d4ed8', headingFont: 'poppins', bodyFont: 'dm-sans' });
    await waitFor(() => expect((screen.getByRole('button', { name: 'Save Changes' }) as HTMLButtonElement).disabled).toBe(true));
  });

  it('does not save a colour that is not a hex colour', async () => {
    vi.mocked(websiteApi.get).mockResolvedValue(serverState() as any);
    renderPage();
    fireEvent.change(await screen.findByLabelText('Brand colour (hex)'), { target: { value: '#12' } });

    expect((screen.getByRole('button', { name: 'Save Changes' }) as HTMLButtonElement).disabled).toBe(true);
    expect(screen.getByText(/colour like #15803d/i)).toBeTruthy();
  });

  it('Reset to defaults restores the defaults in the form without saving', async () => {
    vi.mocked(websiteApi.get).mockResolvedValue(
      serverState({ accent: '#6b21a8', headingFont: 'lora', announcement: { enabled: true, text: 'Hi' } }) as any,
    );
    renderPage();
    fireEvent.click(await screen.findByRole('button', { name: 'Reset to defaults' }));

    expect((screen.getByLabelText('Brand colour (hex)') as HTMLInputElement).value).toBe('#15803d');
    expect((screen.getByLabelText('Heading font') as HTMLSelectElement).value).toBe('poppins');
    expect(screen.getByRole('switch', { name: 'Show announcement bar' }).getAttribute('aria-checked')).toBe('false');
    expect(websiteApi.save).not.toHaveBeenCalled();
    expect((screen.getByRole('button', { name: 'Save Changes' }) as HTMLButtonElement).disabled).toBe(false);
  });

  it('lets the same font be picked for headings and body', async () => {
    vi.mocked(websiteApi.get).mockResolvedValue(serverState() as any);
    renderPage();
    fireEvent.change(await screen.findByLabelText('Heading font'), { target: { value: 'lora' } });
    fireEvent.change(screen.getByLabelText('Body font'), { target: { value: 'lora' } });

    expect((screen.getByLabelText('Heading font') as HTMLSelectElement).value).toBe('lora');
    expect((screen.getByLabelText('Body font') as HTMLSelectElement).value).toBe('lora');
  });

  it('keeps the announcement to 120 characters', async () => {
    vi.mocked(websiteApi.get).mockResolvedValue(serverState() as any);
    renderPage();
    fireEvent.change(await screen.findByLabelText('Announcement text'), { target: { value: 'x'.repeat(150) } });

    expect((screen.getByLabelText('Announcement text') as HTMLInputElement).value).toHaveLength(120);
    expect(screen.getByText('120/120')).toBeTruthy();
  });

  it('warns before leaving the page while there are unsaved changes, and stops once saved', async () => {
    vi.mocked(websiteApi.get).mockResolvedValue(serverState() as any);
    vi.mocked(websiteApi.save).mockResolvedValue(serverState({ accent: '#1d4ed8' }) as any);
    renderPage();
    const leave = () => {
      const event = new Event('beforeunload', { cancelable: true });
      window.dispatchEvent(event);
      return event.defaultPrevented;
    };
    await screen.findByRole('button', { name: 'Save Changes' });
    expect(leave()).toBe(false);

    fireEvent.change(screen.getByLabelText('Brand colour (hex)'), { target: { value: '#1d4ed8' } });
    expect(leave()).toBe(true);

    fireEvent.click(screen.getByRole('button', { name: 'Save Changes' }));
    await waitFor(() => expect((screen.getByRole('button', { name: 'Save Changes' }) as HTMLButtonElement).disabled).toBe(true));
    expect(leave()).toBe(false);
  });
});

// ---------------------------------------------------------------------------------------------------------------------
// Banners and the live preview
// ---------------------------------------------------------------------------------------------------------------------

const img = (name: string, type = 'image/png', size = 1000) => {
  const file = new File(['x'], name, { type });
  Object.defineProperty(file, 'size', { value: size });
  return file;
};

const banner = (n: number) => ({ id: `b${n}`, url: `https://cdn.example.com/b${n}.webp` });

function chooseFile(file: File) {
  fireEvent.change(screen.getByLabelText('Upload banner'), { target: { files: [file] } });
}

describe('Website tab: slider banners', () => {
  it('uploads a banner and adds it to the list', async () => {
    vi.mocked(websiteApi.get).mockResolvedValue(serverState() as any);
    vi.mocked(websiteApi.uploadBanner).mockResolvedValue(banner(1));
    renderPage();
    await screen.findByLabelText('Upload banner');
    chooseFile(img('hero.png'));

    await waitFor(() => expect(screen.getByAltText('Banner 1')).toBeTruthy());
    expect(websiteApi.uploadBanner).toHaveBeenCalledTimes(1);
    expect((screen.getByRole('button', { name: 'Save Changes' }) as HTMLButtonElement).disabled).toBe(false);
    expect(screen.getByText('1/5')).toBeTruthy();
  });

  it('blocks a sixth banner', async () => {
    vi.mocked(websiteApi.get).mockResolvedValue(serverState({ banners: [1, 2, 3, 4, 5].map(banner) }) as any);
    renderPage();

    expect(((await screen.findByLabelText('Upload banner')) as HTMLInputElement).disabled).toBe(true);
    expect(screen.getByText('5/5')).toBeTruthy();
  });

  it('refuses a wrong file type or a file over 2 MB without calling the server', async () => {
    vi.mocked(websiteApi.get).mockResolvedValue(serverState() as any);
    renderPage();
    await screen.findByLabelText('Upload banner');

    chooseFile(img('logo.svg', 'image/svg+xml'));
    expect(await screen.findByText(/JPG, PNG or WebP/)).toBeTruthy();
    chooseFile(img('big.png', 'image/png', 2 * 1024 * 1024 + 1));
    expect(await screen.findByText(/2 MB/, { selector: '[role="alert"]' })).toBeTruthy();
    expect(websiteApi.uploadBanner).not.toHaveBeenCalled();
  });

  it('reorders banners with the move buttons, and the saved order follows', async () => {
    vi.mocked(websiteApi.get).mockResolvedValue(serverState({ banners: [1, 2, 3].map(banner) }) as any);
    vi.mocked(websiteApi.save).mockResolvedValue(serverState({ banners: [banner(2), banner(1), banner(3)] }) as any);
    renderPage();
    fireEvent.click(await screen.findByRole('button', { name: 'Move banner 1 later' }));
    fireEvent.click(screen.getByRole('button', { name: 'Save Changes' }));

    await waitFor(() => expect(websiteApi.save).toHaveBeenCalled());
    expect(vi.mocked(websiteApi.save).mock.calls[0][0].banners.map((b) => b.id)).toEqual(['b2', 'b1', 'b3']);
  });

  it('removing a banner only changes the draft; the file goes when Save is pressed', async () => {
    vi.mocked(websiteApi.get).mockResolvedValue(serverState({ banners: [1, 2].map(banner) }) as any);
    renderPage();
    fireEvent.click(await screen.findByRole('button', { name: 'Remove banner 1' }));

    expect(screen.queryByAltText('Banner 2')).toBeNull();
    expect(websiteApi.deleteBanner).not.toHaveBeenCalled();
  });
});

describe('Website tab: header and layout', () => {
  it('does not repeat the page name as a second big heading (the top bar already shows it)', async () => {
    vi.mocked(websiteApi.get).mockResolvedValue(serverState() as any);
    renderPage();
    await screen.findByRole('button', { name: 'Save Changes' });

    expect(screen.queryByRole('heading', { level: 1 })).toBeNull();
    expect(screen.queryByText('How your online menu looks to customers.')).toBeNull();
  });

  it('puts Reset and Save in the top bar on wide screens', async () => {
    window.matchMedia = ((query: string) => ({ matches: true, media: query, addEventListener() {}, removeEventListener() {}, addListener() {}, removeListener() {} })) as any;
    const slot = document.createElement('div');
    slot.id = 'topbar-actions';
    document.body.appendChild(slot);
    vi.mocked(websiteApi.get).mockResolvedValue(serverState() as any);
    renderPage();
    const save = await screen.findByRole('button', { name: 'Save Changes' });
    expect(slot.contains(save)).toBe(true);
    expect(slot.contains(screen.getByRole('button', { name: 'Reset to defaults' }))).toBe(true);
    slot.remove();
  });

  it('puts the preview beside the form only on screens wide enough for both (1024 px)', async () => {
    const queries: string[] = [];
    window.matchMedia = ((query: string) => {
      queries.push(query);
      return { matches: true, media: query, addEventListener() {}, removeEventListener() {}, addListener() {}, removeListener() {} };
    }) as any;
    vi.mocked(websiteApi.get).mockResolvedValue(serverState() as any);
    renderPage();
    await screen.findByRole('button', { name: 'Save Changes' });

    expect(queries).toContain('(min-width: 1024px)');
  });
});

describe('Website tab: live preview', () => {
  const fakeWindow = { postMessage: vi.fn() };
  const ORIGIN = 'https://turkish-hub.orderpilot.pk';

  beforeEach(() => {
    fakeWindow.postMessage.mockClear();
    Object.defineProperty(HTMLIFrameElement.prototype, 'contentWindow', { configurable: true, get: () => fakeWindow });
    window.matchMedia = ((query: string) => ({ matches: true, media: query, addEventListener() {}, removeEventListener() {}, addListener() {}, removeListener() {} })) as any;
  });

  const ready = (origin = ORIGIN, source: unknown = fakeWindow) =>
    act(() => {
      window.dispatchEvent(new MessageEvent('message', { data: { type: 'orderpilot:preview-ready' }, origin, source: source as any }));
    });

  it('previews the existing cover picture when there are no banners, as the saved menu will', async () => {
    vi.mocked(websiteApi.get).mockResolvedValue({ ...serverState(), coverFallback: ['https://cdn.example.com/cover.jpg'] } as any);
    renderPage();
    await screen.findByTitle('Live preview');
    ready();

    await waitFor(() => expect(fakeWindow.postMessage).toHaveBeenCalled());
    expect(fakeWindow.postMessage.mock.calls[0][0].banners).toEqual(['https://cdn.example.com/cover.jpg']);
    expect(screen.getByText(/existing cover picture/i)).toBeTruthy();
  });

  it('frames the real storefront in preview mode', async () => {
    vi.mocked(websiteApi.get).mockResolvedValue(serverState() as any);
    renderPage();
    const frame = (await screen.findByTitle('Live preview')) as HTMLIFrameElement;

    expect(frame.getAttribute('src')).toBe(`${ORIGIN}/?preview=1`);
  });

  it('sends the draft to the frame with the exact target origin once the storefront says it is ready, and again on every change', async () => {
    vi.mocked(websiteApi.get).mockResolvedValue(serverState() as any);
    renderPage();
    await screen.findByTitle('Live preview');
    expect(fakeWindow.postMessage).not.toHaveBeenCalled();

    ready();
    await waitFor(() => expect(fakeWindow.postMessage).toHaveBeenCalledTimes(1));
    expect(fakeWindow.postMessage.mock.calls[0][1]).toBe(ORIGIN);
    expect(fakeWindow.postMessage.mock.calls[0][0]).toMatchObject({
      type: 'orderpilot:website-preview',
      theme: { accent: '#15803d', headingFont: 'poppins', bodyFont: 'dm-sans' },
      banners: [],
      announcement: null,
    });

    fireEvent.change(screen.getByLabelText('Brand colour (hex)'), { target: { value: '#6b21a8' } });
    await waitFor(() => expect(fakeWindow.postMessage).toHaveBeenCalledTimes(2));
    expect(fakeWindow.postMessage.mock.calls[1][0].theme.accent).toBe('#6b21a8');
  });

  it('ignores a ready message from another origin or from another window', async () => {
    vi.mocked(websiteApi.get).mockResolvedValue(serverState() as any);
    renderPage();
    await screen.findByTitle('Live preview');

    ready('https://evil.example.com');
    ready(ORIGIN, { postMessage: vi.fn() });
    fireEvent.change(screen.getByLabelText('Brand colour (hex)'), { target: { value: '#6b21a8' } });

    expect(fakeWindow.postMessage).not.toHaveBeenCalled();
  });

  it('on a small screen there is no permanent preview; a Preview Website button opens a full-screen one with the unsaved changes', async () => {
    window.matchMedia = ((query: string) => ({ matches: false, media: query, addEventListener() {}, removeEventListener() {}, addListener() {}, removeListener() {} })) as any;
    vi.mocked(websiteApi.get).mockResolvedValue(serverState() as any);
    renderPage();
    const open = await screen.findByRole('button', { name: 'Preview Website' });
    expect(screen.queryByTitle('Live preview')).toBeNull();

    fireEvent.change(screen.getByLabelText('Brand colour (hex)'), { target: { value: '#6b21a8' } });
    fireEvent.click(open);
    await screen.findByTitle('Live preview');
    ready();

    await waitFor(() => expect(fakeWindow.postMessage).toHaveBeenCalled());
    expect(fakeWindow.postMessage.mock.calls.at(-1)![0].theme.accent).toBe('#6b21a8');
    fireEvent.click(screen.getByRole('button', { name: 'Close preview' }));
    expect(screen.queryByTitle('Live preview')).toBeNull();
  });
});

describe('Website tab: same behaviour as the other screens', () => {
  const asRole = (role: string) => useWorkspaceStore.setState({ currentUser: { ...(useWorkspaceStore.getState().currentUser as any), role } as any });
  afterEach(() => asRole('owner'));

  it('sends staff away instead of showing an error from the API', async () => {
    asRole('staff');
    renderPage();
    expect(screen.queryByRole('button', { name: 'Save Changes' })).toBeNull();
    expect(websiteApi.get).not.toHaveBeenCalled();
  });

  it('tells the owner when a save worked, and when it did not', async () => {
    asRole('owner');
    vi.mocked(websiteApi.get).mockResolvedValue(serverState() as any);
    vi.mocked(websiteApi.save).mockResolvedValueOnce(serverState({ accent: '#1d4ed8' }) as any).mockRejectedValueOnce(new Error('Nope'));
    renderPage();
    await screen.findByRole('button', { name: 'Save Changes' });
    fireEvent.change(screen.getByLabelText('Brand colour (hex)'), { target: { value: '#1d4ed8' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save Changes' }));
    await waitFor(() => expect(toast.success).toHaveBeenCalled());

    fireEvent.change(screen.getByLabelText('Brand colour (hex)'), { target: { value: '#b91c1c' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save Changes' }));
    await waitFor(() => expect(toast.error).toHaveBeenCalledWith('Nope'));
  });

  it('offers Try again when the settings cannot be loaded', async () => {
    vi.mocked(websiteApi.get).mockRejectedValueOnce(new Error('down')).mockResolvedValue(serverState() as any);
    renderPage();
    fireEvent.click(await screen.findByRole('button', { name: 'Try again' }));
    expect(await screen.findByRole('button', { name: 'Save Changes' })).toBeTruthy();
  });

  it('deletes a banner file at once when it was never saved, but keeps a saved one until Save', async () => {
    const saved = { id: 'saved-1', url: 'https://x/saved-1' };
    vi.mocked(websiteApi.get).mockResolvedValue(serverState({ banners: [saved] }) as any);
    vi.mocked(websiteApi.uploadBanner).mockResolvedValue({ id: 'new-1', url: 'https://x/new-1' });
    vi.mocked(websiteApi.deleteBanner).mockResolvedValue(undefined as any);
    renderPage();
    await screen.findByRole('button', { name: 'Save Changes' });
    const input = document.querySelector('input[type="file"]') as HTMLInputElement;
    fireEvent.change(input, { target: { files: [new File(['x'], 'b.png', { type: 'image/png' })] } });
    await waitFor(() => expect(websiteApi.uploadBanner).toHaveBeenCalled());

    const removers = await screen.findAllByRole('button', { name: /remove/i });
    fireEvent.click(removers[removers.length - 1]);
    await waitFor(() => expect(websiteApi.deleteBanner).toHaveBeenCalledWith('new-1'));

    fireEvent.click((await screen.findAllByRole('button', { name: /remove/i }))[0]);
    expect(websiteApi.deleteBanner).toHaveBeenCalledTimes(1);
  });
});
