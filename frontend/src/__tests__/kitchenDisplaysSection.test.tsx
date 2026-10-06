// @vitest-environment jsdom
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { kitchenStationsApi, type KitchenStation } from '../api/kitchenStations.api';
import { KitchenDisplaysSection } from '../features/settings/KitchenDisplaysSection';

vi.mock('../api/kitchenStations.api', () => ({
  kitchenStationsApi: {
    list: vi.fn(),
    create: vi.fn(),
    pair: vi.fn(),
    revoke: vi.fn(),
  },
}));
vi.mock('sonner', () => ({ toast: { success: vi.fn() } }));

const api = vi.mocked(kitchenStationsApi);
const now = new Date('2026-10-07T12:00:00.000Z');
const stations: KitchenStation[] = [
  { id: 'new', name: 'Prep Screen' },
  { id: 'paired', name: 'Main Kitchen', pairedAt: '2026-10-01T12:00:00.000Z', lastSeenAt: '2026-10-07T11:55:00.000Z' },
  { id: 'revoked', name: 'Old Screen', pairedAt: '2026-09-01T12:00:00.000Z', revokedAt: '2026-10-06T12:00:00.000Z' },
  { id: 'active-code', name: 'Grill', pairingExpiresAt: '2026-10-07T12:10:00.000Z' },
];

function deferred<T>() {
  let resolve!: (value: T) => void;
  let reject!: (reason?: unknown) => void;
  const promise = new Promise<T>((res, rej) => { resolve = res; reject = rej; });
  return { promise, resolve, reject };
}

function renderSection() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><KitchenDisplaysSection /></QueryClientProvider>);
}

async function openCreate() {
  renderSection();
  await screen.findByText('No kitchen displays added yet.');
  fireEvent.click(screen.getByRole('button', { name: '+ Add Kitchen Display' }));
  return screen.getByLabelText('Display name') as HTMLInputElement;
}

beforeEach(() => {
  vi.clearAllMocks();
  vi.setSystemTime(now);
  api.list.mockResolvedValue([]);
  api.create.mockResolvedValue({ id: 'created', name: 'Main Kitchen' });
  api.pair.mockResolvedValue({ station: stations[0], pairingCode: 'AB7K9M2Q' });
  api.revoke.mockResolvedValue(stations[1]);
});

afterEach(() => {
  cleanup();
  vi.useRealTimers();
});

describe('Kitchen Displays list and empty state', () => {
  it('shows loading, then the explanation and empty-state action', async () => {
    const pending = deferred<KitchenStation[]>();
    api.list.mockReturnValue(pending.promise);
    renderSection();
    expect(screen.getByText(/Loading kitchen displays/)).toBeTruthy();
    pending.resolve([]);
    expect(await screen.findByText(/Connect a dedicated kitchen screen/)).toBeTruthy();
    expect(screen.getByText('No kitchen displays added yet.')).toBeTruthy();
    expect(screen.getByRole('button', { name: '+ Add Kitchen Display' })).toBeTruthy();
  });

  it('renders only factual station states and last-active wording', async () => {
    api.list.mockResolvedValue(stations);
    renderSection();
    await screen.findByText('Prep Screen');
    expect(screen.getByText('Not paired')).toBeTruthy();
    expect(screen.getByText(/Paired.*Last active/)).toBeTruthy();
    expect(screen.getByText('Revoked')).toBeTruthy();
    expect(screen.getByText('Pairing code active')).toBeTruthy();
    expect(screen.queryByText(/Connected|Online|Offline/i)).toBeNull();
  });

  it('shows a safe list error and retries', async () => {
    api.list.mockRejectedValueOnce(new Error('private stack')).mockResolvedValueOnce([]);
    renderSection();
    expect(await screen.findByText('Kitchen displays could not be loaded.')).toBeTruthy();
    expect(screen.queryByText('private stack')).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Retry' }));
    await screen.findByText('No kitchen displays added yet.');
    expect(api.list).toHaveBeenCalledTimes(2);
  });
});

