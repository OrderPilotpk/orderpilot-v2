// @vitest-environment jsdom
import React from 'react';
import { readFileSync } from 'node:fs';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

vi.mock('recharts', () => ({
  ResponsiveContainer: ({ children }: any) => <div>{children}</div>,
  LineChart: () => <div data-testid="line-chart" />, Line: () => null, XAxis: () => null, YAxis: () => null, CartesianGrid: () => null,
  Tooltip: () => null, PieChart: () => <div data-testid="pie-chart" />, Pie: () => null, Cell: () => null,
  BarChart: () => <div data-testid="bar-chart" />, Bar: () => null, Legend: () => null,
}));
vi.mock('../features/superadmin/api/commercialBillingAdminApi', () => ({
  commercialBillingAdminApi: { overview: vi.fn().mockResolvedValue({ net_revenue: { formatted: 'Rs. 0' } }) },
}));

const notifications = vi.hoisted(() => ({ state: { pendingWalletTopUpCount: 0, pendingWalletTopUps: [] as any[], openIssueCount: 0 } }));
vi.mock('../hooks/useAdminNotifications', () => ({ useAdminNotifications: () => notifications.state }));

import * as superadminHooks from '../hooks/useSuperAdmin';
import { DashboardPage } from '../features/superadmin/pages/DashboardPage';
import { AdminDataTable } from '../features/superadmin/components/AdminDataTable';
import { FilterBar } from '../features/superadmin/components/FilterBar';
import { AdminStatCard } from '../features/superadmin/components/AdminStatCard';
import { AdminSidebar } from '../features/superadmin/components/AdminSidebar';
import { StatusBadge } from '../features/superadmin/components/StatusBadge';

const read = (path: string) => readFileSync(new URL(path, import.meta.url), 'utf8');

function renderPage(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter>{ui}</MemoryRouter>
    </QueryClientProvider>,
  );
}

function mockOverview(data: Record<string, unknown>) {
  vi.spyOn(superadminHooks, 'useSuperAdminOverview').mockReturnValue({ data: { kpis: {}, recent_businesses: [], ...data }, isLoading: false } as any);
  vi.spyOn(superadminHooks, 'useSuperAdminHealth').mockReturnValue({ data: null } as any);
}

beforeEach(() => {
  notifications.state = { pendingWalletTopUpCount: 0, pendingWalletTopUps: [], openIssueCount: 0 };
});
afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

