// @vitest-environment happy-dom
import { describe, expect, it, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor, cleanup, act } from '@testing-library/react';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { StorefrontCustomDomainSection } from '../features/settings/StorefrontCustomDomainSection';
import { SettingsPage } from '../features/settings/SettingsPage';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter } from 'react-router-dom';
import { useWorkspaceStore } from '../store/workspace.store';
import { workspaceApi } from '../api/workspace.api';

vi.mock('../api/workspace.api', () => ({
  workspaceApi: {
    getWorkspace: vi.fn(),
    getTableOrderingSettings: vi.fn(),
    getStorefrontDomain: vi.fn(),
    updateStorefrontDomain: vi.fn(),
    verifyStorefrontDomain: vi.fn(),
    getWhatsAppConnection: vi.fn().mockResolvedValue({}),
  },
}));

vi.mock('../hooks/useWhatsAppConnection', () => ({
  useWhatsAppConnection: () => ({
    connection: { features: {} },
    connect: vi.fn(),
    reconnect: vi.fn(),
    disconnect: vi.fn(),
    isConnecting: false,
    isReconnecting: false,
    isDisconnecting: false,
    errorMessage: null,
  }),
}));

vi.mock('../hooks/useMetaEmbeddedSignup', () => ({
  useMetaEmbeddedSignup: () => ({
    isConnecting: false,
    error: null,
    launchSignup: vi.fn(),
    switchToBaileys: vi.fn(),
    revokeMetaSession: vi.fn(),
  }),
}));

const settingsSource = readFileSync(
  path.resolve(__dirname, '../features/settings/SettingsPage.tsx'),
  'utf8',
);

const sectionSource = readFileSync(
  path.resolve(__dirname, '../features/settings/StorefrontCustomDomainSection.tsx'),
  'utf8',
);

describe('Storefront Custom Domain UI Architecture & Static Contracts', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  afterEach(() => {
    cleanup();
  });

  it('contains no SaaS Manager terminology in user-facing UI or comments', () => {
    expect(settingsSource).not.toMatch(/saas manager/i);
    expect(settingsSource).not.toMatch(/distribution tenants/i);
    expect(settingsSource).not.toMatch(/connection group/i);
    expect(sectionSource).not.toMatch(/saas manager/i);
    expect(sectionSource).not.toMatch(/distribution tenants/i);
    expect(sectionSource).not.toMatch(/connection group/i);
  });

  it('SettingsPage delegates custom domain management to StorefrontCustomDomainSection when can_manage is true', () => {
    expect(settingsSource).toContain('<StorefrontCustomDomainSection');
    expect(settingsSource).toContain('storefrontDomainData?.can_manage');
  });

  it('renders Stage 1 Certificate DNS validation instructions and values in section', () => {
    expect(sectionSource).toContain('Stage 1: Verify Domain Ownership (SSL Certificate)');
    expect(sectionSource).toContain('certValidationRecord');
    expect(sectionSource).toContain('Keep this validation record in DNS. AWS uses it to renew the certificate automatically.');
    expect(sectionSource).toContain('certValidationRecord.name');
    expect(sectionSource).toContain('certValidationRecord.value');
    expect(sectionSource).toContain('certValidationRecord.type');
  });

  it('renders Stage 2 Traffic DNS routing instructions and values in section', () => {
    expect(sectionSource).toContain('Stage 2: Route Your Storefront (Traffic CNAME)');
    expect(sectionSource).toContain('storefrontDomainData?.dns_target');
    expect(sectionSource).toContain('Cloudflare note:');
    expect(sectionSource).toContain('Apex / Root Domain Notice:');
  });

  it('provides copy buttons that copy exact backend DNS names and values', () => {
    expect(sectionSource).toContain("handleCopyText(certValidationRecord.name, 'Validation Host')");
    expect(sectionSource).toContain("handleCopyText(certValidationRecord.value, 'Validation Target')");
    expect(sectionSource).toContain("handleCopyText(storefrontDomainData?.dns_target, 'DNS Target')");
  });

  it('renders distinct UI states for pending certificate, deployment, traffic DNS, and active', () => {
    expect(sectionSource).toContain("currentStatus === 'pending_certificate'");
    expect(sectionSource).toContain('Validating SSL Certificate');
    expect(sectionSource).toContain('SSL Certificate Pending for');

    expect(sectionSource).toContain("currentStatus === 'pending_deployment'");
    expect(sectionSource).toContain('Deploying Edge Distribution');
    expect(sectionSource).toContain('Edge Distribution Deploying for');

    expect(sectionSource).toContain("currentStatus === 'pending_dns'");
    expect(sectionSource).toContain('DNS Setup Required');
  });
});

