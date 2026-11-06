// @vitest-environment jsdom
import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, renderHook } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

import { whatsappApi } from '../api/whatsapp.api';
import { useMetaEmbeddedSignup } from '../hooks/useMetaEmbeddedSignup';

vi.mock('../api/whatsapp.api', () => ({
  whatsappApi: {
    metaConnect: vi.fn(),
    switchToBaileys: vi.fn(),
  },
}));

const connected = { status: 'connected', transport: 'meta_cloud', phone: '+92300', metaWabaId: 'WABA_1', metaPhoneNumberId: 'PHONE_1' };

let loginCallback: ((response: any) => void) | null = null;
let loginCalls = 0;

function metaMessage(data: object, origin = 'https://www.facebook.com') {
  window.dispatchEvent(new MessageEvent('message', { origin, data: JSON.stringify({ type: 'WA_EMBEDDED_SIGNUP', ...data }) }));
}

const finishMessage = () => metaMessage({ event: 'FINISH', data: { waba_id: 'WABA_1', phone_number_id: 'PHONE_1' } });

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  const wrapper = ({ children }: { children: React.ReactNode }) => <QueryClientProvider client={client}>{children}</QueryClientProvider>;
  return renderHook(() => useMetaEmbeddedSignup(), { wrapper });
}

beforeEach(() => {
  vi.useFakeTimers();
  loginCallback = null;
  loginCalls = 0;
  (window as any).FB = {
    init: vi.fn(),
    login: vi.fn((cb: (response: any) => void) => {
      loginCalls += 1;
      loginCallback = cb;
    }),
  };
  (whatsappApi.metaConnect as any).mockReset();
  (whatsappApi.metaConnect as any).mockResolvedValue(connected);
});

afterEach(() => {
  cleanup();
  vi.useRealTimers();
  delete (window as any).FB;
});

describe('Meta embedded signup has no time limit', () => {
  it('still connects when the owner takes ten minutes to finish the steps in Meta', async () => {
    const { result } = setup();
    await act(async () => { await result.current.launchSignup(); });
    expect(result.current.isConnecting).toBe(true);

    // The owner is slowly working through Meta's window on a slow connection.
    await act(async () => { await vi.advanceTimersByTimeAsync(10 * 60 * 1000); });
    expect(result.current.isConnecting).toBe(true);
    expect(result.current.error).toBeNull();

    // Finally done: Meta reports the account and hands over the code.
    await act(async () => { finishMessage(); });
    await act(async () => { loginCallback!({ authResponse: { code: 'CODE_123' } }); await vi.advanceTimersByTimeAsync(50); });

    expect(whatsappApi.metaConnect).toHaveBeenCalledTimes(1);
    expect(whatsappApi.metaConnect).toHaveBeenCalledWith({ code: 'CODE_123', waba_id: 'WABA_1', phone_number_id: 'PHONE_1' });
    expect(result.current.isConnecting).toBe(false);
    expect(result.current.error).toBeNull();
  });

  it('sends Meta\'s code to the server the moment it arrives (it is short-lived)', async () => {
    const { result } = setup();
    await act(async () => { await result.current.launchSignup(); });
    await act(async () => { finishMessage(); });

    await act(async () => { loginCallback!({ authResponse: { code: 'CODE_FAST' } }); });

    // no waiting: the request is already on its way
    expect(whatsappApi.metaConnect).toHaveBeenCalledTimes(1);
  });

  it('does not submit from the "finished" message alone (it has no code)', async () => {
    const { result } = setup();
    await act(async () => { await result.current.launchSignup(); });
    await act(async () => { finishMessage(); await vi.advanceTimersByTimeAsync(5000); });

    expect(whatsappApi.metaConnect).not.toHaveBeenCalled();
    expect(result.current.isConnecting).toBe(true);
  });

  it('still connects if the code arrives before the "finished" message', async () => {
    const { result } = setup();
    await act(async () => { await result.current.launchSignup(); });

    await act(async () => { loginCallback!({ authResponse: { code: 'CODE_FIRST' } }); await vi.advanceTimersByTimeAsync(400); });
    await act(async () => { finishMessage(); await vi.advanceTimersByTimeAsync(2000); });

    expect(whatsappApi.metaConnect).toHaveBeenCalledTimes(1);
    expect(whatsappApi.metaConnect).toHaveBeenCalledWith({ code: 'CODE_FIRST', waba_id: 'WABA_1', phone_number_id: 'PHONE_1' });
  });

  it('still connects when the "finished" message never comes: the server finds the account from the code', async () => {
    const { result } = setup();
    await act(async () => { await result.current.launchSignup(); });

    await act(async () => { loginCallback!({ authResponse: { code: 'CODE_ONLY' } }); await vi.advanceTimersByTimeAsync(3000); });

    expect(whatsappApi.metaConnect).toHaveBeenCalledWith({ code: 'CODE_ONLY', waba_id: undefined, phone_number_id: undefined });
    expect(result.current.isConnecting).toBe(false);
  });

  it('ignores messages that do not come from Facebook', async () => {
    const { result } = setup();
    await act(async () => { await result.current.launchSignup(); });
    await act(async () => { metaMessage({ event: 'FINISH', data: { waba_id: 'EVIL', phone_number_id: 'EVIL_P' } }, 'https://evil.example'); });
    await act(async () => { loginCallback!({ authResponse: { code: 'C' } }); await vi.advanceTimersByTimeAsync(3000); });

    expect(whatsappApi.metaConnect).toHaveBeenCalledWith({ code: 'C', waba_id: undefined, phone_number_id: undefined });
  });
});