describe('SuperAdmin dashboard: needs attention', () => {
  it('says nothing needs attention when nothing real is waiting, with no invented items', () => {
    mockOverview({ kpis: { total_businesses: 3, active_businesses: 3 } });
    renderPage(<DashboardPage />);
    expect(screen.getByTestId('admin-attention-empty').textContent).toMatch(/Nothing needs your attention/);
    expect(screen.queryByTestId('admin-attention-list')).toBeNull();
  });

  it('lists only the real items, each with one action', () => {
    notifications.state = {
      pendingWalletTopUpCount: 1,
      pendingWalletTopUps: [{ id: 't1', business_name: 'Burger Barn', amount_formatted: 'Rs. 2,000', payment_method: 'bank_transfer', reference: 'R1', submitted_at: null }],
      openIssueCount: 2,
    };
    mockOverview({
      kpis: { total_businesses: 5, pending_businesses: 1 },
      trial_alerts: [{ business_id: 'b9', business_name: 'Karachi Grill', owner_name: 'Sana', trial_ends_at: '2026-11-01T00:00:00Z' }],
    });
    renderPage(<DashboardPage />);
    const list = screen.getByTestId('admin-attention-list');
    expect(within(list).getByText('Burger Barn sent Rs. 2,000')).toBeTruthy();
    expect(within(list).getByText('1 business is waiting for approval')).toBeTruthy();
    expect(within(list).getByText('2 open business issues')).toBeTruthy();
    expect(within(list).getByText('Karachi Grill')).toBeTruthy();
    expect(within(list).getByRole('button', { name: 'Review top-ups' })).toBeTruthy();
    expect(within(list).getByRole('button', { name: 'Review sign-ups' })).toBeTruthy();
    expect(within(list).getByRole('button', { name: 'Open issues' })).toBeTruthy();
    expect(within(list).getByRole('button', { name: 'View business' })).toBeTruthy();
  });

  it('never shows invented platform activity or a made-up type split when the server sent none', () => {
    mockOverview({ kpis: { total_businesses: 2 } });
    renderPage(<DashboardPage />);
    expect(screen.queryByText('This week on the platform')).toBeNull();
    expect(screen.getByText('No breakdown by type was sent.')).toBeTruthy();
    expect(screen.getByText('No sign-up history was sent for this period.')).toBeTruthy();
    // The numbers the old fallback invented (54 restaurants, 1,820 AI conversations) must never appear.
    expect(document.body.textContent).not.toMatch(/1,?820|\b54\b/);
    expect(screen.queryByTestId('pie-chart')).toBeNull();
    expect(screen.queryByTestId('bar-chart')).toBeNull();
  });

  it('shows the type split and the week only from server data, as plain numbers', () => {
    mockOverview({
      kpis: { total_businesses: 7 },
      businesses_by_type: { restaurant: 5, salon: 2 },
      platform_activity: [{ day: 'Mon', aiConversations: 40, whatsappMessages: 120, transactions: 9 }],
    });
    renderPage(<DashboardPage />);
    const types = screen.getByRole('heading', { name: 'Businesses by type' }).closest('section')!;
    expect(within(types).getByText('Restaurant')).toBeTruthy();
    expect(within(types).getByText('5')).toBeTruthy();
    expect(screen.getByText('This week on the platform')).toBeTruthy();
    expect(screen.getByRole('row', { name: /Mon/ })).toBeTruthy();
  });

  it('has no fake period or type selector on the dashboard', () => {
    mockOverview({});
    renderPage(<DashboardPage />);
    expect(screen.queryByLabelText('Period')).toBeNull();
    expect(screen.queryByLabelText('Business type')).toBeNull();
  });
});

describe('SuperAdmin shared components', () => {
  it('a table labels every cell with its column so a phone can stack rows', () => {
    render(
      <AdminDataTable columns={[{ key: 'a', label: 'Business' }, { key: 'b', label: 'Owner' }]}>
        <tr><td>Burger Barn</td><td>Sana</td></tr>
      </AdminDataTable>,
    );
    const cells = screen.getAllByRole('cell');
    expect(cells[0].getAttribute('data-label')).toBe('Business');
    expect(cells[1].getAttribute('data-label')).toBe('Owner');
    expect(screen.getByRole('table').className).toContain('max-md:block');
  });

  it('a table pager has named 44px buttons', () => {
    render(
      <AdminDataTable columns={[{ key: 'a', label: 'A' }]} totalPages={3} currentPage={2} totalItems={42} onPageChange={() => {}}>
        <tr><td>x</td></tr>
      </AdminDataTable>,
    );
    expect(screen.getByRole('button', { name: 'Previous page' }).className).toContain('h-11');
    expect(screen.getByRole('button', { name: 'Next page' }).className).toContain('h-11');
    expect(screen.getByText(/42 in total/)).toBeTruthy();
  });

  it('filters sit behind one Filters control and a one-line summary shows what is on', () => {
    const clear = vi.fn();
    render(
      <FilterBar
        searchQuery=""
        onSearchChange={() => {}}
        searchPlaceholder="Search businesses…"
        isFiltered
        activeSummary="Restaurant · Suspended"
        onClearFilters={clear}
        filters={<select aria-label="Status filter"><option>All</option></select>}
      />,
    );
    const toggle = screen.getByRole('button', { name: 'Filters' });
    expect(toggle.getAttribute('aria-expanded')).toBe('false');
    expect(screen.getByTestId('admin-filter-summary').textContent).toContain('Restaurant · Suspended');
    // Closed filters stay mounted (their values survive) but hidden.
    expect(screen.getByLabelText('Status filter').closest('[hidden]')).not.toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Clear filters' }));
    expect(clear).toHaveBeenCalled();
    fireEvent.click(toggle);
    expect(toggle.getAttribute('aria-expanded')).toBe('true');
    expect(screen.getByLabelText('Status filter').closest('[hidden]')).toBeNull();
    expect(screen.queryByTestId('admin-filter-summary')).toBeNull();
  });

  it('a platform figure is a plain number without an icon chip or uppercase label', () => {
    const { container } = render(<AdminStatCard title="Total users" value={12} subtitle="Accounts" onClick={() => {}} />);
    expect(container.querySelector('svg')).toBeNull();
    expect(container.innerHTML).not.toMatch(/uppercase/);
    expect(screen.getByRole('button').textContent).toContain('12');
  });

  it('status labels are sentence case and unknown codes are written as words', () => {
    render(<><StatusBadge status="trial_expired" /><StatusBadge status="pending_approval" /><StatusBadge status="needs_review" /></>);
    expect(screen.getByText('Trial expired')).toBeTruthy();
    expect(screen.getByText('Pending approval')).toBeTruthy();
    expect(screen.getByText('Needs review')).toBeTruthy();
  });

  it('the sidebar uses sentence-case group names and 44px rows', () => {
    renderPage(<AdminSidebar />);
    expect(screen.getByText('Management')).toBeTruthy();
    expect(screen.queryByText('MANAGEMENT')).toBeNull();
    expect(screen.getByRole('link', { name: 'Businesses' }).className).toContain('min-h-11');
  });
});

