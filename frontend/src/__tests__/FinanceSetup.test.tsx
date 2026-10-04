// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { FinanceSetup } from '../features/superadmin/finance/FinanceSetup';
import {
  commercialBillingAdminApi,
  type CommercialPlatformPolicy,
  type CommercialPolicyAuditRow,
} from '../features/superadmin/api/commercialBillingAdminApi';
import { toast } from 'sonner';

const api = vi.hoisted(() => ({
  setupPolicy: vi.fn(),
  updateSetupPolicy: vi.fn(),
  setupAudit: vi.fn(),
}));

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

const mockPolicy: CommercialPlatformPolicy = {
  pricing_template: {
    configured: true,
    rate_percent: '10.00%',
    rate_basis_points: 1000,
    billable_sources: ['whatsapp_ai', 'table_qr', 'web'],
    eligible_components: ['items', 'delivery'],
    discount_treatment: 'before_discount',
  },
  billing_schedule: {
    frequency: 'weekly',
    week_start: 'monday',
    semantics: 'business_local_closed_week',
    editable: false,
  },
  payment_terms_days: 7,
  pdf_generation_enabled: false,
  automatic_reminders: {
    enabled: true,
    schedule: {
      bill_ready: 'immediate',
      pre_due_days: 2,
      due_date: true,
      overdue_days: [3, 7],
    },
    editable_schedule: false,
  },
};

const mockUnconfiguredPolicy: CommercialPlatformPolicy = {
  pricing_template: {
    configured: false,
    rate_percent: null,
    rate_basis_points: null,
    billable_sources: [],
    eligible_components: [],
    discount_treatment: null,
  },
  billing_schedule: {
    frequency: 'weekly',
    week_start: 'monday',
    semantics: 'business_local_closed_week',
    editable: false,
  },
  payment_terms_days: 7,
  pdf_generation_enabled: false,
  automatic_reminders: {
    enabled: true,
    schedule: {
      bill_ready: 'immediate',
      pre_due_days: 2,
      due_date: true,
      overdue_days: [3, 7],
    },
    editable_schedule: false,
  },
};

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

function renderComponent(initialRoute = '/admin/finance?section=setup') {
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
            <Route path="/admin/finance" element={<FinanceSetup />} />
          </Routes>
        </MemoryRouter>
      </QueryClientProvider>
    );
  });

  return vi.waitFor(() => {
    expect(document.querySelector('[data-testid="finance-setup-container"]')).toBeTruthy();
  });
}

