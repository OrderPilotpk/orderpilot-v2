// @vitest-environment jsdom
import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, renderHook } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

import { whatsappApi } from '../api/whatsapp.api';
import { ApiError } from '../api/http';
import { useMetaEmbeddedSignup } from '../hooks/useMetaEmbeddedSignup';

vi.mock('../api/whatsapp.api', () => ({
  whatsappApi: {
    metaConnect: vi.fn(),
    switchToBaileys: vi.fn(),
    getMetaConfig: vi.fn(),
  },
}));

const connected = { status: 'connected', transport: 'meta_cloud', phone: '+92300', metaWabaId: 'WABA_1', metaPhoneNumberId: 'PHONE_1' };
const alreadyLinked = (canTransfer: boolean) =>
  new ApiError('This Meta WABA ID is already connected to another business workspace.', 422, 'META_ASSET_ALREADY_LINKED', { can_transfer: canTransfer });

let loginCallback: ((response: any) => void) | null = null;
let loginCalls = 0;

const finishMessage = () =>
  window.dispatchEvent(new MessageEvent('message', {
    origin: 'https://www.facebook.com',
    data: JSON.stringify({ type: 'WA_EMBEDDED_SIGNUP', event: 'FINISH', data: { waba_id: 'WABA_1', phone_number_id: 'PHONE_1' } }),
  }));

async function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  const wrapper = ({ children }: { children: React.ReactNode }) => <QueryClientProvider client={client}>{children}</QueryClientProvider>;
  const hook = renderHook(() => useMetaEmbeddedSignup(), { wrapper });
  await act(async () => { await Promise.resolve(); await Promise.resolve(); });
  return hook;
}

async function finishSignInWith(code: string) {
  await act(async () => { finishMessage(); });
  await act(async () => { loginCallback!({ authResponse: { code } }); await Promise.resolve(); });
}

beforeEach(() => {
  loginCallback = null;
  loginCalls = 0;
  (window as any).FB = {
    init: vi.fn(),
    login: vi.fn((cb: (response: any) => void) => { loginCalls += 1; loginCallback = cb; }),
  };
  (whatsappApi.getMetaConfig as any).mockReset();
  (whatsappApi.getMetaConfig as any).mockResolvedValue({ appId: 'APP', configId: 'CONFIG' });
  (whatsappApi.metaConnect as any).mockReset();
});

afterEach(() => {
  cleanup();
  delete (window as any).FB;
});

describe('moving a WhatsApp number that is connected to another OrderPilot workspace', () => {
  it('offers the move when the server says it may be moved, and does nothing until the owner agrees', async () => {
    (whatsappApi.metaConnect as any).mockRejectedValueOnce(alreadyLinked(true));
    const { result } = await setup();
    await act(async () => { await result.current.launchSignup(); });
    await finishSignInWith('CODE_1');

    expect(result.current.transferOffer).toBe(true);
    expect(result.current.error).toMatch(/already connected to another business workspace/);
    expect(whatsappApi.metaConnect).toHaveBeenCalledTimes(1);
    expect((whatsappApi.metaConnect as any).mock.calls[0][0].confirm_transfer).toBeUndefined();
    expect(loginCalls).toBe(1); // Meta's window is NOT reopened by itself
  });

  it('after the owner agrees, opens Meta again and sends a fresh code with confirm_transfer', async () => {
    (whatsappApi.metaConnect as any).mockRejectedValueOnce(alreadyLinked(true)).mockResolvedValueOnce(connected);
    const { result } = await setup();
    await act(async () => { await result.current.launchSignup(); });
    await finishSignInWith('CODE_1');
    expect(result.current.transferOffer).toBe(true);

    await act(async () => { result.current.confirmTransfer(); await Promise.resolve(); });
    expect(result.current.transferOffer).toBe(false);
    expect(loginCalls).toBe(2);

    await finishSignInWith('CODE_2');
    expect(whatsappApi.metaConnect).toHaveBeenCalledTimes(2);
    expect(whatsappApi.metaConnect).toHaveBeenLastCalledWith(expect.objectContaining({ code: 'CODE_2', confirm_transfer: true }));
    expect(result.current.error).toBeNull();
    expect(result.current.isConnecting).toBe(false);
  });

  it('does not offer a move when the server says it cannot be moved, nor loops after a refused move', async () => {
    (whatsappApi.metaConnect as any).mockRejectedValueOnce(alreadyLinked(false));
    const { result } = await setup();
    await act(async () => { await result.current.launchSignup(); });
    await finishSignInWith('CODE_1');
    expect(result.current.transferOffer).toBe(false);

    // A move the server still refuses (Meta did not confirm control) shows the error and does not offer another move.
    (whatsappApi.metaConnect as any).mockRejectedValueOnce(alreadyLinked(true));
    await act(async () => { await result.current.launchSignup(undefined, { confirmTransfer: true }); });
    await finishSignInWith('CODE_2');
    expect(result.current.transferOffer).toBe(false);
    expect(result.current.error).toMatch(/already connected/);
  });

  it('lets the owner decline the move', async () => {
    (whatsappApi.metaConnect as any).mockRejectedValueOnce(alreadyLinked(true));
    const { result } = await setup();
    await act(async () => { await result.current.launchSignup(); });
    await finishSignInWith('CODE_1');
    expect(result.current.transferOffer).toBe(true);

    await act(async () => { result.current.dismissTransfer(); });
    expect(result.current.transferOffer).toBe(false);
    expect(loginCalls).toBe(1);
    expect(whatsappApi.metaConnect).toHaveBeenCalledTimes(1);
  });
});