import { BusinessesListPage } from '../features/superadmin/pages/BusinessesListPage';

describe('Businesses list', () => {
  const mutations = {
    toggleStatus: vi.fn(), toggleAi: vi.fn(), approveBusiness: vi.fn(), rejectBusiness: vi.fn().mockResolvedValue({}), createBusiness: vi.fn(),
    archiveBusiness: vi.fn(), restoreBusiness: vi.fn(), purgeBusiness: vi.fn(), isArchivingBusiness: false, isPurgingBusiness: false,
  };
  const pendingBusiness = {
    id: 'biz-p', name: 'Karachi Grill', slug: 'karachi-grill', type: 'restaurant', is_active: true, approval_status: 'pending',
    owner: { name: 'Sana', email: 'sana@example.pk' }, whatsapp: { status: 'disconnected' }, ai_enabled: false,
  };

  function setup(rows: any[] = [pendingBusiness]) {
    const hook = vi.spyOn(superadminHooks, 'useSuperAdminBusinesses').mockReturnValue({
      data: { data: rows, meta: { total: rows.length, current_page: 1, last_page: 1 } }, isLoading: false,
    } as any);
    vi.spyOn(superadminHooks, 'useSuperAdminMutations').mockReturnValue(mutations as any);
    renderPage(<BusinessesListPage />);
    return hook;
  }

  it('labels each value with its column so the row stacks on a phone', () => {
    setup();
    const row = screen.getByRole('row', { name: /Karachi Grill/ });
    const labels = within(row).getAllByRole('cell').map((c) => c.getAttribute('data-label'));
    expect(labels).toContain('Business');
    expect(labels).toContain('Owner');
    expect(labels).toContain('Status');
  });

  it('offers only the filters the server applies (type and status)', () => {
    setup();
    expect(screen.getByLabelText('Type')).toBeTruthy();
    expect(screen.getByLabelText('Status')).toBeTruthy();
    expect(screen.queryByText('Plan: All')).toBeNull();
    expect(screen.queryByText('Onboarding: All')).toBeNull();
    expect(screen.queryByText('AI: All')).toBeNull();
  });

  it('rejecting a sign-up asks first and only rejects after confirming', async () => {
    setup();
    fireEvent.click(screen.getByRole('button', { name: 'Actions for Karachi Grill' }));
    fireEvent.click(screen.getByRole('menuitem', { name: /Reject sign-up/ }));
    expect(mutations.rejectBusiness).not.toHaveBeenCalled();
    expect(await screen.findByText('Reject this sign-up?')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Reject sign-up' }));
    await vi.waitFor(() => expect(mutations.rejectBusiness).toHaveBeenCalledWith('biz-p'));
  });

  it('keeps destructive actions in their own group at the end of the menu', () => {
    setup([{ ...pendingBusiness, approval_status: 'approved' }]);
    fireEvent.click(screen.getByRole('button', { name: 'Actions for Karachi Grill' }));
    const items = screen.getAllByRole('menuitem').map((i) => i.textContent?.trim());
    const careful = items.indexOf('Suspend business…');
    expect(careful).toBeGreaterThan(items.indexOf('Open Business 360'));
    expect(items.slice(careful)).toEqual(['Suspend business…', 'Archive…', 'Delete permanently…']);
  });

  it('the AI switch says what it does for that business', () => {
    setup([{ ...pendingBusiness, approval_status: 'approved', ai_enabled: true }]);
    const toggle = screen.getByRole('button', { name: 'AI assistant for Karachi Grill: on, turn off' });
    expect(toggle.getAttribute('aria-pressed')).toBe('true');
  });
});

import { UsersListPage } from '../features/superadmin/pages/UsersListPage';
import { ActivityLogsPage } from '../features/superadmin/pages/ActivityLogsPage';

describe('Users and activity logs', () => {
  function users(n: number) {
    return Array.from({ length: n }, (_, i) => ({
      id: `u${i + 1}`, name: `User ${i + 1}`, email: `user${i + 1}@example.pk`, role: i === 0 ? 'Owner' : 'Staff', status: 'active',
      businessId: 'b1', businessName: 'Burger Barn', joinedAt: '1 Nov 2026', lastLoginAt: 'Today',
    }));
  }

  it('the users pager really pages: page 2 shows the next ten users', () => {
    vi.spyOn(superadminHooks, 'useSuperAdminUsers').mockReturnValue({ data: { users: users(12) }, isLoading: false } as any);
    vi.spyOn(superadminHooks, 'useSuperAdminMutations').mockReturnValue({ sendPasswordReset: vi.fn() } as any);
    renderPage(<UsersListPage />);
    expect(screen.getByText('User 10')).toBeTruthy();
    expect(screen.queryByText('User 11')).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Next page' }));
    expect(screen.getByText('User 11')).toBeTruthy();
    expect(screen.queryByText('User 1')).toBeNull();
    expect(screen.getByText(/12 in total/)).toBeTruthy();
  });

  it('a role filter shows its summary and can be cleared from it', () => {
    vi.spyOn(superadminHooks, 'useSuperAdminUsers').mockReturnValue({ data: { users: users(3) }, isLoading: false } as any);
    vi.spyOn(superadminHooks, 'useSuperAdminMutations').mockReturnValue({ sendPasswordReset: vi.fn() } as any);
    renderPage(<UsersListPage />);
    fireEvent.change(screen.getByLabelText('Role'), { target: { value: 'Owner' } });
    expect(screen.getByTestId('admin-filter-summary').textContent).toContain('Owner');
    expect(screen.queryByText('User 2')).toBeNull();
    fireEvent.click(within(screen.getByTestId('admin-filter-summary')).getByRole('button', { name: 'Clear filters' }));
    expect(screen.getByText('User 2')).toBeTruthy();
  });

  it('activity logs say plainly when nothing has been recorded, and when a filter matches nothing', () => {
    vi.spyOn(superadminHooks, 'useSuperAdminBusinesses').mockReturnValue({ data: { data: [{ id: 'b1', name: 'Burger Barn' }] } } as any);
    vi.spyOn(superadminHooks, 'useSuperAdminActivityLogs').mockReturnValue({ data: { activities: [] }, isLoading: false, refetch: vi.fn(), isRefetching: false } as any);
    renderPage(<ActivityLogsPage />);
    expect(screen.getByText('No activity has been recorded yet.')).toBeTruthy();
    fireEvent.change(screen.getByLabelText('Kind'), { target: { value: 'ai' } });
    expect(screen.getByText('Nothing matches these filters.')).toBeTruthy();
    expect(screen.getByTestId('admin-filter-summary').textContent).toContain('AI replies');
  });

  it('activity rows name the kind in words, without emoji', () => {
    vi.spyOn(superadminHooks, 'useSuperAdminBusinesses').mockReturnValue({ data: { data: [{ id: 'b1', name: 'Burger Barn', type: 'restaurant' }] } } as any);
    vi.spyOn(superadminHooks, 'useSuperAdminActivityLogs').mockReturnValue({
      data: { activities: [{ id: 'l1', timestamp: '10:02', actionType: 'ai', actorName: 'Assistant', action: 'Replied', businessId: 'b1', businessName: 'Burger Barn', details: 'Menu sent' }] },
      isLoading: false, refetch: vi.fn(), isRefetching: false,
    } as any);
    renderPage(<ActivityLogsPage />);
    const row = screen.getByRole('row', { name: /Replied/ });
    expect(within(row).getByText('AI reply')).toBeTruthy();
    expect(document.body.textContent).not.toMatch(/\u{1F3EC}/u);
  });
});

import { WhatsAppMonitoringPage } from '../features/superadmin/pages/WhatsAppMonitoringPage';

describe('WhatsApp monitoring', () => {
  const sessions = [
    { id: 's1', businessId: 'b1', businessName: 'Burger Barn', businessType: 'restaurant', number: '+92 300 1112233', status: 'connected', connectionMethod: 'Meta Cloud API', lastIncomingAt: '2 min ago', lastSyncAt: '1 min ago', failedCount: 0 },
    { id: 's2', businessId: 'b2', businessName: 'Karachi Grill', businessType: 'restaurant', number: '+92 301 4445566', status: 'disconnected', lastIncomingAt: 'Yesterday', lastSyncAt: 'Yesterday', failedCount: 0 },
  ];

  it('lists only the connections with a real problem, each with one action', () => {
    vi.spyOn(superadminHooks, 'useSuperAdminGatewaySessions').mockReturnValue({ data: { sessions, connected_count: 1, disconnected_count: 1 }, isLoading: false, refetch: vi.fn(), isRefetching: false } as any);
    renderPage(<WhatsAppMonitoringPage />);
    const list = screen.getByTestId('wa-attention-list');
    expect(within(list).getByText(/Karachi Grill/)).toBeTruthy();
    expect(within(list).queryByText(/Burger Barn/)).toBeNull();
    expect(within(list).getAllByRole('button', { name: 'Open connection' })).toHaveLength(1);
  });

  it('never invents a connection method the server did not send', () => {
    vi.spyOn(superadminHooks, 'useSuperAdminGatewaySessions').mockReturnValue({ data: { sessions }, isLoading: false, refetch: vi.fn(), isRefetching: false } as any);
    renderPage(<WhatsAppMonitoringPage />);
    const row = screen.getByRole('row', { name: /Karachi Grill/ });
    expect(within(row).getByText('Not recorded')).toBeTruthy();
    expect(document.body.textContent).not.toContain('QR Code');
  });

  it('says plainly when no business has connected yet', () => {
    vi.spyOn(superadminHooks, 'useSuperAdminGatewaySessions').mockReturnValue({ data: { sessions: [] }, isLoading: false, refetch: vi.fn(), isRefetching: false } as any);
    renderPage(<WhatsAppMonitoringPage />);
    expect(screen.getByText('No business has connected WhatsApp yet.')).toBeTruthy();
    expect(screen.queryByTestId('wa-attention-list')).toBeNull();
  });
});

import { superAdminApi } from '../api/superadmin.api';
import { adminAiApi } from '../features/superadmin/ai/api/adminAiApi';
import { PlatformSettingsPage } from '../features/superadmin/pages/PlatformSettingsPage';

describe('Fixes found in the screenshots', () => {
  it('Platform settings that fail to load say so, with a retry, instead of loading for ever', async () => {
    vi.spyOn(superAdminApi, 'getPlatformSettings').mockRejectedValue(new Error('down'));
    vi.spyOn(adminAiApi, 'getModels').mockResolvedValue([] as any);
    renderPage(<PlatformSettingsPage />);
    expect(await screen.findByText('Unable to load platform settings')).toBeTruthy();
    expect(screen.getByRole('button', { name: /Retry/ })).toBeTruthy();
  });

  it('Business 360 never prints "Invalid Date" for a last-active value that is not a date', () => {
    const src = read('../features/superadmin/pages/Business360DetailPage.tsx');
    expect(src).toContain('lastActiveAt: shownDate(apiDetail.lastActiveAt)');
    expect(src).toMatch(/Number\.isNaN\(d\.getTime\(\)\) \? String\(value\)/);
    expect(src).not.toContain('business.type.toUpperCase()');
  });

  it('table links on phones are 44px targets, not bare inline text', () => {
    for (const f of ['UsersListPage', 'ActivityLogsPage', 'BusinessIssuesPage', 'DashboardPage']) {
      expect(read(`../features/superadmin/pages/${f}.tsx`)).toMatch(/<Link[^>]*inline-flex min-h-11 items-center/);
    }
  });
});

describe('SuperAdmin tokens and copy guards', () => {
  const files = [
    '../features/superadmin/pages/DashboardPage.tsx',
    '../features/superadmin/pages/SuperAdminLayoutPage.tsx',
    '../features/superadmin/components/AdminSidebar.tsx',
    '../features/superadmin/components/AdminHeader.tsx',
    '../features/superadmin/components/AdminStatCard.tsx',
    '../features/superadmin/components/AdminDataTable.tsx',
    '../features/superadmin/components/FilterBar.tsx',
    '../features/superadmin/components/StatusBadge.tsx',
    '../features/superadmin/components/BusinessTypeBadge.tsx',
    '../features/superadmin/pages/BusinessesListPage.tsx',
    '../features/superadmin/pages/Business360DetailPage.tsx',
    '../features/superadmin/components/BusinessDetailHeader.tsx',
    '../features/superadmin/components/FeatureAccessRow.tsx',
    '../features/superadmin/components/AgentBotCard.tsx',
    '../features/superadmin/pages/UsersListPage.tsx',
    '../features/superadmin/pages/ActivityLogsPage.tsx',
    '../features/superadmin/pages/BusinessIssuesPage.tsx',
    '../features/superadmin/pages/WhatsAppMonitoringPage.tsx',
    '../features/superadmin/pages/AiUsageMonitoringPage.tsx',
    '../features/superadmin/pages/PlatformSettingsPage.tsx',
    '../features/superadmin/pages/PlansBillingPage.tsx',
    '../features/superadmin/ai/AiBusinessUsage.tsx',
    '../features/superadmin/ai/AiDiagnostics.tsx',
    '../features/superadmin/ai/AiModelCatalogPanel.tsx',
    '../features/superadmin/ai/AiUsageUi.tsx',
    '../features/superadmin/ai/business/BusinessUsageApiPanel.tsx',
  ];
  it.each(files)('%s uses tokens only: no raw hex, no direct green/emerald/rose/amber classes, no uppercase eyebrows, no transition-all', (file) => {
    const src = read(file);
    expect(src).not.toMatch(/#[0-9a-fA-F]{6}\b/);
    expect(src).not.toMatch(/\b(?:bg|text|border|ring)-(?:green|emerald|rose|amber|slate|gray|purple|indigo|teal|blue|orange|pink)-\d/);
    expect(src).not.toMatch(/\buppercase\b/);
    expect(src).not.toMatch(/transition-all/);
    expect(src).not.toMatch(/animate-pulse/);
  });
});

describe('App-wide small fixes', () => {
  it('native checkboxes and radios use the accent, not the browser blue', () => {
    expect(read('../index.css')).toMatch(/input\[type="checkbox"\][\s\S]*?accent-color: var\(--accent\)/);
  });
  it('the sign-in logo is large enough to read', () => {
    expect(read('../features/auth/AuthShell.tsx')).toMatch(/logo\.png" alt="OrderPilot" className="h-14/);
  });
});
