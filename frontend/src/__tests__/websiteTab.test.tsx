// @vitest-environment happy-dom
import { describe, expect, it, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor, cleanup } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter } from 'react-router-dom';
import { WebsitePage } from '../features/website/WebsitePage';
import { websiteApi } from '../api/website.api';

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