describe('leaving, cancelling and starting again', () => {
  it('closing Meta\'s window stops the spinner with a clear message, and the owner can start again', async () => {
    const { result } = setup();
    await act(async () => { await result.current.launchSignup(); });
    await act(async () => { loginCallback!({ authResponse: null }); });

    expect(whatsappApi.metaConnect).not.toHaveBeenCalled();
    expect(result.current.isConnecting).toBe(false);
    expect(result.current.error).toMatch(/closed before the setup finished/i);

    await act(async () => { await result.current.launchSignup(); });
    expect(loginCalls).toBe(2);
    expect(result.current.isConnecting).toBe(true);
    expect(result.current.error).toBeNull();
  });

  it('Meta reporting a cancel stops the attempt', async () => {
    const { result } = setup();
    await act(async () => { await result.current.launchSignup(); });
    await act(async () => { metaMessage({ event: 'CANCEL', data: { current_step: 'PHONE_NUMBER_SETUP' } }); });

    expect(result.current.isConnecting).toBe(false);
    expect(result.current.error).toMatch(/cancelled/i);
  });

  it('Cancel stops waiting, and a late answer from the old window does nothing', async () => {
    const { result } = setup();
    await act(async () => { await result.current.launchSignup(); });
    const oldCallback = loginCallback!;
    await act(async () => { result.current.cancelSignup(); });
    expect(result.current.isConnecting).toBe(false);

    await act(async () => { finishMessage(); oldCallback({ authResponse: { code: 'LATE' } }); await vi.advanceTimersByTimeAsync(3000); });
    expect(whatsappApi.metaConnect).not.toHaveBeenCalled();
  });

  it('starting again replaces the earlier attempt: only one connection request is made', async () => {
    const { result } = setup();
    await act(async () => { await result.current.launchSignup(); });
    const firstCallback = loginCallback!;
    await act(async () => { await result.current.launchSignup(); });
    const secondCallback = loginCallback!;

    await act(async () => { finishMessage(); });
    await act(async () => { firstCallback({ authResponse: { code: 'OLD' } }); });
    expect(whatsappApi.metaConnect).not.toHaveBeenCalled();

    await act(async () => { secondCallback({ authResponse: { code: 'NEW' } }); await vi.advanceTimersByTimeAsync(50); });
    expect(whatsappApi.metaConnect).toHaveBeenCalledTimes(1);
    expect(whatsappApi.metaConnect).toHaveBeenCalledWith(expect.objectContaining({ code: 'NEW' }));
  });
});

describe('a slow or dropped connection while finishing', () => {
  it('retries straight away when the request itself could not reach the server', async () => {
    (whatsappApi.metaConnect as any)
      .mockRejectedValueOnce(new TypeError('Failed to fetch'))
      .mockResolvedValueOnce(connected);
    const { result } = setup();
    await act(async () => { await result.current.launchSignup(); });
    await act(async () => { finishMessage(); });
    await act(async () => { loginCallback!({ authResponse: { code: 'CODE_RETRY' } }); await vi.advanceTimersByTimeAsync(3000); });

    expect(whatsappApi.metaConnect).toHaveBeenCalledTimes(2);
    expect(result.current.isConnecting).toBe(false);
    expect(result.current.error).toBeNull();
  });

  it('says so clearly when the connection stays down', async () => {
    (whatsappApi.metaConnect as any).mockRejectedValue(new TypeError('Failed to fetch'));
    const { result } = setup();
    await act(async () => { await result.current.launchSignup(); });
    await act(async () => { finishMessage(); });
    await act(async () => { loginCallback!({ authResponse: { code: 'CODE_DOWN' } }); await vi.advanceTimersByTimeAsync(10000); });

    expect(whatsappApi.metaConnect).toHaveBeenCalledTimes(3);
    expect(result.current.isConnecting).toBe(false);
    expect(result.current.error).toMatch(/Check your internet and click Connect again/i);
  });

  it('shows the server\'s own message for a refusal and does not retry it', async () => {
    (whatsappApi.metaConnect as any).mockRejectedValue(Object.assign(new Error('This Meta WABA ID is already connected to another business workspace.'), { status: 422 }));
    const { result } = setup();
    await act(async () => { await result.current.launchSignup(); });
    await act(async () => { finishMessage(); });
    await act(async () => { loginCallback!({ authResponse: { code: 'CODE_X' } }); await vi.advanceTimersByTimeAsync(5000); });

    expect(whatsappApi.metaConnect).toHaveBeenCalledTimes(1);
    expect(result.current.error).toBe('This Meta WABA ID is already connected to another business workspace.');
    expect(result.current.isConnecting).toBe(false);
  });
});