describe('Storefront Custom Domain Real Component Interaction Integration Tests', () => {
  const activeDomainFixture = {
    hostname: 'menu.uqaabguide.com',
    status: 'active',
    is_active: true,
    is_verified: true,
    can_manage: true,
    dns_target: 'd111111abcdef8.cloudfront.net',
    default_url: 'https://testing-webui-qqwig.staging.orderpilot.pk',
  };

  beforeEach(() => {
    vi.clearAllMocks();
  });

  afterEach(() => {
    cleanup();
  });

  it('A. renders actual "Disconnect Domain" button when hostname exists and can_manage=true', () => {
    render(
      <StorefrontCustomDomainSection
        storefrontDomainData={activeDomainFixture}
      />
    );

    const disconnectBtn = screen.getByRole('button', { name: /disconnect domain/i }) as HTMLButtonElement;
    expect(disconnectBtn).toBeTruthy();
    expect(disconnectBtn.disabled).toBe(false);
  });

  it('B. ensures actual destructive button is absent when can_manage=false', () => {
    render(
      <StorefrontCustomDomainSection
        storefrontDomainData={{
          ...activeDomainFixture,
          can_manage: false,
        }}
      />
    );

    expect(screen.queryByRole('button', { name: /disconnect domain/i })).toBeNull();
  });

  it('C. clicking Disconnect Domain opens actual confirmation modal and mentions exact hostname', () => {
    render(
      <StorefrontCustomDomainSection
        storefrontDomainData={activeDomainFixture}
      />
    );

    const disconnectBtn = screen.getByRole('button', { name: /disconnect domain/i });
    fireEvent.click(disconnectBtn);

    // Modal title
    expect(screen.getByText('Disconnect custom domain?')).toBeTruthy();

    // Body mentioning exact hostname and asynchronous background cleanup
    expect(
      screen.getByText(/This will stop using menu\.uqaabguide\.com as the restaurant storefront domain\./)
    ).toBeTruthy();
    expect(
      screen.getByText(/OrderPilot will safely remove the associated custom-domain infrastructure in the background\./)
    ).toBeTruthy();
  });

  it('D. clicking Cancel closes modal and does NOT call workspaceApi.updateStorefrontDomain', () => {
    render(
      <StorefrontCustomDomainSection
        storefrontDomainData={activeDomainFixture}
      />
    );

    // Open modal
    fireEvent.click(screen.getByRole('button', { name: /disconnect domain/i }));
    expect(screen.getByText('Disconnect custom domain?')).toBeTruthy();

    // Click Cancel
    const cancelBtn = screen.getByRole('button', { name: /cancel/i });
    fireEvent.click(cancelBtn);

    // Modal is dismissed
    expect(screen.queryByText('Disconnect custom domain?')).toBeNull();
    expect(workspaceApi.updateStorefrontDomain).not.toHaveBeenCalled();
  });

  it('E. clicking Confirm sends exactly PUT updateStorefrontDomain with empty string', async () => {
    vi.mocked(workspaceApi.updateStorefrontDomain).mockResolvedValueOnce({
      success: true,
      data: { hostname: null, status: 'not_configured' },
    } as any);

    const refetchDomainMock = vi.fn().mockResolvedValue({});
    const refetchTableMock = vi.fn().mockResolvedValue({});

    render(
      <StorefrontCustomDomainSection
        storefrontDomainData={activeDomainFixture}
        refetchStorefrontDomain={refetchDomainMock}
        refetchTableSettings={refetchTableMock}
      />
    );

    // Open modal
    fireEvent.click(screen.getByRole('button', { name: /disconnect domain/i }));

    // Confirm button inside modal
    const confirmButtons = screen.getAllByRole('button', { name: /disconnect domain/i });
    const confirmBtn = confirmButtons[confirmButtons.length - 1]; // inside modal
    fireEvent.click(confirmBtn);

    await waitFor(() => {
      expect(workspaceApi.updateStorefrontDomain).toHaveBeenCalledTimes(1);
      expect(workspaceApi.updateStorefrontDomain).toHaveBeenCalledWith('');
    });
  });

  it('F. while disconnect is pending: controls are disabled, "Disconnecting..." is visible, and double-submit is blocked', async () => {
    let resolveMutation: (val?: any) => void = () => {};
    const pendingMutation = new Promise((resolve) => {
      resolveMutation = resolve;
    });

    vi.mocked(workspaceApi.updateStorefrontDomain).mockImplementation(() => pendingMutation as any);

    render(
      <StorefrontCustomDomainSection
        storefrontDomainData={activeDomainFixture}
      />
    );

    // Open modal
    fireEvent.click(screen.getByRole('button', { name: /disconnect domain/i }));

    const confirmButtons = screen.getAllByRole('button', { name: /disconnect domain/i });
    const modalConfirmBtn = confirmButtons[confirmButtons.length - 1] as HTMLButtonElement;

    // Trigger disconnect
    fireEvent.click(modalConfirmBtn);

    // While unresolved:
    expect(screen.getAllByText('Disconnecting...').length).toBeGreaterThanOrEqual(1);
    expect(modalConfirmBtn.disabled).toBe(true);

    // Attempt second rapid click on confirm button
    fireEvent.click(modalConfirmBtn);
    expect(workspaceApi.updateStorefrontDomain).toHaveBeenCalledTimes(1);

    // Resolve mutation
    await act(async () => {
      resolveMutation({ success: true });
    });
  });

  it('G. successful disconnect: domain state is re-fetched, success notification appears, and old domain is cleared', async () => {
    vi.mocked(workspaceApi.updateStorefrontDomain).mockResolvedValueOnce({
      success: true,
      data: { hostname: null, status: 'not_configured' },
    } as any);

    const refetchDomainMock = vi.fn().mockResolvedValue({});
    const refetchTableMock = vi.fn().mockResolvedValue({});

    render(
      <StorefrontCustomDomainSection
        storefrontDomainData={activeDomainFixture}
        refetchStorefrontDomain={refetchDomainMock}
        refetchTableSettings={refetchTableMock}
      />
    );

    // Click Disconnect -> Confirm
    fireEvent.click(screen.getByRole('button', { name: /disconnect domain/i }));
    const confirmButtons = screen.getAllByRole('button', { name: /disconnect domain/i });
    fireEvent.click(confirmButtons[confirmButtons.length - 1]);

    await waitFor(() => {
      expect(refetchDomainMock).toHaveBeenCalledTimes(1);
      expect(refetchTableMock).toHaveBeenCalledTimes(1);
    });

    // Success notification with background cleanup and DNS advice
    const successMsg = screen.getByTestId('domain-success-message');
    expect(successMsg).toBeTruthy();
    expect(successMsg.textContent).toContain('Custom domain disconnected.');
    expect(successMsg.textContent).toContain('safely cleaning up its dedicated infrastructure in the background');
    expect(successMsg.textContent).toContain('remove the old custom-domain CNAME records from your DNS provider');

    // Input field cleared
    const domainInput = screen.getByLabelText('Custom Domain Hostname') as HTMLInputElement;
    expect(domainInput.value).toBe('');
  });

  it('H. failed disconnect mutation: preserves existing hostname, displays error, and recovers controls', async () => {
    vi.mocked(workspaceApi.updateStorefrontDomain).mockRejectedValueOnce(
      new Error('Failed to deactivate distribution. 409 Conflict.')
    );

    render(
      <StorefrontCustomDomainSection
        storefrontDomainData={activeDomainFixture}
      />
    );

    // Click Disconnect -> Confirm
    fireEvent.click(screen.getByRole('button', { name: /disconnect domain/i }));
    const confirmButtons = screen.getAllByRole('button', { name: /disconnect domain/i });
    fireEvent.click(confirmButtons[confirmButtons.length - 1]);

    await waitFor(() => {
      const errorMsg = screen.getByTestId('domain-error-message');
      expect(errorMsg).toBeTruthy();
      expect(errorMsg.textContent).toContain('Failed to deactivate distribution. 409 Conflict.');
    });

    // Input preserved
    const domainInput = screen.getByLabelText('Custom Domain Hostname') as HTMLInputElement;
    expect(domainInput.value).toBe('menu.uqaabguide.com');

    // Disconnect button recovered and re-enabled
    const disconnectBtn = screen.getByRole('button', { name: /disconnect domain/i }) as HTMLButtonElement;
    expect(disconnectBtn.disabled).toBe(false);
    expect(disconnectBtn.textContent).toContain('Disconnect Domain');
  });

  it('handles post-mutation refresh failure with soft warning without claiming disconnect failed', async () => {
    vi.mocked(workspaceApi.updateStorefrontDomain).mockResolvedValueOnce({
      success: true,
      data: { hostname: null, status: 'not_configured' },
    } as any);

    const refetchDomainFails = vi.fn().mockRejectedValueOnce(new Error('Network error on refetch'));

    render(
      <StorefrontCustomDomainSection
        storefrontDomainData={activeDomainFixture}
        refetchStorefrontDomain={refetchDomainFails}
      />
    );

    // Click Disconnect -> Confirm
    fireEvent.click(screen.getByRole('button', { name: /disconnect domain/i }));
    const confirmButtons = screen.getAllByRole('button', { name: /disconnect domain/i });
    fireEvent.click(confirmButtons[confirmButtons.length - 1]);

    await waitFor(() => {
      // Success message MUST still be shown because mutation succeeded
      const successMsg = screen.getByTestId('domain-success-message');
      expect(successMsg).toBeTruthy();
      expect(successMsg.textContent).toContain('Custom domain disconnected.');

      // Softer refresh warning shown in error banner
      const errorMsg = screen.getByTestId('domain-error-message');
      expect(errorMsg).toBeTruthy();
      expect(errorMsg.textContent).toContain('Domain disconnect was accepted, but the latest status could not be refreshed.');
    });
  });

  it('renders non-actionable cleanup badge during pending_deactivation or pending_deletion', () => {
    render(
      <StorefrontCustomDomainSection
        storefrontDomainData={{
          ...activeDomainFixture,
          status: 'pending_deactivation',
          is_active: false,
        }}
      />
    );

    const badge = screen.getByTestId('domain-status-badge');
    expect(badge.textContent).toContain('Disconnecting / Cleanup in progress');

    // Verify DNS button is disabled
    const verifyBtn = screen.getByRole('button', { name: /verify dns/i }) as HTMLButtonElement;
    expect(verifyBtn.disabled).toBe(true);

    // Disconnect button is disabled
    const disconnectBtn = screen.getByRole('button', { name: /disconnect domain/i }) as HTMLButtonElement;
    expect(disconnectBtn.disabled).toBe(true);
  });
});