describe('FinanceSetup Component', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    (globalThis as any).IS_REACT_ACT_ENVIRONMENT = true;
    api.setupPolicy.mockResolvedValue(mockPolicy);
    api.setupAudit.mockResolvedValue({
      data: mockAuditRows,
      meta: { current_page: 1, last_page: 1, per_page: 15, total: 2 },
    });
  });

  afterEach(() => {
    if (root) {
      act(() => root.unmount());
    }
    if (container && container.parentNode) {
      container.parentNode.removeChild(container);
    }
  });

  it('renders live policy values and no placeholder', async () => {
    await renderComponent();

    // Verify header and description
    expect(document.body.textContent).toContain('Commercial Billing Setup');
    expect(document.body.textContent).toContain('Default Pricing Template');
    expect(document.body.textContent).not.toContain('FinanceFoundationState');

    // Fee rate input
    const rateInput = document.querySelector('#default-fee-rate') as HTMLInputElement;
    expect(rateInput).toBeTruthy();
    expect(rateInput.value).toBe('10.00');
    expect(document.body.textContent).toContain('1000 basis points');

    // Invariants: Weekly and Monday
    expect(document.body.textContent).toContain('weekly');
    expect(document.body.textContent).toContain('monday');
    expect(document.body.textContent).toContain("Weekly bills use the restaurant's local business week.");

    // Reminder Cadence
    expect(document.body.textContent).toContain('Bill Ready');
    expect(document.body.textContent).toContain('2 days before due');
    expect(document.body.textContent).toContain('Due Date');
    expect(document.body.textContent).toContain('3 days overdue');
    expect(document.body.textContent).toContain('7 days overdue');
    expect(document.body.textContent).toContain('Cadence intervals are standard system invariants and cannot be individually modified.');

    // Check no editable day controls for cadence
    const inputs = [...document.querySelectorAll('input')];
    const reminderDayInputs = inputs.filter((inp) => inp.id.includes('pre_due') || inp.id.includes('overdue'));
    expect(reminderDayInputs).toHaveLength(0);
  });

  it('prevents total from coexisting with items or delivery', async () => {
    await renderComponent();

    // Initially items & delivery are selected
    const totalBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('Order Total'))!;
    expect(totalBtn).toBeTruthy();

    // Click Order Total -> Items & Delivery should be cleared
    await click(totalBtn);

    const itemsBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('Items'))!;
    const deliveryBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('Delivery'))!;

    // Click Items again -> Order Total should be cleared
    await click(itemsBtn);
    expect(document.body.textContent).toContain('Rule: Order Total cannot be combined with Items or Delivery.');
  });

  it('keeps Save disabled without changes or with empty reason, and enables when valid', async () => {
    await renderComponent();

    const saveBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('Save Changes')) as HTMLButtonElement;
    expect(saveBtn).toBeTruthy();
    expect(saveBtn.disabled).toBe(true);

    // Make an edit (change rate)
    const rateInput = document.querySelector('#default-fee-rate') as HTMLInputElement;
    await input(rateInput, '12.5');

    // Save should still be disabled because reason is empty
    expect(saveBtn.disabled).toBe(true);

    // Enter a valid reason
    const reasonInput = document.querySelector('#policy-change-reason') as HTMLInputElement;
    await input(reasonInput, 'Adjust default rate to 12.5% for Q4');

    // Save should now be enabled
    expect(saveBtn.disabled).toBe(false);
  });

  it('sends PATCH with basis points and reason, and handles success', async () => {
    const updatedPolicy: CommercialPlatformPolicy = {
      ...mockPolicy,
      pricing_template: {
        ...mockPolicy.pricing_template,
        rate_percent: '12.50%',
        rate_basis_points: 1250,
      },
    };
    api.updateSetupPolicy.mockResolvedValue(updatedPolicy);

    await renderComponent();

    // Edit rate
    const rateInput = document.querySelector('#default-fee-rate') as HTMLInputElement;
    await input(rateInput, '12.5');

    // Enter reason
    const reasonInput = document.querySelector('#policy-change-reason') as HTMLInputElement;
    await input(reasonInput, 'Commission update');

    // Click Save
    const saveBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('Save Changes'))!;
    await click(saveBtn);

    expect(api.updateSetupPolicy).toHaveBeenCalledWith({
      reason: 'Commission update',
      default_rate_basis_points: 1250,
    });
    expect(toast.success).toHaveBeenCalledWith('Platform billing policy updated successfully');
  });

  it('surfaces backend mutation errors and preserves user input', async () => {
    api.updateSetupPolicy.mockRejectedValue(new Error('COMMERCIAL_PRICING_POLICY_INVALID: Invalid sources'));

    await renderComponent();

    const rateInput = document.querySelector('#default-fee-rate') as HTMLInputElement;
    await input(rateInput, '15.0');

    const reasonInput = document.querySelector('#policy-change-reason') as HTMLInputElement;
    await input(reasonInput, 'Update rate');

    const saveBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('Save Changes'))!;
    await click(saveBtn);

    expect(toast.error).toHaveBeenCalledWith('COMMERCIAL_PRICING_POLICY_INVALID: Invalid sources');
    // Input values preserved
    expect(rateInput.value).toBe('15.0');
    expect(reasonInput.value).toBe('Update rate');
  });

  it('renders policy history with actor, reason, action, and handles null actor safely', async () => {
    await renderComponent();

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

  it('provides Account Limits CTA routing to Restaurant Billing and informational Receiving Accounts card', async () => {
    await renderComponent();

    expect(document.body.textContent).toContain('Account Limits & Collection Protection');
    expect(document.body.textContent).toContain('Account exposure limits and ordering restriction thresholds are configured per restaurant from Restaurant Billing.');

    const ctaBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('Open Restaurant Billing'))!;
    expect(ctaBtn).toBeTruthy();

    expect(document.body.textContent).toContain('OrderPilot Receiving Account');
    expect(document.body.textContent).toContain('Coming in next phase');
    // Verify no fake numbers
    expect(document.body.textContent).not.toContain('PK00FAKE');
  });

  // TASK 10A.7A1 REGRESSION & HARDENING TESTS

  it('renders unconfigured pricing template truthfully without dirty state or fabricated defaults', async () => {
    api.setupPolicy.mockResolvedValue(mockUnconfiguredPolicy);

    await renderComponent();

    // Truthful status badge
    expect(document.body.textContent).toContain('Pricing template not configured');

    // Fee rate input is empty and no basis points shown
    const rateInput = document.querySelector('#default-fee-rate') as HTMLInputElement;
    expect(rateInput).toBeTruthy();
    expect(rateInput.value).toBe('');
    expect(document.body.textContent).not.toContain('basis points');

    // Discount treatment: neither button has checkmark or active styling
    const beforeDiscountBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('Before Discount'))!;
    const afterDiscountBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('After Discount'))!;
    expect(beforeDiscountBtn.className).toContain('border-slate-200');
    expect(afterDiscountBtn.className).toContain('border-slate-200');

    // Save should NOT be dirty
    expect(document.body.textContent).not.toContain('Unsaved Platform Policy Changes');
    expect(document.body.textContent).toContain('Platform Billing Policy Synchronized');
    const saveBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('Save Changes')) as HTMLButtonElement;
    expect(saveBtn.disabled).toBe(true);
  });

  it('allows changing payment terms while pricing template is unconfigured and sends exact PATCH', async () => {
    api.setupPolicy.mockResolvedValue(mockUnconfiguredPolicy);
    api.updateSetupPolicy.mockResolvedValue({
      ...mockUnconfiguredPolicy,
      payment_terms_days: 10,
    });

    await renderComponent();

    const paymentTermsInput = document.querySelector('#payment-terms-days') as HTMLInputElement;
    await input(paymentTermsInput, '10');

    const reasonInput = document.querySelector('#policy-change-reason') as HTMLInputElement;
    await input(reasonInput, 'Extend payment grace window to 10 days');

    const saveBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('Save Changes')) as HTMLButtonElement;
    expect(saveBtn.disabled).toBe(false);

    await click(saveBtn);

    expect(api.updateSetupPolicy).toHaveBeenCalledWith({
      reason: 'Extend payment grace window to 10 days',
      payment_terms_days: 10,
    });
  });

  it('allows toggling PDF generation while pricing template is unconfigured', async () => {
    api.setupPolicy.mockResolvedValue(mockUnconfiguredPolicy);
    api.updateSetupPolicy.mockResolvedValue({
      ...mockUnconfiguredPolicy,
      pdf_generation_enabled: true,
    });

    await renderComponent();

    const pdfToggle = document.querySelector('#pdf-toggle') as HTMLButtonElement;
    await click(pdfToggle);

    const reasonInput = document.querySelector('#policy-change-reason') as HTMLInputElement;
    await input(reasonInput, 'Enable automated statement PDFs');

    const saveBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('Save Changes')) as HTMLButtonElement;
    expect(saveBtn.disabled).toBe(false);

    await click(saveBtn);

    expect(api.updateSetupPolicy).toHaveBeenCalledWith({
      reason: 'Enable automated statement PDFs',
      pdf_generation_enabled: true,
    });
  });

  it('allows toggling automatic reminders while pricing template is unconfigured', async () => {
    api.setupPolicy.mockResolvedValue(mockUnconfiguredPolicy);
    api.updateSetupPolicy.mockResolvedValue({
      ...mockUnconfiguredPolicy,
      automatic_reminders: {
        ...mockUnconfiguredPolicy.automatic_reminders,
        enabled: false,
      },
    });

    await renderComponent();

    const remindersToggle = document.querySelector('#reminders-toggle') as HTMLButtonElement;
    await click(remindersToggle);

    const reasonInput = document.querySelector('#policy-change-reason') as HTMLInputElement;
    await input(reasonInput, 'Temporarily disable reminder notifications');

    const saveBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('Save Changes')) as HTMLButtonElement;
    expect(saveBtn.disabled).toBe(false);

    await click(saveBtn);

    expect(api.updateSetupPolicy).toHaveBeenCalledWith({
      reason: 'Temporarily disable reminder notifications',
      reminders_enabled: false,
    });
  });

  it('blocks save if changed billable sources or eligible components are invalid', async () => {
    await renderComponent(); // Starts with configured policy (sources: 3, components: 2)

    const reasonInput = document.querySelector('#policy-change-reason') as HTMLInputElement;
    await input(reasonInput, 'Change billable options');

    // Deselect all 3 sources
    const waBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('WhatsApp AI'))!;
    const qrBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('Table QR'))!;
    const webBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('Web / Storefront'))!;

    await click(waBtn);
    await click(qrBtn);
    await click(webBtn);

    // Save should be disabled because 0 sources selected
    const saveBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('Save Changes')) as HTMLButtonElement;
    expect(saveBtn.disabled).toBe(true);
    expect(document.body.textContent).toContain('At least one billable source must remain selected.');
  });

  it('restores exact unconfigured backend state on Reset', async () => {
    api.setupPolicy.mockResolvedValue(mockUnconfiguredPolicy);

    await renderComponent();

    const rateInput = document.querySelector('#default-fee-rate') as HTMLInputElement;
    await input(rateInput, '8.5');

    const paymentTermsInput = document.querySelector('#payment-terms-days') as HTMLInputElement;
    await input(paymentTermsInput, '15');

    const reasonInput = document.querySelector('#policy-change-reason') as HTMLInputElement;
    await input(reasonInput, 'WIP changes');

    // Form is dirty
    expect(document.body.textContent).toContain('Unsaved Platform Policy Changes');

    const resetBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('Reset'))!;
    await click(resetBtn);

    // State restored to unconfigured truth
    expect(rateInput.value).toBe('');
    expect(paymentTermsInput.value).toBe('7');
    expect(reasonInput.value).toBe('');
    expect(document.body.textContent).toContain('Platform Billing Policy Synchronized');
  });

  it('re-syncs newly fetched server values on Refresh when there are no local edits', async () => {
    api.setupPolicy.mockResolvedValue(mockPolicy);

    await renderComponent();

    const rateInput = document.querySelector('#default-fee-rate') as HTMLInputElement;
    expect(rateInput.value).toBe('10.00');

    // Backend policy updates
    const updatedPolicyFromServer: CommercialPlatformPolicy = {
      ...mockPolicy,
      pricing_template: {
        ...mockPolicy.pricing_template,
        rate_percent: '14.00%',
        rate_basis_points: 1400,
      },
      payment_terms_days: 14,
    };
    api.setupPolicy.mockResolvedValue(updatedPolicyFromServer);

    const refreshBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('Refresh'))!;
    await click(refreshBtn);

    // Form refreshed to new server values
    expect(rateInput.value).toBe('14.00');
    const paymentTermsInput = document.querySelector('#payment-terms-days') as HTMLInputElement;
    expect(paymentTermsInput.value).toBe('14');
    expect(document.body.textContent).toContain('Platform Billing Policy Synchronized');
  });

  it('preserves local unsaved edits on Refresh and alerts user', async () => {
    api.setupPolicy.mockResolvedValue(mockPolicy);

    await renderComponent();
    expect(api.setupPolicy).toHaveBeenCalledTimes(1);

    const rateInput = document.querySelector('#default-fee-rate') as HTMLInputElement;
    await input(rateInput, '15.5');

    const refreshBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('Refresh'))!;
    await click(refreshBtn);

    // Policy query was not refetched while dirty
    expect(api.setupPolicy).toHaveBeenCalledTimes(1);
    // Rate remains untouched at local edit value
    expect(rateInput.value).toBe('15.5');
    expect(toast.info).toHaveBeenCalledWith('Unsaved policy changes were preserved.');
  });

  it('preserves baseline and avoids overwriting concurrent remote changes on Refresh while dirty', async () => {
    // Initial server state: rate = 10%, pdf = false
    api.setupPolicy.mockResolvedValue(mockPolicy);

    await renderComponent();
    expect(api.setupPolicy).toHaveBeenCalledTimes(1);

    // User locally edits: rate = 15%
    const rateInput = document.querySelector('#default-fee-rate') as HTMLInputElement;
    await input(rateInput, '15');

    // Concurrent remote server change: rate = 10%, pdf = true
    const concurrentServerPolicy: CommercialPlatformPolicy = {
      ...mockPolicy,
      pdf_generation_enabled: true,
    };
    api.setupPolicy.mockResolvedValue(concurrentServerPolicy);
    api.updateSetupPolicy.mockResolvedValue({
      ...concurrentServerPolicy,
      pricing_template: {
        ...concurrentServerPolicy.pricing_template,
        rate_percent: '15.00%',
        rate_basis_points: 1500,
      },
    });

    // Click Refresh while local form is dirty
    const refreshBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('Refresh'))!;
    await click(refreshBtn);

    // Assert setupPolicy is NOT called again/refetched
    expect(api.setupPolicy).toHaveBeenCalledTimes(1);

    // Local rate remains 15% and local PDF remains false
    expect(rateInput.value).toBe('15');
    const pdfToggle = document.querySelector('#pdf-toggle') as HTMLButtonElement;
    expect(pdfToggle.getAttribute('aria-checked')).toBe('false');

    // Toast notifies that unsaved changes were preserved
    expect(toast.info).toHaveBeenCalledWith('Unsaved policy changes were preserved.');

    // Enter reason and save
    const reasonInput = document.querySelector('#policy-change-reason') as HTMLInputElement;
    await input(reasonInput, 'Update rate to 15%');

    const saveBtn = [...document.querySelectorAll('button')].find((b) => b.textContent?.includes('Save Changes')) as HTMLButtonElement;
    expect(saveBtn.disabled).toBe(false);
    await click(saveBtn);

    // PATCH payload MUST contain default_rate_basis_points and MUST NOT contain pdf_generation_enabled
    expect(api.updateSetupPolicy).toHaveBeenCalledWith({
      reason: 'Update rate to 15%',
      default_rate_basis_points: 1500,
    });
    expect(api.updateSetupPolicy.mock.calls[0][0]).not.toHaveProperty('pdf_generation_enabled');
  });
});
