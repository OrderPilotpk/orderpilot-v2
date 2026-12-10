// @vitest-environment happy-dom
import { describe, expect, it, beforeEach, afterEach, vi } from 'vitest';
import { render, screen, fireEvent, waitFor, cleanup } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

const getNoticeLanguage = vi.fn();
const setNoticeLanguage = vi.fn();
vi.mock('../features/billing/subscription/subscriptionBillingApi', () => ({
  subscriptionBillingApi: { getNoticeLanguage: (...a: unknown[]) => getNoticeLanguage(...a), setNoticeLanguage: (...a: unknown[]) => setNoticeLanguage(...a) },
}));

import { NoticeLanguageSetting } from '../features/billing/subscription/NoticeLanguageSetting';

const renderSetting = (isOwner: boolean) => render(
  <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
    <NoticeLanguageSetting workspaceId="w1" isOwner={isOwner} />
  </QueryClientProvider>,
);

describe('Subscription e-mail language', () => {
  beforeEach(() => {
    getNoticeLanguage.mockReset().mockResolvedValue({ language: 'en', available: ['en', 'ur'] });
    setNoticeLanguage.mockReset().mockResolvedValue({ language: 'ur', available: ['en', 'ur'] });
  });
  afterEach(() => cleanup());

  it('lets the owner switch to Urdu and shows the saved choice', async () => {
    renderSetting(true);
    const select = (await screen.findByLabelText('Language of subscription e-mails')) as HTMLSelectElement;
    expect(select.value).toBe('en');
    expect(select.disabled).toBe(false);
    fireEvent.change(select, { target: { value: 'ur' } });
    await waitFor(() => expect(setNoticeLanguage).toHaveBeenCalled());
    expect(setNoticeLanguage.mock.calls[0][0]).toBe('ur');
    await waitFor(() => expect((screen.getByLabelText('Language of subscription e-mails') as HTMLSelectElement).value).toBe('ur'));
  });

  it('shows a manager the language read-only', async () => {
    renderSetting(false);
    const select = (await screen.findByLabelText('Language of subscription e-mails')) as HTMLSelectElement;
    expect(select.disabled).toBe(true);
    expect(screen.getByText('Only the restaurant owner can change this.')).toBeTruthy();
  });

  it('shows nothing when the setting cannot be read', async () => {
    getNoticeLanguage.mockRejectedValue(new Error('offline'));
    renderSetting(true);
    await waitFor(() => expect(getNoticeLanguage).toHaveBeenCalled());
    expect(screen.queryByTestId('notice-language')).toBeNull();
  });
});