describe('Kitchen Display creation', () => {
  it('opens a constrained dialog and prevents blank submission', async () => {
    const input = await openCreate();
    expect(input.maxLength).toBe(120);
    expect((screen.getByRole('button', { name: 'Create Display' }) as HTMLButtonElement).disabled).toBe(true);
    expect(api.create).not.toHaveBeenCalled();
  });

  it('sends the trimmed name, disables pending submission, refreshes, closes, and resets', async () => {
    const pending = deferred<KitchenStation>();
    api.create.mockReturnValue(pending.promise);
    const input = await openCreate();
    fireEvent.change(input, { target: { value: '  Main Kitchen  ' } });
    fireEvent.click(screen.getByRole('button', { name: 'Create Display' }));
    await waitFor(() => expect((screen.getByRole('button', { name: /Creating/ }) as HTMLButtonElement).disabled).toBe(true));
    expect(api.create).toHaveBeenCalledWith('Main Kitchen');
    pending.resolve({ id: 'created', name: 'Main Kitchen' });
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    await waitFor(() => expect(api.list).toHaveBeenCalledTimes(2));
    fireEvent.click(screen.getByRole('button', { name: '+ Add Kitchen Display' }));
    expect((screen.getByLabelText('Display name') as HTMLInputElement).value).toBe('');
  });

  it('shows a safe create failure and no raw error', async () => {
    api.create.mockRejectedValue(new Error('SQL private detail'));
    const input = await openCreate();
    fireEvent.change(input, { target: { value: 'Main' } });
    fireEvent.click(screen.getByRole('button', { name: 'Create Display' }));
    expect(await screen.findByText('The display could not be created. Check the name and try again.')).toBeTruthy();
    expect(screen.queryByText('SQL private detail')).toBeNull();
  });
});

