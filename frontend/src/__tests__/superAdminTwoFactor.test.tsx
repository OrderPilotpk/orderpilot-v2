// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { LoginPage } from '../features/auth/LoginPage';
import { TwoFactorSetupPage } from '../features/auth/TwoFactorSetupPage';
import { authApi } from '../api/auth.api';
import { useWorkspaceStore } from '../store/workspace.store';

vi.mock('qrcode', () => ({ default: { toDataURL: vi.fn().mockResolvedValue('data:image/png;base64,QR') } }));

const session = {
  twoFactorRequired: false as const,
  token: 't',
  user: { id: 'u1', name: 'Root', email: 'root@x.pk', phone: null, role: 'owner' as const, avatarUrl: '', is_superadmin: true },
  business: null,
};

beforeEach(() => {
  useWorkspaceStore.getState().clearAuth();
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

describe('sign in with an authenticator code', () => {
  it('asks for the code after the password and finishes the sign in with it', async () => {
    vi.spyOn(authApi, 'login').mockResolvedValue({ twoFactorRequired: true, challenge: 'ticket-1' });
    const verify = vi.spyOn(authApi, 'verifyTwoFactor').mockResolvedValue(session);
    render(<MemoryRouter><LoginPage /></MemoryRouter>);

    fireEvent.change(screen.getByPlaceholderText('you@business.pk'), { target: { value: 'root@x.pk' } });
    fireEvent.change(screen.getByPlaceholderText('••••••••••••'), { target: { value: 'Str0ng!Pass' } });
    fireEvent.click(screen.getByRole('button', { name: /log in to workspace/i }));

    const codeBox = await screen.findByLabelText('Authenticator code');
    fireEvent.change(codeBox, { target: { value: '123456' } });
    fireEvent.click(screen.getByRole('button', { name: 'Verify and sign in' }));

    await waitFor(() => expect(verify).toHaveBeenCalledWith('ticket-1', '123456'));
    await waitFor(() => expect(useWorkspaceStore.getState().currentUser?.id).toBe('u1'));
  });

  it('shows the error and clears the box when the code is wrong', async () => {
    vi.spyOn(authApi, 'login').mockResolvedValue({ twoFactorRequired: true, challenge: 'ticket-1' });
    vi.spyOn(authApi, 'verifyTwoFactor').mockRejectedValue(new Error('That code is not right'));
    render(<MemoryRouter><LoginPage /></MemoryRouter>);

    fireEvent.change(screen.getByPlaceholderText('you@business.pk'), { target: { value: 'root@x.pk' } });
    fireEvent.change(screen.getByPlaceholderText('••••••••••••'), { target: { value: 'Str0ng!Pass' } });
    fireEvent.click(screen.getByRole('button', { name: /log in to workspace/i }));
    const codeBox = (await screen.findByLabelText('Authenticator code')) as HTMLInputElement;
    fireEvent.change(codeBox, { target: { value: '000000' } });
    fireEvent.click(screen.getByRole('button', { name: 'Verify and sign in' }));

    expect(await screen.findByText('That code is not right')).toBeTruthy();
    expect(codeBox.value).toBe('');
  });
});

describe('the setup screen', () => {
  it('shows the key, then the recovery codes once the first code is accepted, then lets the superadmin in', async () => {
    vi.spyOn(authApi, 'twoFactorSetup').mockResolvedValue({ secret: 'ABCDEFGH', otpauth_uri: 'otpauth://totp/x' });
    const enable = vi.spyOn(authApi, 'twoFactorEnable').mockResolvedValue(['aaaaa-bbbbb', 'ccccc-ddddd']);
    useWorkspaceStore.getState().setUser({ id: 'u1', is_superadmin: true, two_factor_setup_required: true });
    render(<TwoFactorSetupPage />);

    expect(await screen.findByText('ABCDEFGH')).toBeTruthy();
    expect((await screen.findByAltText('Authenticator QR code')).getAttribute('src')).toContain('data:image');
    fireEvent.change(screen.getByLabelText('Authenticator code'), { target: { value: '654321' } });
    fireEvent.click(screen.getByRole('button', { name: 'Turn on two-factor sign-in' }));

    await waitFor(() => expect(enable).toHaveBeenCalledWith('654321'));
    expect(await screen.findByText('aaaaa-bbbbb')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'I saved them, continue' }));
    expect(useWorkspaceStore.getState().currentUser?.two_factor_setup_required).toBe(false);
  });
});
