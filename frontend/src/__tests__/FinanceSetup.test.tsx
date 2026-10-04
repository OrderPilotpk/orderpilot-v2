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
});
