// @vitest-environment happy-dom
import { describe, expect, it, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, cleanup, fireEvent, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { BusinessIssuesPage } from '../features/superadmin/pages/BusinessIssuesPage';
import { superAdminApi } from '../api/superadmin.api';

const issue = {
  id: 'i1',
  business_id: 'b1',
  business_name: 'Kebab House',
  kind: 'ai_error',
  title: 'The bot could not answer a customer (AI error)',
  technical_detail: 'Bedrock API request failed: AccessDenied',
  occurrences: 3,
  first_seen_at: new Date().toISOString(),
  last_seen_at: new Date().toISOString(),
  resolvable: true,
};

function renderPage() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter>
        <BusinessIssuesPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('SuperAdmin Business Issues page', () => {
  beforeEach(() => vi.restoreAllMocks());
  afterEach(() => cleanup());

  it('names the restaurant, the problem and (on request) the technical reason', async () => {
    vi.spyOn(superAdminApi, 'getBusinessIssues').mockResolvedValue({ open_count: 1, businesses_affected: 1, open: [issue], recently_resolved: [] });
    renderPage();

    expect(await screen.findByText('Kebab House')).toBeTruthy();
    expect(screen.getByText(/1 open issue across 1 restaurant/)).toBeTruthy();
    expect(screen.getByText('3 times')).toBeTruthy();
    expect(screen.queryByText(/AccessDenied/)).toBeNull();
    fireEvent.click(screen.getByText('Technical detail'));
    expect(screen.getByText(/AccessDenied/)).toBeTruthy();
  });

  it('says so when no restaurant has a problem', async () => {
    vi.spyOn(superAdminApi, 'getBusinessIssues').mockResolvedValue({ open_count: 0, businesses_affected: 0, open: [], recently_resolved: [] });
    renderPage();

    expect(await screen.findByText(/No restaurant has a known problem/)).toBeTruthy();
  });

  it('marks an issue fixed', async () => {
    vi.spyOn(superAdminApi, 'getBusinessIssues').mockResolvedValue({ open_count: 1, businesses_affected: 1, open: [issue], recently_resolved: [] });
    const resolve = vi.spyOn(superAdminApi, 'resolveBusinessIssue').mockResolvedValue(undefined);
    renderPage();

    fireEvent.click(await screen.findByText('Mark fixed'));
    await waitFor(() => expect(resolve).toHaveBeenCalled());
    expect(resolve.mock.calls[0][0]).toBe('i1');
  });
});