describe('SettingsPage End-to-End Component Integration Tests', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    useWorkspaceStore.setState({
      currentWorkspace: { id: 'biz_test', slug: 'test-biz', features: {} } as any,
      currentUser: { id: 'user_1', role: 'owner' } as any,
    });
  });

  afterEach(() => {
    cleanup();
  });

  it('renders SettingsPage on Table Ordering tab and executes Disconnect Domain flow through real page component', async () => {
    vi.mocked(workspaceApi.getWorkspace).mockResolvedValue({ id: 'biz_test', features: {} } as any);
    vi.mocked(workspaceApi.getTableOrderingSettings).mockResolvedValue({
      table_ordering_enabled: true,
      table_ordering_mode: 'view_menu_and_order',
      auto_confirm_orders: false,
      require_customer_name: true,
      require_customer_phone: true,
      tables: ['1'],
    });
    vi.mocked(workspaceApi.getStorefrontDomain).mockResolvedValue({
      hostname: 'menu.uqaabguide.com',
      status: 'active',
      is_active: true,
      is_verified: true,
      can_manage: true,
      dns_target: 'd111111abcdef8.cloudfront.net',
      default_url: 'https://test-biz.staging.orderpilot.pk',
    });
    vi.mocked(workspaceApi.updateStorefrontDomain).mockResolvedValue({
      success: true,
      data: { hostname: null, status: 'not_configured' },
    });

    const queryClient = new QueryClient({
      defaultOptions: { queries: { retry: false } },
    });

    render(
      <QueryClientProvider client={queryClient}>
        <MemoryRouter initialEntries={['/settings?tab=table_ordering']}>
          <SettingsPage />
        </MemoryRouter>
      </QueryClientProvider>
    );

    // Wait for storefront domain query to load and render the disconnect button in SettingsPage
    await waitFor(() => {
      const disconnectBtn = screen.getByRole('button', { name: /disconnect domain/i });
      expect(disconnectBtn).toBeTruthy();
    });

    // 1. Click disconnect button in SettingsPage
    const disconnectBtn = screen.getByRole('button', { name: /disconnect domain/i });
    fireEvent.click(disconnectBtn);

    // 2. Confirmation modal opens
    expect(screen.getByText('Disconnect custom domain?')).toBeTruthy();
    expect(screen.getByText(/menu\.uqaabguide\.com/)).toBeTruthy();

    // 3. Confirm disconnect
    const confirmButtons = screen.getAllByRole('button', { name: /disconnect domain/i });
    fireEvent.click(confirmButtons[confirmButtons.length - 1]);

    // 4. Assert updateStorefrontDomain is called with empty string
    await waitFor(() => {
      expect(workspaceApi.updateStorefrontDomain).toHaveBeenCalledWith('');
    });
  });
});
