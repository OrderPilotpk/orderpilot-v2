// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { FinanceSettings } from '../features/superadmin/finance/FinanceSettings';
import {
  commercialBillingAdminApi,
  type CommercialPolicyAuditRow,
  type CommercialReceivingAccount,
} from '../features/superadmin/api/commercialBillingAdminApi';
import { toast } from 'sonner';

const api = vi.hoisted(() => ({
  setupAudit: vi.fn(),
  receivingAccounts: vi.fn(),
  createReceivingAccount: vi.fn(),
  updateReceivingAccount: vi.fn(),
  paygPricing: vi.fn(),
}));

const prepaid = vi.hoisted(() => ({ config: vi.fn(), catalog: vi.fn(), whatsappRates: vi.fn() }));
vi.mock('../features/superadmin/api/prepaidAdminApi', async (importOriginal) => ({ ...(await importOriginal<object>()), prepaidAdminApi: prepaid }));

vi.mock('../features/superadmin/api/commercialBillingAdminApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/superadmin/api/commercialBillingAdminApi')>();
  return {
    ...actual,
    commercialBillingAdminApi: api,
  };
});

vi.mock('sonner', () => ({
  toast: {
    success: vi.fn(),
    error: vi.fn(),
    info: vi.fn(),
  },
}));

const mockAuditRows: CommercialPolicyAuditRow[] = [
  {
    id: 'audit-1',
    action: 'policy_updated',
    reason: 'Updated commission fee for new quarter',
    actor_id: 'user-admin-1',
    actor: { name: 'Admin One', email: 'admin1@orderpilot.pk' },
    before: { default_rate_basis_points: 800 },
    after: { default_rate_basis_points: 1000 },
    created_at: '2026-10-04T10:00:00Z',
  },
  {
    id: 'audit-2',
    action: 'receiving_account_created',
    reason: 'Initial platform bank account setup',
    actor_id: null,
    actor: null,
    before: null,
    after: { method: 'bank_transfer', label: 'Meezan Bank' },
    created_at: '2026-10-01T08:00:00Z',
  },
];

const mockReceivingAccounts: CommercialReceivingAccount[] = [
  {
    id: 'rec-acc-1',
    method: 'bank_transfer',
    label: 'Primary Meezan Corporate',
    provider_name: 'Meezan Bank',
    account_title: 'OrderPilot Technologies Pvt Ltd',
    account_number: '01020304050607',
    iban: 'PK64MEZN0001020304050607',
    raast_id: null,
    instructions: 'Include COM reference in description',
    is_active: true,
    display_order: 1,
    created_at: '2026-10-01T08:00:00Z',
    updated_at: '2026-10-01T08:00:00Z',
  },
  {
    id: 'rec-acc-2',
    method: 'raast',
    label: 'OrderPilot Instant Raast',
    provider_name: null,
    account_title: 'OrderPilot Technologies Pvt Ltd',
    account_number: null,
    iban: null,
    raast_id: 'orderpilot@raast',
    instructions: 'Instant 24/7 bank settlement',
    is_active: true,
    display_order: 2,
    created_at: '2026-10-02T08:00:00Z',
    updated_at: '2026-10-02T08:00:00Z',
  },
  {
    id: 'rec-acc-3',
    method: 'easypaisa',
    label: 'OrderPilot Easypaisa Wallet',
    provider_name: 'Telenor Microfinance Bank',
    account_title: 'OrderPilot Technologies Pvt Ltd',
    account_number: '03001234567',
    iban: null,
    raast_id: null,
    instructions: null,
    is_active: false,
    display_order: 3,
    created_at: '2026-10-03T08:00:00Z',
    updated_at: '2026-10-03T08:00:00Z',
  },
];

let root: Root;
let container: HTMLDivElement;

const flush = async () => {
  await act(async () => {
    await Promise.resolve();
  });
};

const click = async (element: Element) => {
  await act(async () => {
    (element as HTMLElement).click();
  });
  await flush();
};

const input = async (element: HTMLInputElement, value: string) => {
  await act(async () => {
    const setter = Object.getOwnPropertyDescriptor(Object.getPrototypeOf(element), 'value')?.set;
    setter?.call(element, value);
    element.dispatchEvent(new Event('input', { bubbles: true }));
    element.dispatchEvent(new Event('change', { bubbles: true }));
  });
  await flush();
};

const ADVANCED = '/admin/finance?section=settings&s=advanced';
const FUNDING = '/admin/finance?section=settings&s=funding';

function renderComponent(initialRoute = ADVANCED) {
  container = document.createElement('div');
  document.body.appendChild(container);
  root = createRoot(container);
  const client = new QueryClient({
    defaultOptions: {
      queries: { retry: false, gcTime: 0 },
      mutations: { retry: false },
    },
  });

  act(() => {
    root.render(
      <QueryClientProvider client={client}>
        <MemoryRouter initialEntries={[initialRoute]}>
          <Routes>
            <Route path="/admin/finance" element={<FinanceSettings />} />
          </Routes>
        </MemoryRouter>
      </QueryClientProvider>
    );
  });

  return vi.waitFor(() => {
    expect(document.querySelector('[data-testid="rates-section"], [data-testid="funding-methods-list"], [data-testid="funding-methods-none"]')).toBeTruthy();
  });
}