describe('Kitchen Display pairing and re-pairing', () => {
  it('shows the one-time code, device URL, expiry, and clears it with Done without persistence', async () => {
    api.list.mockResolvedValue([stations[0]]);
    api.pair.mockResolvedValue({ station: { ...stations[0], pairingExpiresAt: '2026-10-07T12:10:00.000Z' }, pairingCode: 'AB7K9M2Q' });
    const localSet = vi.spyOn(Storage.prototype, 'setItem');
    const startingUrl = window.location.href;
    renderSection();
    fireEvent.click(await screen.findByRole('button', { name: 'Pair Display' }));
    expect(await screen.findByText('AB7K9M2Q')).toBeTruthy();
    expect(screen.getByText(`${window.location.origin}/kds`)).toBeTruthy();
    expect(screen.getByText('Expires in 10 minutes')).toBeTruthy();
    expect(api.pair.mock.calls[0][0]).toBe('new');
    expect(localSet).not.toHaveBeenCalled();
    expect(window.location.href).toBe(startingUrl);
    fireEvent.click(screen.getByRole('button', { name: 'Done' }));
    await waitFor(() => expect(screen.queryByText('AB7K9M2Q')).toBeNull());
    localSet.mockRestore();
  });

  it('prevents duplicate pair requests and shows a safe failure', async () => {
    const pending = deferred<{ station: KitchenStation; pairingCode: string }>();
    api.list.mockResolvedValue([stations[0]]);
    api.pair.mockReturnValue(pending.promise);
    renderSection();
    const button = await screen.findByRole('button', { name: 'Pair Display' });
    fireEvent.click(button);
    await waitFor(() => expect((screen.getByRole('button', { name: /Generating/ }) as HTMLButtonElement).disabled).toBe(true));
    fireEvent.click(screen.getByRole('button', { name: /Generating/ }));
    expect(api.pair).toHaveBeenCalledTimes(1);
    pending.reject(new Error('secret backend detail'));
    expect(await screen.findByText('Could not generate a pairing code. Please try again.')).toBeTruthy();
    expect(screen.queryByText('secret backend detail')).toBeNull();
  });

  it('generates a replacement code for the same paired station', async () => {
    api.list.mockResolvedValue([stations[1]]);
    api.pair
      .mockResolvedValueOnce({ station: stations[1], pairingCode: 'FIRST111' })
      .mockResolvedValueOnce({ station: stations[1], pairingCode: 'SECOND22' });
    renderSection();
    fireEvent.click(await screen.findByRole('button', { name: 'Generate New Code' }));
    expect(await screen.findByText('FIRST111')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Done' }));
    fireEvent.click(await screen.findByRole('button', { name: 'Generate New Code' }));
    expect(await screen.findByText('SECOND22')).toBeTruthy();
    expect(screen.queryByText('FIRST111')).toBeNull();
    expect(api.pair.mock.calls[0][0]).toBe('paired');
    expect(api.pair.mock.calls[1][0]).toBe('paired');
  });

  it('re-pairs the same revoked station without creating a replacement', async () => {
    api.list.mockResolvedValue([stations[2]]);
    api.pair.mockResolvedValue({ station: stations[2], pairingCode: 'FRESH999' });
    renderSection();
    fireEvent.click(await screen.findByRole('button', { name: 'Re-pair Display' }));
    expect(await screen.findByText('FRESH999')).toBeTruthy();
    expect(api.pair.mock.calls[0][0]).toBe('revoked');
    expect(api.create).not.toHaveBeenCalled();
  });
});

describe('Kitchen Display revocation', () => {
  it('clears a transient pairing code after successful revocation', async () => {
    api.list.mockResolvedValue([stations[1]]);
    api.pair.mockResolvedValue({ station: stations[1], pairingCode: 'TEMP7777' });
    renderSection();
    fireEvent.click(await screen.findByRole('button', { name: 'Generate New Code' }));
    expect(await screen.findByText('TEMP7777')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Revoke', hidden: true }));
    fireEvent.click(screen.getByRole('button', { name: 'Revoke Display' }));
    await waitFor(() => expect(screen.queryByText('TEMP7777')).toBeNull());
  });

  it('requires confirmation, calls revoke once, refreshes, and never offers delete', async () => {
    const pending = deferred<KitchenStation>();
    api.list.mockResolvedValue([stations[1]]);
    api.revoke.mockReturnValue(pending.promise);
    renderSection();
    fireEvent.click(await screen.findByRole('button', { name: 'Revoke' }));
    expect(api.revoke).not.toHaveBeenCalled();
    expect(screen.queryByRole('button', { name: /Delete/i })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Revoke Display' }));
    await waitFor(() => expect((screen.getByRole('button', { name: /Revoking/ }) as HTMLButtonElement).disabled).toBe(true));
    fireEvent.click(screen.getByRole('button', { name: /Revoking/ }));
    expect(api.revoke).toHaveBeenCalledTimes(1);
    expect(api.revoke.mock.calls[0][0]).toBe('paired');
    pending.resolve({ ...stations[1], revokedAt: now.toISOString() });
    await waitFor(() => expect(screen.queryByText(/Revoke "Main Kitchen"/)).toBeNull());
    await waitFor(() => expect(api.list).toHaveBeenCalledTimes(2));
  });

  it('shows a safe revoke failure and keeps confirmation available', async () => {
    api.list.mockResolvedValue([stations[1]]);
    api.revoke.mockRejectedValue(new Error('private revoke stack'));
    renderSection();
    fireEvent.click(await screen.findByRole('button', { name: 'Revoke' }));
    const dialog = screen.getByRole('dialog');
    fireEvent.click(within(dialog).getByRole('button', { name: 'Revoke Display' }));
    expect(await screen.findByText('The display could not be revoked. Please try again.')).toBeTruthy();
    expect(screen.queryByText('private revoke stack')).toBeNull();
    expect(screen.getByRole('dialog')).toBeTruthy();
  });
});
