// @vitest-environment jsdom
import { describe, it, expect, afterEach, vi } from 'vitest';
import { render, screen, cleanup, fireEvent, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

const getEmailPreferences = vi.fn();
const setEmailPreferences = vi.fn();
vi.mock('../api/auth.api', () => ({ authApi: { getEmailPreferences: (...a: unknown[]) => getEmailPreferences(...a), setEmailPreferences: (...a: unknown[]) => setEmailPreferences(...a) } }));

import { EmailPreferencesCard } from '../features/settings/EmailPreferencesCard';

function renderCard() {
  return render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><EmailPreferencesCard /></QueryClientProvider>);
}

describe('getting-started emails switch', () => {
  afterEach(() => { cleanup(); getEmailPreferences.mockReset(); setEmailPreferences.mockReset(); });

  it('shows the current choice and says billing emails are always sent', async () => {
    getEmailPreferences.mockResolvedValue({ onboarding: true });
    renderCard();

    const box = (await screen.findByRole('checkbox', { name: 'Send me getting-started emails' })) as HTMLInputElement;
    await waitFor(() => expect(box.checked).toBe(true));
    expect(screen.getByText(/Billing, account and security emails are always sent/)).toBeTruthy();
  });

  it('saves when the person switches it off', async () => {
    getEmailPreferences.mockResolvedValue({ onboarding: true });
    setEmailPreferences.mockResolvedValue({ onboarding: false });
    renderCard();

    const box = (await screen.findByRole('checkbox', { name: 'Send me getting-started emails' })) as HTMLInputElement;
    await waitFor(() => expect(box.disabled).toBe(false));
    fireEvent.click(box);

    await waitFor(() => expect(setEmailPreferences).toHaveBeenCalledWith({ onboarding: false }));
    await waitFor(() => expect(box.checked).toBe(false));
  });
});
