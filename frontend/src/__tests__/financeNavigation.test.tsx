// @vitest-environment jsdom
import React from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { FinancePage } from '../features/superadmin/pages/FinancePage';
import { PRIMARY_DESTINATIONS, resolveFinanceRedirect, restaurantProfilePath } from '../features/superadmin/finance/financeRoutes';

const { section } = vi.hoisted(() => ({ section: (name: string) => () => <div data-testid={`mock-${name}`}>{name}</div> }));
vi.mock('../features/superadmin/finance/FinanceOverview', () => ({ FinanceOverview: section('overview') }));
vi.mock('../features/superadmin/finance/FinanceRestaurantsDirectory', () => ({ FinanceRestaurantsDirectory: section('restaurants') }));
vi.mock('../features/superadmin/finance/FinanceWalletTopUps', () => ({ FinanceWalletTopUps: section('wallets') }));
vi.mock('../features/superadmin/finance/FinanceTransactions', () => ({ FinanceTransactions: section('transactions') }));
vi.mock('../features/superadmin/finance/FinanceWhatsApp', () => ({ FinanceWhatsApp: section('whatsapp') }));
vi.mock('../features/superadmin/finance/FinanceCosts', () => ({ FinanceCosts: section('ai-costs') }));
vi.mock('../features/superadmin/finance/plans/PlanBuilder', () => ({ PlanBuilder: section('plans') }));
vi.mock('../features/superadmin/finance/FinanceSettings', () => ({ FinanceSettings: section('settings') }));
vi.mock('../features/superadmin/finance/payg/PaygIncidents', () => ({ PaygIncidents: section('incidents') }));

afterEach(cleanup);

const redirect = (query: string) => resolveFinanceRedirect(new URLSearchParams(query));

describe('Finance navigation', () => {
  it('has exactly nine destinations in one level, no legacy link, and nothing nested', () => {
    expect(PRIMARY_DESTINATIONS.map((d) => d.label)).toEqual([
      'Overview', 'Restaurants', 'Wallets & Top-ups', 'Transactions & Audit', 'Subscription Payments', 'WhatsApp Billing', 'AI Costs', 'Plans', 'Finance Settings',
    ]);
    const client = new QueryClient();
    render(<QueryClientProvider client={client}><MemoryRouter initialEntries={['/admin/finance']}><Routes><Route path="/admin/finance" element={<FinancePage />} /></Routes></MemoryRouter></QueryClientProvider>);
    const nav = screen.getByRole('navigation', { name: 'Finance' });
    expect(nav.querySelectorAll('a')).toHaveLength(9);
    expect(screen.queryByTestId('finance-nav-legacy')).toBeNull();
    expect(screen.queryAllByRole('tab')).toHaveLength(0); // no tab bars anywhere on the page
    expect(screen.getByTestId('finance-nav-overview').getAttribute('aria-current')).toBe('page');
    expect(nav.textContent).not.toMatch(/legacy|weekly/i);
  });

  it('highlights the destination of the current section and shows its content', () => {
    const client = new QueryClient();
    render(<QueryClientProvider client={client}><MemoryRouter initialEntries={['/admin/finance?section=whatsapp']}><Routes><Route path="/admin/finance" element={<FinancePage />} /></Routes></MemoryRouter></QueryClientProvider>);
    expect(screen.getByTestId('mock-whatsapp')).toBeTruthy();
    expect(screen.getByTestId('finance-nav-whatsapp').getAttribute('aria-current')).toBe('page');
    expect(screen.getByTestId('finance-nav-overview').getAttribute('aria-current')).toBeNull();
  });

  it('keeps incident history under Restaurants in the navigation', () => {
    const client = new QueryClient();
    render(<QueryClientProvider client={client}><MemoryRouter initialEntries={['/admin/finance?section=incidents']}><Routes><Route path="/admin/finance" element={<FinancePage />} /></Routes></MemoryRouter></QueryClientProvider>);
    expect(screen.getByTestId('mock-incidents')).toBeTruthy();
    expect(screen.getByTestId('finance-nav-restaurants').getAttribute('aria-current')).toBe('page');
  });

  it('falls back to the overview for an unknown section', () => {
    const client = new QueryClient();
    render(<QueryClientProvider client={client}><MemoryRouter initialEntries={['/admin/finance?section=bogus']}><Routes><Route path="/admin/finance" element={<FinancePage />} /></Routes></MemoryRouter></QueryClientProvider>);
    expect(screen.getByTestId('mock-overview')).toBeTruthy();
  });
});

describe('links of the previous Finance layout', () => {
  it('maps every old section onto its new destination and keeps useful parameters', () => {
    // Weekly billing has been retired: its old destinations land on the Overview.
    expect(redirect('section=payments&business_id=b1')).toBe('/admin/finance');
    expect(redirect('section=legacy')).toBe('/admin/finance');
    expect(redirect('section=legacy&view=bills')).toBe('/admin/finance');
    expect(redirect('section=wallet-topups&business_id=b1')).toBe('/admin/finance?business_id=b1&section=wallets');
    expect(redirect('section=costs&period=previous')).toBe('/admin/finance?period=previous&section=ai-costs');
    expect(redirect('section=setup')).toBe('/admin/finance?section=settings');
    expect(redirect('section=payg')).toBe('/admin/finance?section=overview');
    expect(redirect('section=payg&payg=incidents')).toBe('/admin/finance?section=incidents');
    expect(redirect('section=payg&payg=whatsapp')).toBe('/admin/finance?section=whatsapp');
    expect(redirect('section=payg&payg=pricing')).toBe('/admin/finance?section=settings&s=pricing');
    expect(redirect('section=payg&payg=restaurants&pcohort=negative')).toBe('/admin/finance?pcohort=negative&section=restaurants');
  });

  it('opens the full-page profile for drawer deep links, at the right part of the page', () => {
    expect(redirect('section=restaurants&business_id=b1&detail_tab=overview')).toBe('/admin/finance/restaurants/b1');
    expect(redirect('section=restaurants&business_id=b1&detail_tab=settings')).toBe('/admin/finance/restaurants/b1#controls');
    expect(redirect('section=restaurants&business_id=b1&detail_tab=wallet')).toBe('/admin/finance/restaurants/b1#activity');
    expect(redirect('section=payg&payg=restaurants&business_id=b1&detail_tab=payg&pa=whatsapp')).toBe('/admin/finance/restaurants/b1#whatsapp');
  });

  it('leaves current destinations alone, including the plain restaurant directory', () => {
    expect(redirect('section=restaurants')).toBeNull();
    expect(redirect('section=wallets&business_id=b1')).toBeNull();
    expect(redirect('')).toBeNull();
    expect(restaurantProfilePath('a b')).toBe('/admin/finance/restaurants/a%20b');
  });

  it('redirects in the page itself, replacing history so Back does not loop', () => {
    function Where() { const l = useLocation(); return <span data-testid="where">{l.pathname + l.search}</span>; }
    const client = new QueryClient();
    render(
      <QueryClientProvider client={client}>
        <MemoryRouter initialEntries={['/admin/finance?section=wallet-topups']}>
          <Routes><Route path="/admin/finance" element={<><FinancePage /><Where /></>} /></Routes>
        </MemoryRouter>
      </QueryClientProvider>,
    );
    expect(screen.getByTestId('where').textContent).toBe('/admin/finance?section=wallets');
    expect(screen.getByTestId('mock-wallets')).toBeTruthy();
  });
});
