// @vitest-environment jsdom
import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';

type FakeState = 'running' | 'suspended';

const buffers: unknown[] = [];

function installAudioContext(initial: FakeState, resumeTo: FakeState = 'running') {
  const oscillators: Array<{ frequency: number }> = [];
  class FakeAudioContext {
    state: FakeState = initial;
    currentTime = 0;
    destination = {};
    async resume() {
      this.state = resumeTo;
    }
    decodeAudioData = vi.fn(async () => ({ duration: 3.02 }));
    createBufferSource() {
      const source = { buffer: null as unknown, connect() {}, start: () => buffers.push(source.buffer) };

      return source;
    }
    createGain() {
      return { gain: { setValueAtTime() {}, exponentialRampToValueAtTime() {} }, connect: () => ({ connect() {} }) };
    }
    createOscillator() {
      const osc = {
        type: 'sine',
        frequency: { setValueAtTime: (f: number) => oscillators.push({ frequency: f }) },
        connect: () => ({ connect() {} }),
        start() {},
        stop() {},
      };

      return osc;
    }
  }
  (window as any).AudioContext = FakeAudioContext;

  return oscillators;
}

async function freshService() {
  vi.resetModules();

  return (await import('../services/soundAlert.service')).soundAlertService;
}

beforeEach(() => {
  buffers.length = 0;
  vi.unstubAllGlobals();
  localStorage.clear();
  delete (window as any).speechSynthesis;
});

afterEach(() => {
  delete (window as any).AudioContext;
  vi.useRealTimers();
});

describe('soundAlertService: a chime generated in the browser, no audio files', () => {
  it('plays a different chime for each kind of alert', async () => {
    const oscillators = installAudioContext('running');
    const service = await freshService();
    vi.useFakeTimers();

    expect(await service.playAlert('order')).toBe('played');
    const order = oscillators.splice(0).map((o) => o.frequency);
    vi.setSystemTime(Date.now() + 10_000);
    expect(await service.playAlert('payment')).toBe('played');
    const payment = oscillators.splice(0).map((o) => o.frequency);
    vi.setSystemTime(Date.now() + 10_000);
    expect(await service.playAlert('chat')).toBe('played');
    const chat = oscillators.splice(0).map((o) => o.frequency);

    expect(order.length).toBeGreaterThan(0);
    expect(new Set([order.join(), payment.join(), chat.join()]).size).toBe(3);
  });

  it('never overlaps itself: a second request while the chime is sounding does nothing', async () => {
    const oscillators = installAudioContext('running');
    const service = await freshService();

    expect(await service.playAlert('order')).toBe('played');
    const started = oscillators.length;
    expect(await service.playAlert('order')).toBe('busy');
    expect(oscillators.length).toBe(started);
  });

  it('reports "blocked" when the browser has not allowed sound yet, and works after unlock()', async () => {
    installAudioContext('suspended', 'suspended');
    const blocked = await freshService();
    expect(await blocked.playAlert('order')).toBe('blocked');
    expect(await blocked.unlock()).toBe(false);

    installAudioContext('suspended', 'running');
    const allowed = await freshService();
    expect(await allowed.unlock()).toBe(true);
    expect(await allowed.playAlert('order')).toBe('played');
  });

  it('plays nothing when the manager switched sound alerts off, unless forced', async () => {
    installAudioContext('running');
    const service = await freshService();
    service.setEnabled(false);

    expect(service.isEnabled()).toBe(false);
    expect(await service.playAlert('order')).toBe('disabled');
    expect(await service.playAlert('order', { force: true })).toBe('played');
  });

  it('says "unsupported" when the browser has no audio engine', async () => {
    delete (window as any).AudioContext;
    delete (window as any).webkitAudioContext;
    const service = await freshService();

    expect(await service.playAlert('order')).toBe('unsupported');
  });

  it('the voice phrase follows the chime, once, and is not stacked', async () => {
    installAudioContext('running');
    const speak = vi.fn();
    const cancel = vi.fn();
    (window as any).speechSynthesis = { speak, cancel, getVoices: () => [] };
    (window as any).SpeechSynthesisUtterance = class {
      constructor(public text: string) {}
    };
    const service = await freshService();
    vi.useFakeTimers();

    await service.playAlert('order', { speak: true });
    expect(speak).not.toHaveBeenCalled();
    await vi.advanceTimersByTimeAsync(2000);

    expect(speak).toHaveBeenCalledTimes(1);
    expect(speak.mock.calls[0][0].text).toBe('New order received!');
    expect(cancel).toHaveBeenCalled();
  });

  it('a new order plays the recorded sound file, and the other kinds keep the generated chimes', async () => {
    const oscillators = installAudioContext('running');
    const fetchMock = vi.fn(async () => ({ ok: true, arrayBuffer: async () => new ArrayBuffer(8) }));
    vi.stubGlobal('fetch', fetchMock);
    const service = await freshService();
    vi.useFakeTimers();

    expect(await service.playAlert('order')).toBe('played');
    expect(fetchMock).toHaveBeenCalledWith('/sounds/new-order.wav');
    expect(buffers).toHaveLength(1);
    expect(oscillators).toHaveLength(0);

    vi.setSystemTime(Date.now() + 10_000);
    expect(await service.playAlert('order')).toBe('played');
    expect(fetchMock).toHaveBeenCalledTimes(1);

    vi.setSystemTime(Date.now() + 10_000);
    expect(await service.playAlert('payment')).toBe('played');
    expect(oscillators.length).toBeGreaterThan(0);
  });

  it('falls back to the generated chime when the sound file cannot be loaded', async () => {
    const oscillators = installAudioContext('running');
    vi.stubGlobal('fetch', vi.fn(async () => ({ ok: false })));
    const service = await freshService();

    expect(await service.playAlert('order')).toBe('played');
    expect(buffers).toHaveLength(0);
    expect(oscillators.length).toBeGreaterThan(0);
  });

  it('a 3 second sound does not overlap itself at the 5 second repeat', async () => {
    installAudioContext('running');
    vi.stubGlobal('fetch', vi.fn(async () => ({ ok: true, arrayBuffer: async () => new ArrayBuffer(8) })));
    const service = await freshService();
    vi.useFakeTimers();

    expect(await service.playAlert('order')).toBe('played');
    vi.setSystemTime(Date.now() + 1_000);
    expect(await service.playAlert('order')).toBe('busy');
    vi.setSystemTime(Date.now() + 4_000);
    expect(await service.playAlert('order')).toBe('played');
  });
});
