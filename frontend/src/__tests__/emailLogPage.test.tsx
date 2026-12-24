// @vitest-environment jsdom
import { describe, it, expect, afterEach, vi } from 'vitest';
import { render, screen, cleanup, fireEvent, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

const getEmailLog = vi.fn();
vi.mock('../api/superadmin.api', () => ({ superAdminApi: { getEmailLog: (...a: unknown[]) => getEmailLog(...a) } }));

import { EmailLogPage } from '../features/superadmin/pages/EmailLogPage';

const row = (over: object = {}) => ({ id: '1', mailable: 'VerifyEmailMail', to_email: 'owner@example.com', subject: 'Verify your OrderPilot email address', status: 'sent', error: null, created_at: '2026-12-05T10:00:00+00:00', ...over });
const result = (items: object[]) => ({ items, page: 1, last_page: 1, total: items.length, retention_days: 90 });

function renderPage() {
  return render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><EmailLogPage /></QueryClientProvider>);
}

describe('SuperAdmin email log page', () => {
  afterEach(() => { cleanup(); getEmailLog.mockReset(); });

  it('lists each email with its address, subject and result, and a failed one with its error', async () => {
    getEmailLog.mockResolvedValue(result([row(), row({ id: '2', to_email: 'late@example.com', status: 'failed', error: 'RuntimeException: Connection refused' })]));
    renderPage();

    expect(await screen.findAllByTestId('email-log-row')).toHaveLength(2);
    expect(screen.getByText('owner@example.com')).toBeTruthy();
    expect(screen.getByText(/Connection refused/)).toBeTruthy();
    expect(screen.getByText(/never the message, link or code/i)).toBeTruthy();
  });

  it('asks the server for problem emails (failed, bounced, blocked, spam) when the Problems filter is chosen', async () => {
    getEmailLog.mockResolvedValue(result([row()]));
    renderPage();
    await screen.findAllByTestId('email-log-row');

    fireEvent.click(screen.getByRole('button', { name: 'Problems' }));

    await waitFor(() => expect(getEmailLog).toHaveBeenLastCalledWith({ status: 'problem', email: '', page: 1 }));
  });

  it('says so when nothing matches', async () => {
    getEmailLog.mockResolvedValue(result([]));
    renderPage();
    expect(await screen.findByTestId('email-log-empty')).toBeTruthy();
  });
});