describe('Finance Settings: Advanced and Wallet Funding', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    (globalThis as any).IS_REACT_ACT_ENVIRONMENT = true;
    api.setupAudit.mockResolvedValue({
      data: mockAuditRows,
      meta: { current_page: 1, last_page: 1, per_page: 15, total: 2 },
    });
    api.receivingAccounts.mockResolvedValue([]);
    api.paygPricing.mockRejectedValue(new Error('not under test here'));
    prepaid.config.mockResolvedValue({ items: [], facts: { addon_catalog_versions: 0, addon_catalog_versions_approved: 0, addon_skus_sellable_now: 0, meta_pass_through: 'not_implemented', automatic_addon_renewal: 'not_implemented' }, notes: [] });
    prepaid.catalog.mockResolvedValue({ addon_purchases_enabled: false, features: [], skus: [], versions: [] });
    prepaid.whatsappRates.mockResolvedValue([]);
  });

  afterEach(() => {
    if (root) {
      act(() => root.unmount());
    }
    if (container && container.parentNode) {
      container.parentNode.removeChild(container);
    }
  });

  it('renders policy history with actor, reason, action, and handles null actor safely', async () => {
    await renderComponent();
    await vi.waitFor(() => expect(document.body.textContent).toContain('Billing policy updated'));

    // Check Section D
    expect(document.body.textContent).toContain('Policy History');
    expect(document.body.textContent).toContain('Billing policy updated');
    expect(document.body.textContent).toContain('Receiving account added');

    // Row 1 actor
    expect(document.body.textContent).toContain('Admin One');
    expect(document.body.textContent).toContain('admin1@orderpilot.pk');
    expect(document.body.textContent).toContain('Updated commission fee for new quarter');

    // Row 2 null actor -> "System / unavailable"
    expect(document.body.textContent).toContain('System / unavailable');
    expect(document.body.textContent).not.toContain('fake-admin');
  });

  it('keeps rate card, technical details and policy history together under Advanced, in that order, with no weekly billing editor', async () => {
    await renderComponent();
    await vi.waitFor(() => expect(document.querySelector('[data-testid="rates-section"]')).toBeTruthy());
    const body = document.body.textContent ?? '';
    const at = (s: string) => body.indexOf(s);
    expect(at('WhatsApp rate card')).toBeLessThan(at('Technical details'));
    expect(at('Technical details')).toBeLessThan(at('Policy History'));
    // Weekly billing is retired: its rules, reminders and payment-terms editor are gone.
    expect(body).not.toContain('Legacy weekly billing rules');
    expect(body).not.toContain('Commercial Billing Rules');
    expect(body).not.toContain('Automatic Reminders');
    expect(document.querySelector('#default-fee-rate')).toBeNull();
    // Pay-as-you-go pricing and receiving accounts are not on this page any more.
    expect(body).not.toContain('Commission terms in force now');
    expect(body).not.toContain('OrderPilot Receiving Accounts');
  });

  it('names the section Advanced (not Advanced & Legacy) in the settings list', async () => {
    await renderComponent();
    const rail = document.querySelector('[data-testid="settings-rail"]')!;
    expect(rail.textContent).toContain('Advanced');
    expect(rail.textContent).not.toMatch(/legacy|weekly/i);
  });

  it('points to the restaurant profile for per-restaurant account limits instead of editing them here', async () => {
    await renderComponent();
    const pointer = document.querySelector('[data-testid="settings-account-limits-pointer"]')!;
    expect(pointer.textContent).toContain('Account limits and collection protection are set per restaurant');
    expect(pointer.querySelector('a')?.getAttribute('href')).toBe('/admin/finance?section=restaurants');
    expect(document.body.textContent).not.toContain('PK00FAKE');
  });

  describe('Receiving Accounts Section', () => {
    it('renders empty receiving accounts state truthfully with no placeholder accounts', async () => {
      api.receivingAccounts.mockResolvedValue([]);
      await renderComponent(FUNDING);

      expect(document.querySelector('[data-testid="receiving-accounts-section"]')).toBeTruthy();
      expect(document.querySelector('[data-testid="receiving-accounts-empty"]')).toBeTruthy();
      expect(document.body.textContent).toContain('No receiving accounts configured yet.');
      expect(document.body.textContent).toContain('Restaurants will not have an OrderPilot payment destination until one is added.');
      expect(document.body.textContent).not.toContain('Coming in next phase');
    });

    it('renders real receiving accounts across bank, Raast, and wallet methods with active/inactive badges', async () => {
      api.receivingAccounts.mockResolvedValue(mockReceivingAccounts);
      await renderComponent(FUNDING);

      expect(document.querySelector('[data-testid="receiving-accounts-list"]')).toBeTruthy();
      expect(document.body.textContent).toContain('Primary Meezan Corporate');
      expect(document.body.textContent).toContain('Meezan Bank');
      expect(document.body.textContent).toContain('PK64MEZN0001020304050607');
      expect(document.body.textContent).toContain('OrderPilot Instant Raast');
      expect(document.body.textContent).toContain('orderpilot@raast');
      expect(document.body.textContent).toContain('OrderPilot Easypaisa Wallet');
      expect(document.body.textContent).toContain('03001234567');

      // Check badges
      const activeBadges = [...document.querySelectorAll('[data-testid^="receiving-account-card-"]')].filter(
        (card) => card.textContent?.includes('Active')
      );
      expect(activeBadges.length).toBe(2);

      const inactiveBadges = [...document.querySelectorAll('[data-testid^="receiving-account-card-"]')].filter(
        (card) => card.textContent?.includes('Inactive')
      );
      expect(inactiveBadges.length).toBe(1);
    });

    it('supports multiple active receiving accounts simultaneously', async () => {
      api.receivingAccounts.mockResolvedValue(mockReceivingAccounts);
      await renderComponent(FUNDING);

      const card1 = document.querySelector('[data-testid="receiving-account-card-rec-acc-1"]');
      const card2 = document.querySelector('[data-testid="receiving-account-card-rec-acc-2"]');
      expect(card1?.textContent).toContain('Active');
      expect(card2?.textContent).toContain('Active');
    });

    it('validates and creates a bank receiving account with reason', async () => {
      api.receivingAccounts.mockResolvedValue([]);
      api.createReceivingAccount.mockResolvedValue(mockReceivingAccounts[0]);

      await renderComponent(FUNDING);

      const addBtn = document.querySelector('[data-testid="add-receiving-account-btn"]')!;
      await click(addBtn);

      const labelInput = document.querySelector('#receiving-account-label') as HTMLInputElement;
      const titleInput = document.querySelector('#receiving-account-title') as HTMLInputElement;
      const providerInput = document.querySelector('#receiving-account-provider') as HTMLInputElement;
      const ibanInput = document.querySelector('#receiving-account-iban') as HTMLInputElement;
      const reasonInput = document.querySelector('#receiving-account-reason') as HTMLInputElement;

      await input(labelInput, 'Primary Meezan Corporate');
      await input(titleInput, 'OrderPilot Technologies Pvt Ltd');
      await input(providerInput, 'Meezan Bank');
      await input(ibanInput, 'PK64MEZN0001020304050607');
      await input(reasonInput, 'Adding primary settlement account');

      const submitBtn = document.querySelector('[data-testid="receiving-account-submit-btn"]') as HTMLButtonElement;
      expect(submitBtn.disabled).toBe(false);

      await click(submitBtn);

      expect(api.createReceivingAccount).toHaveBeenCalledWith({
        method: 'bank_transfer',
        label: 'Primary Meezan Corporate',
        account_title: 'OrderPilot Technologies Pvt Ltd',
        provider_name: 'Meezan Bank',
        account_number: null,
        iban: 'PK64MEZN0001020304050607',
        raast_id: null,
        instructions: null,
        display_order: 0,
        is_active: true,
        reason: 'Adding primary settlement account',
      });
      expect(toast.success).toHaveBeenCalledWith('Receiving account added');
    });

    it('creates a Raast receiving account requiring raast_id without requiring bank fields', async () => {
      api.receivingAccounts.mockResolvedValue([]);
      api.createReceivingAccount.mockResolvedValue(mockReceivingAccounts[1]);

      await renderComponent(FUNDING);

      const addBtn = document.querySelector('[data-testid="add-receiving-account-btn"]')!;
      await click(addBtn);

      // Switch to Raast
      const raastMethodBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('Raast'))!;
      await click(raastMethodBtn);

      expect(document.querySelector('#receiving-account-raast-id')).toBeTruthy();
      expect(document.querySelector('#receiving-account-iban')).toBeNull();

      const labelInput = document.querySelector('#receiving-account-label') as HTMLInputElement;
      const titleInput = document.querySelector('#receiving-account-title') as HTMLInputElement;
      const raastIdInput = document.querySelector('#receiving-account-raast-id') as HTMLInputElement;
      const reasonInput = document.querySelector('#receiving-account-reason') as HTMLInputElement;

      await input(labelInput, 'Instant Raast Settlement');
      await input(titleInput, 'OrderPilot Technologies Pvt Ltd');
      await input(raastIdInput, 'orderpilot@raast');
      await input(reasonInput, 'Enable Raast instant payment destination');

      const submitBtn = document.querySelector('[data-testid="receiving-account-submit-btn"]') as HTMLButtonElement;
      expect(submitBtn.disabled).toBe(false);

      await click(submitBtn);

      expect(api.createReceivingAccount).toHaveBeenCalledWith({
        method: 'raast',
        label: 'Instant Raast Settlement',
        account_title: 'OrderPilot Technologies Pvt Ltd',
        provider_name: null,
        account_number: null,
        iban: null,
        raast_id: 'orderpilot@raast',
        instructions: null,
        display_order: 0,
        is_active: true,
        reason: 'Enable Raast instant payment destination',
      });
      expect(toast.success).toHaveBeenCalledWith('Receiving account added');
    });

    it('creates an Easypaisa / JazzCash account requiring wallet account number', async () => {
      api.receivingAccounts.mockResolvedValue([]);
      api.createReceivingAccount.mockResolvedValue(mockReceivingAccounts[2]);

      await renderComponent(FUNDING);

      const addBtn = document.querySelector('[data-testid="add-receiving-account-btn"]')!;
      await click(addBtn);

      const easypaisaMethodBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('Easypaisa'))!;
      await click(easypaisaMethodBtn);

      const labelInput = document.querySelector('#receiving-account-label') as HTMLInputElement;
      const titleInput = document.querySelector('#receiving-account-title') as HTMLInputElement;
      const numberInput = document.querySelector('#receiving-account-number') as HTMLInputElement;
      const reasonInput = document.querySelector('#receiving-account-reason') as HTMLInputElement;

      await input(labelInput, 'Easypaisa Merchant');
      await input(titleInput, 'OrderPilot Technologies Pvt Ltd');
      await input(numberInput, '03001234567');
      await input(reasonInput, 'Setup Easypaisa merchant wallet');

      const submitBtn = document.querySelector('[data-testid="receiving-account-submit-btn"]') as HTMLButtonElement;
      expect(submitBtn.disabled).toBe(false);

      await click(submitBtn);

      expect(api.createReceivingAccount).toHaveBeenCalledWith({
        method: 'easypaisa',
        label: 'Easypaisa Merchant',
        account_title: 'OrderPilot Technologies Pvt Ltd',
        provider_name: null,
        account_number: '03001234567',
        iban: null,
        raast_id: null,
        instructions: null,
        display_order: 0,
        is_active: true,
        reason: 'Setup Easypaisa merchant wallet',
      });
    });

    it('allows creating an inactive receiving account by toggling Active Status in Add modal', async () => {
      api.receivingAccounts.mockResolvedValue([]);
      api.createReceivingAccount.mockResolvedValue({
        ...mockReceivingAccounts[2],
        is_active: false,
      });

      await renderComponent(FUNDING);

      const addBtn = document.querySelector('[data-testid="add-receiving-account-btn"]')!;
      await click(addBtn);

      const easypaisaMethodBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('Easypaisa'))!;
      await click(easypaisaMethodBtn);

      const labelInput = document.querySelector('#receiving-account-label') as HTMLInputElement;
      const titleInput = document.querySelector('#receiving-account-title') as HTMLInputElement;
      const numberInput = document.querySelector('#receiving-account-number') as HTMLInputElement;
      const reasonInput = document.querySelector('#receiving-account-reason') as HTMLInputElement;

      await input(labelInput, 'Secondary Easypaisa Wallet');
      await input(titleInput, 'OrderPilot Technologies Pvt Ltd');
      await input(numberInput, '03007654321');
      await input(reasonInput, 'Add backup wallet in inactive state');

      // Toggle Active status switch to false
      const activeSwitch = document.querySelector('#receiving-account-is-active') as HTMLButtonElement;
      expect(activeSwitch).toBeTruthy();
      expect(activeSwitch.getAttribute('data-state')).toBe('checked');
      await click(activeSwitch);

      const submitBtn = document.querySelector('[data-testid="receiving-account-submit-btn"]') as HTMLButtonElement;
      await click(submitBtn);

      expect(api.createReceivingAccount).toHaveBeenCalledWith({
        method: 'easypaisa',
        label: 'Secondary Easypaisa Wallet',
        account_title: 'OrderPilot Technologies Pvt Ltd',
        provider_name: null,
        account_number: '03007654321',
        iban: null,
        raast_id: null,
        instructions: null,
        display_order: 0,
        is_active: false,
        reason: 'Add backup wallet in inactive state',
      });
    });

    it('hydrates real values into edit modal and saves partial changes with reason', async () => {
      api.receivingAccounts.mockResolvedValue(mockReceivingAccounts);
      api.updateReceivingAccount.mockResolvedValue({
        ...mockReceivingAccounts[0],
        instructions: 'New payment reference requirement',
      });

      await renderComponent(FUNDING);

      const card1 = document.querySelector('[data-testid="receiving-account-card-rec-acc-1"]')!;
      const editBtn = [...card1.querySelectorAll('button')].find((b) => b.textContent?.includes('Edit'))!;
      await click(editBtn);

      const labelInput = document.querySelector('#receiving-account-label') as HTMLInputElement;
      expect(labelInput.value).toBe('Primary Meezan Corporate');

      const instructionsInput = document.querySelector('#receiving-account-instructions') as HTMLInputElement;
      await input(instructionsInput, 'New payment reference requirement');

      const reasonInput = document.querySelector('#receiving-account-reason') as HTMLInputElement;
      await input(reasonInput, 'Update instructions for invoice reference');

      const saveBtn = document.querySelector('[data-testid="receiving-account-submit-btn"]') as HTMLButtonElement;
      expect(saveBtn.disabled).toBe(false);
      await click(saveBtn);

      expect(api.updateReceivingAccount).toHaveBeenCalledWith('rec-acc-1', {
        reason: 'Update instructions for invoice reference',
        instructions: 'New payment reference requirement',
      });
      const patchCall = api.updateReceivingAccount.mock.calls[0][1];
      expect(patchCall).not.toHaveProperty('label');
      expect(patchCall).not.toHaveProperty('account_title');
      expect(patchCall).not.toHaveProperty('provider_name');
      expect(patchCall).not.toHaveProperty('account_number');
      expect(patchCall).not.toHaveProperty('iban');
      expect(toast.success).toHaveBeenCalledWith('Receiving account updated');
    });

    it('keeps Save button disabled when no fields are modified in edit modal', async () => {
      api.receivingAccounts.mockResolvedValue(mockReceivingAccounts);
      await renderComponent(FUNDING);

      const card1 = document.querySelector('[data-testid="receiving-account-card-rec-acc-1"]')!;
      const editBtn = [...card1.querySelectorAll('button')].find((b) => b.textContent?.includes('Edit'))!;
      await click(editBtn);

      const reasonInput = document.querySelector('#receiving-account-reason') as HTMLInputElement;
      await input(reasonInput, 'Some reason without actual changes');

      const saveBtn = document.querySelector('[data-testid="receiving-account-submit-btn"]') as HTMLButtonElement;
      // Save remains disabled because no fields are dirty
      expect(saveBtn.disabled).toBe(true);
    });

    it('submits partial PATCH with only changed display_order', async () => {
      api.receivingAccounts.mockResolvedValue(mockReceivingAccounts);
      api.updateReceivingAccount.mockResolvedValue({
        ...mockReceivingAccounts[0],
        display_order: 5,
      });

      await renderComponent(FUNDING);
      await vi.waitFor(() => {
        expect(document.querySelector('[data-testid="receiving-account-card-rec-acc-1"]')).toBeTruthy();
      });

      const card1 = document.querySelector('[data-testid="receiving-account-card-rec-acc-1"]')!;
      const editBtn = [...card1.querySelectorAll('button')].find((b) => b.textContent?.includes('Edit'))!;
      await click(editBtn);

      const orderInput = document.querySelector('#receiving-account-display-order') as HTMLInputElement;
      await input(orderInput, '5');

      const reasonInput = document.querySelector('#receiving-account-reason') as HTMLInputElement;
      await input(reasonInput, 'Adjust display prioritization');

      const saveBtn = document.querySelector('[data-testid="receiving-account-submit-btn"]') as HTMLButtonElement;
      expect(saveBtn.disabled).toBe(false);
      await click(saveBtn);

      expect(api.updateReceivingAccount).toHaveBeenCalledWith('rec-acc-1', {
        reason: 'Adjust display prioritization',
        display_order: 5,
      });
      const patchCall = api.updateReceivingAccount.mock.calls[0][1];
      expect(patchCall).not.toHaveProperty('label');
      expect(patchCall).not.toHaveProperty('provider_name');
      expect(patchCall).not.toHaveProperty('instructions');
    });

    it('preserves snapshot baseline during edit and avoids sending untouched fields under concurrent remote changes', async () => {
      const initialAccount: CommercialReceivingAccount = {
        ...mockReceivingAccounts[0],
        label: 'Main Bank',
        instructions: 'Old instructions',
        account_number: '12345',
      };
      api.receivingAccounts.mockResolvedValue([initialAccount]);
      api.updateReceivingAccount.mockResolvedValue({
        ...initialAccount,
        label: 'Primary Bank',
      });

      await renderComponent(FUNDING);

      const card = document.querySelector(`[data-testid="receiving-account-card-${initialAccount.id}"]`)!;
      const editBtn = [...card.querySelectorAll('button')].find((b) => b.textContent?.includes('Edit'))!;
      await click(editBtn);

      // User changes only label
      const labelInput = document.querySelector('#receiving-account-label') as HTMLInputElement;
      await input(labelInput, 'Primary Bank');

      const reasonInput = document.querySelector('#receiving-account-reason') as HTMLInputElement;
      await input(reasonInput, 'Rename account');

      const saveBtn = document.querySelector('[data-testid="receiving-account-submit-btn"]') as HTMLButtonElement;
      expect(saveBtn.disabled).toBe(false);
      await click(saveBtn);

      // Expected PATCH contains only reason and label
      expect(api.updateReceivingAccount).toHaveBeenCalledWith('rec-acc-1', {
        reason: 'Rename account',
        label: 'Primary Bank',
      });
      const patchPayload = api.updateReceivingAccount.mock.calls[0][1];
      expect(patchPayload).not.toHaveProperty('instructions');
      expect(patchPayload).not.toHaveProperty('account_number');
      expect(patchPayload).not.toHaveProperty('provider_name');
      expect(patchPayload).not.toHaveProperty('iban');
      expect(patchPayload).not.toHaveProperty('is_active');
    });

    it('hides Active Status switch in Edit modal and does not accidentally reactivate an inactive account', async () => {
      const inactiveAccount = mockReceivingAccounts[2]; // is_active: false
      expect(inactiveAccount.is_active).toBe(false);
      api.receivingAccounts.mockResolvedValue([inactiveAccount]);
      api.updateReceivingAccount.mockResolvedValue({
        ...inactiveAccount,
        label: 'OrderPilot Updated Wallet',
      });

      await renderComponent(FUNDING);

      const card = document.querySelector(`[data-testid="receiving-account-card-${inactiveAccount.id}"]`)!;
      const editBtn = [...card.querySelectorAll('button')].find((b) => b.textContent?.includes('Edit'))!;
      await click(editBtn);

      // Assert Active Status switch is NOT rendered in Edit modal
      expect(document.querySelector('#receiving-account-is-active')).toBeNull();

      const labelInput = document.querySelector('#receiving-account-label') as HTMLInputElement;
      await input(labelInput, 'OrderPilot Updated Wallet');

      const reasonInput = document.querySelector('#receiving-account-reason') as HTMLInputElement;
      await input(reasonInput, 'Update wallet account label');

      const saveBtn = document.querySelector('[data-testid="receiving-account-submit-btn"]') as HTMLButtonElement;
      expect(saveBtn.disabled).toBe(false);
      await click(saveBtn);

      expect(api.updateReceivingAccount).toHaveBeenCalledWith('rec-acc-3', {
        reason: 'Update wallet account label',
        label: 'OrderPilot Updated Wallet',
      });
      const patchPayload = api.updateReceivingAccount.mock.calls[0][1];
      expect(patchPayload).not.toHaveProperty('is_active');
    });

    it('clears bank identifiers when switching from bank_transfer to easypaisa and submits clean PATCH', async () => {
      const bankAccount: CommercialReceivingAccount = {
        ...mockReceivingAccounts[0],
        account_number: 'BANK123',
        provider_name: 'Meezan Bank',
      };
      api.receivingAccounts.mockResolvedValue([bankAccount]);
      api.updateReceivingAccount.mockResolvedValue({
        ...bankAccount,
        method: 'easypaisa',
        provider_name: null,
        account_number: '03001234567',
        iban: null,
      });

      await renderComponent(FUNDING);

      const card = document.querySelector(`[data-testid="receiving-account-card-${bankAccount.id}"]`)!;
      const editBtn = [...card.querySelectorAll('button')].find((b) => b.textContent?.includes('Edit'))!;
      await click(editBtn);

      // Switch to Easypaisa
      const easypaisaBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('Easypaisa'))!;
      await click(easypaisaBtn);

      // Assert destination-specific fields are cleared in the form
      const numberInput = document.querySelector('#receiving-account-number') as HTMLInputElement;
      expect(numberInput.value).toBe('');
      const providerInput = document.querySelector('#receiving-account-provider') as HTMLInputElement;
      expect(providerInput.value).toBe('');
      expect(document.querySelector('#receiving-account-iban')).toBeNull();
      expect(document.querySelector('#receiving-account-raast-id')).toBeNull();

      // Enter wallet number and reason
      await input(numberInput, '03001234567');
      const reasonInput = document.querySelector('#receiving-account-reason') as HTMLInputElement;
      await input(reasonInput, 'Switch settlement to Easypaisa merchant wallet');

      const saveBtn = document.querySelector('[data-testid="receiving-account-submit-btn"]') as HTMLButtonElement;
      expect(saveBtn.disabled).toBe(false);
      await click(saveBtn);

      expect(api.updateReceivingAccount).toHaveBeenCalledWith('rec-acc-1', {
        method: 'easypaisa',
        provider_name: null,
        account_number: '03001234567',
        iban: null,
        raast_id: null,
        reason: 'Switch settlement to Easypaisa merchant wallet',
      });
      const patchPayload = api.updateReceivingAccount.mock.calls[0][1];
      expect(patchPayload.account_number).not.toBe('BANK123');
      expect(patchPayload.iban).toBeNull();
      expect(patchPayload.provider_name).toBeNull();
    });

    it('clears wallet identifiers when switching from easypaisa to bank_transfer and requires bank details', async () => {
      const walletAccount = mockReceivingAccounts[2];
      api.receivingAccounts.mockResolvedValue([walletAccount]);
      api.updateReceivingAccount.mockResolvedValue({
        ...walletAccount,
        method: 'bank_transfer',
        provider_name: 'Meezan Bank',
        iban: 'PK64MEZN0001020304050607',
        account_number: null,
      });

      await renderComponent(FUNDING);
      await vi.waitFor(() => {
        expect(document.querySelector(`[data-testid="receiving-account-card-${walletAccount.id}"]`)).toBeTruthy();
      });

      const card = document.querySelector(`[data-testid="receiving-account-card-${walletAccount.id}"]`)!;
      const editBtn = [...card.querySelectorAll('button')].find((b) => b.textContent?.includes('Edit'))!;
      await click(editBtn);

      // Switch to Bank Transfer
      const bankBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('Bank Transfer'))!;
      await click(bankBtn);

      // Assert old wallet number and provider are cleared
      const numberInput = document.querySelector('#receiving-account-number') as HTMLInputElement;
      expect(numberInput.value).toBe('');
      const providerInput = document.querySelector('#receiving-account-provider') as HTMLInputElement;
      expect(providerInput.value).toBe('');
      const ibanInput = document.querySelector('#receiving-account-iban') as HTMLInputElement;
      expect(ibanInput.value).toBe('');

      // Enter Bank details and reason
      await input(providerInput, 'Meezan Bank');
      await input(ibanInput, 'PK64MEZN0001020304050607');
      const reasonInput = document.querySelector('#receiving-account-reason') as HTMLInputElement;
      await input(reasonInput, 'Convert wallet account to corporate bank account');

      const saveBtn = document.querySelector('[data-testid="receiving-account-submit-btn"]') as HTMLButtonElement;
      expect(saveBtn.disabled).toBe(false);
      await click(saveBtn);

      expect(api.updateReceivingAccount).toHaveBeenCalledWith('rec-acc-3', {
        method: 'bank_transfer',
        provider_name: 'Meezan Bank',
        account_number: null,
        iban: 'PK64MEZN0001020304050607',
        raast_id: null,
        reason: 'Convert wallet account to corporate bank account',
      });
      const patchPayload = api.updateReceivingAccount.mock.calls[0][1];
      expect(patchPayload.account_number).toBeNull();
    });

    it('clears all bank identifiers when switching from bank_transfer to raast', async () => {
      const bankAccount = mockReceivingAccounts[0];
      api.receivingAccounts.mockResolvedValue([bankAccount]);
      api.updateReceivingAccount.mockResolvedValue({
        ...bankAccount,
        method: 'raast',
        provider_name: null,
        account_number: null,
        iban: null,
        raast_id: 'orderpilot.finance@raast',
      });

      await renderComponent(FUNDING);

      const card = document.querySelector(`[data-testid="receiving-account-card-${bankAccount.id}"]`)!;
      const editBtn = [...card.querySelectorAll('button')].find((b) => b.textContent?.includes('Edit'))!;
      await click(editBtn);

      // Switch to Raast
      const raastBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('Raast'))!;
      await click(raastBtn);

      expect(document.querySelector('#receiving-account-provider')).toBeNull();
      expect(document.querySelector('#receiving-account-iban')).toBeNull();
      expect(document.querySelector('#receiving-account-number')).toBeNull();
      const raastIdInput = document.querySelector('#receiving-account-raast-id') as HTMLInputElement;
      expect(raastIdInput.value).toBe('');

      await input(raastIdInput, 'orderpilot.finance@raast');
      const reasonInput = document.querySelector('#receiving-account-reason') as HTMLInputElement;
      await input(reasonInput, 'Migrate bank account to Raast ID');

      const saveBtn = document.querySelector('[data-testid="receiving-account-submit-btn"]') as HTMLButtonElement;
      expect(saveBtn.disabled).toBe(false);
      await click(saveBtn);

      expect(api.updateReceivingAccount).toHaveBeenCalledWith('rec-acc-1', {
        method: 'raast',
        provider_name: null,
        account_number: null,
        iban: null,
        raast_id: 'orderpilot.finance@raast',
        reason: 'Migrate bank account to Raast ID',
      });
    });

    it('clears Raast ID when switching from raast to jazzcash and requires wallet number', async () => {
      const raastAccount = mockReceivingAccounts[1];
      api.receivingAccounts.mockResolvedValue([raastAccount]);
      api.updateReceivingAccount.mockResolvedValue({
        ...raastAccount,
        method: 'jazzcash',
        raast_id: null,
        account_number: '03009876543',
      });

      await renderComponent(FUNDING);

      const card = document.querySelector(`[data-testid="receiving-account-card-${raastAccount.id}"]`)!;
      const editBtn = [...card.querySelectorAll('button')].find((b) => b.textContent?.includes('Edit'))!;
      await click(editBtn);

      // Switch to JazzCash
      const jazzcashBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('JazzCash'))!;
      await click(jazzcashBtn);

      expect(document.querySelector('#receiving-account-raast-id')).toBeNull();
      const numberInput = document.querySelector('#receiving-account-number') as HTMLInputElement;
      expect(numberInput.value).toBe('');

      await input(numberInput, '03009876543');
      const reasonInput = document.querySelector('#receiving-account-reason') as HTMLInputElement;
      await input(reasonInput, 'Switch Raast destination to JazzCash merchant');

      const saveBtn = document.querySelector('[data-testid="receiving-account-submit-btn"]') as HTMLButtonElement;
      expect(saveBtn.disabled).toBe(false);
      await click(saveBtn);

      expect(api.updateReceivingAccount).toHaveBeenCalledWith('rec-acc-2', {
        method: 'jazzcash',
        provider_name: null,
        account_number: '03009876543',
        iban: null,
        raast_id: null,
        reason: 'Switch Raast destination to JazzCash merchant',
      });
    });

    it('disables an active receiving account with reason and does not call delete', async () => {
      api.receivingAccounts.mockResolvedValue(mockReceivingAccounts);
      api.updateReceivingAccount.mockResolvedValue({
        ...mockReceivingAccounts[0],
        is_active: false,
      });

      await renderComponent(FUNDING);
      await vi.waitFor(() => {
        expect(document.querySelector('[data-testid="receiving-account-card-rec-acc-1"]')).toBeTruthy();
      });

      const card1 = document.querySelector('[data-testid="receiving-account-card-rec-acc-1"]')!;
      const disableBtn = [...card1.querySelectorAll('button')].find((b) => b.textContent?.includes('Disable'))!;
      await click(disableBtn);

      expect(document.body.textContent).toContain('Disabling this account prevents it from appearing on future finalized weekly bills.');

      const reasonInput = document.querySelector('#receiving-account-status-reason') as HTMLInputElement;
      await input(reasonInput, 'Decommissioning old Meezan account');

      const confirmBtn = [...document.querySelectorAll('button')].find((b) => b.textContent === 'Disable Account') as HTMLButtonElement;
      expect(confirmBtn.disabled).toBe(false);
      await click(confirmBtn);

      expect(api.updateReceivingAccount).toHaveBeenCalledWith('rec-acc-1', {
        is_active: false,
        reason: 'Decommissioning old Meezan account',
      });
      expect(toast.success).toHaveBeenCalledWith('Receiving account disabled');
    });

    it('enables an inactive receiving account with reason', async () => {
      api.receivingAccounts.mockResolvedValue(mockReceivingAccounts);
      api.updateReceivingAccount.mockResolvedValue({
        ...mockReceivingAccounts[2],
        is_active: true,
      });

      await renderComponent(FUNDING);

      const card3 = document.querySelector('[data-testid="receiving-account-card-rec-acc-3"]')!;
      const enableBtn = [...card3.querySelectorAll('button')].find((b) => b.textContent?.includes('Enable'))!;
      await click(enableBtn);

      expect(document.body.textContent).toContain('Enabled accounts can appear on future finalized weekly bills.');

      const reasonInput = document.querySelector('#receiving-account-status-reason') as HTMLInputElement;
      await input(reasonInput, 'Re-enabling Easypaisa wallet');

      const confirmBtn = [...document.querySelectorAll('button')].find((b) => b.textContent === 'Enable Account') as HTMLButtonElement;
      expect(confirmBtn.disabled).toBe(false);
      await click(confirmBtn);

      expect(api.updateReceivingAccount).toHaveBeenCalledWith('rec-acc-3', {
        is_active: true,
        reason: 'Re-enabling Easypaisa wallet',
      });
      expect(toast.success).toHaveBeenCalledWith('Receiving account enabled');
    });

    it('preserves entered form state and displays error toast on failed mutation', async () => {
      api.receivingAccounts.mockResolvedValue([]);
      api.createReceivingAccount.mockRejectedValue(new Error('COMMERCIAL_RECEIVING_ACCOUNT_TITLE_REQUIRED: Invalid title'));

      await renderComponent(FUNDING);

      const addBtn = document.querySelector('[data-testid="add-receiving-account-btn"]')!;
      await click(addBtn);

      const labelInput = document.querySelector('#receiving-account-label') as HTMLInputElement;
      const titleInput = document.querySelector('#receiving-account-title') as HTMLInputElement;
      const providerInput = document.querySelector('#receiving-account-provider') as HTMLInputElement;
      const ibanInput = document.querySelector('#receiving-account-iban') as HTMLInputElement;
      const reasonInput = document.querySelector('#receiving-account-reason') as HTMLInputElement;

      await input(labelInput, 'Test Bank Account');
      await input(titleInput, 'Test Title');
      await input(providerInput, 'HBL');
      await input(ibanInput, 'PK36HABB0001234567890123');
      await input(reasonInput, 'Adding test account');

      const submitBtn = document.querySelector('[data-testid="receiving-account-submit-btn"]') as HTMLButtonElement;
      await click(submitBtn);

      expect(toast.error).toHaveBeenCalledWith('COMMERCIAL_RECEIVING_ACCOUNT_TITLE_REQUIRED: Invalid title');
      // Dialog remains open and values preserved
      expect(document.querySelector('#receiving-account-label')).toBeTruthy();
      expect((document.querySelector('#receiving-account-label') as HTMLInputElement).value).toBe('Test Bank Account');
    });

    it('adding a receiving account sends exactly one create request', async () => {
      api.receivingAccounts.mockResolvedValue(mockReceivingAccounts);
      api.createReceivingAccount.mockResolvedValue(mockReceivingAccounts[0]);

      await renderComponent(FUNDING);

      // 2. Perform a Receiving Account Add action
      const addBtn = document.querySelector('[data-testid="add-receiving-account-btn"]')!;
      await click(addBtn);

      const labelInput = document.querySelector('#receiving-account-label') as HTMLInputElement;
      const titleInput = document.querySelector('#receiving-account-title') as HTMLInputElement;
      const providerInput = document.querySelector('#receiving-account-provider') as HTMLInputElement;
      const ibanInput = document.querySelector('#receiving-account-iban') as HTMLInputElement;
      const receivingReasonInput = document.querySelector('#receiving-account-reason') as HTMLInputElement;

      await input(labelInput, 'Secondary Bank');
      await input(titleInput, 'OrderPilot Tech');
      await input(providerInput, 'Allied Bank');
      await input(ibanInput, 'PK64MEZN0001020304050607');
      await input(receivingReasonInput, 'Add secondary settlement destination');

      const submitBtn = document.querySelector('[data-testid="receiving-account-submit-btn"]') as HTMLButtonElement;
      await click(submitBtn);

      expect(api.createReceivingAccount).toHaveBeenCalledTimes(1);
    });
  });
});
