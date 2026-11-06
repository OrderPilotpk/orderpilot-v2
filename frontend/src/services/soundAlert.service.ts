/**
 * Sound alerts for the dashboard.
 *
 * A new order plays the recorded /sounds/new-order.wav; every other alert, and a new order whose file cannot
 * be loaded, uses a chime generated with the Web Audio API (the old design looked for /sounds/*.mp3, which were
 * never shipped, and every alert fell back to a robot voice, sometimes twice). A short voice phrase can still follow the sound. Browsers only allow sound after the user
 * has touched the page once; until then playing reports "blocked" so the screen can ask for a tap.
 */

const SOUND_ALERTS_KEY = 'orderpilot_sound_alerts_enabled';

export type AlertSoundKind = 'order' | 'payment' | 'chat';

export type PlayResult = 'played' | 'blocked' | 'disabled' | 'busy' | 'unsupported';

/** [frequency in Hz, start in ms, length in ms] */
const PATTERNS: Record<AlertSoundKind, Array<[number, number, number]>> = {
  order: [[660, 0, 170], [880, 190, 170], [1100, 380, 320]],
  payment: [[880, 0, 150], [660, 170, 150], [880, 340, 150], [660, 510, 280]],
  chat: [[520, 0, 240], [520, 330, 240], [660, 660, 300]],
};

const PHRASES: Record<AlertSoundKind, string> = {
  order: 'New order received!',
  payment: 'Payment verification required!',
  chat: 'Customer needs attention!',
};

/** Recorded sound used for a new order; the other kinds keep the generated chimes. */
const SOUND_FILES: Partial<Record<AlertSoundKind, string>> = {
  order: '/sounds/new-order.wav',
};

let audioContext: AudioContext | null = null;
let chimeEndsAt = 0;
const fileBuffers = new Map<string, Promise<AudioBuffer | null>>();

/** Fetches and decodes a sound file once. Resolves to null (not an error) if it cannot be loaded. */
function loadBuffer(ctx: AudioContext, url: string): Promise<AudioBuffer | null> {
  let cached = fileBuffers.get(url);
  if (!cached) {
    cached = (async () => {
      try {
        if (typeof fetch !== 'function' || typeof ctx.decodeAudioData !== 'function') return null;
        const response = await fetch(url);
        if (!response.ok) return null;

        return await ctx.decodeAudioData(await response.arrayBuffer());
      } catch {
        return null;
      }
    })();
    fileBuffers.set(url, cached);
  }

  return cached;
}

function getContext(): AudioContext | null {
  if (typeof window === 'undefined') return null;
  const Ctor = window.AudioContext ?? (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext;
  if (!Ctor) return null;
  audioContext ??= new Ctor();

  return audioContext;
}

export const soundAlertService = {
  /** Sound alerts are on unless the manager switched them off in Settings. */
  isEnabled(): boolean {
    if (typeof window === 'undefined' || typeof localStorage === 'undefined' || typeof localStorage.getItem !== 'function') return false;
    try {
      const stored = localStorage.getItem(SOUND_ALERTS_KEY);

      return stored === null ? true : stored === 'true';
    } catch {
      return false;
    }
  },

  setEnabled(enabled: boolean): void {
    if (typeof window === 'undefined' || typeof localStorage === 'undefined' || typeof localStorage.setItem !== 'function') return;
    try {
      localStorage.setItem(SOUND_ALERTS_KEY, String(enabled));
    } catch {
      // ignore
    }
  },

  /** Spoken phrase (text to speech). Cancels an utterance that is still running instead of stacking. */
  speakText(text: string): void {
    if (typeof window === 'undefined' || !('speechSynthesis' in window)) return;

    try {
      window.speechSynthesis.cancel();
      const utterance = new SpeechSynthesisUtterance(text);
      utterance.lang = 'en-US';
      utterance.rate = 1.0;
      utterance.pitch = 1.0;
      utterance.volume = 1.0;
      const voices = window.speechSynthesis.getVoices();
      const preferred = voices.find((v) => (v.lang.startsWith('en') && v.name.includes('Natural')) || v.lang === 'en-US');
      if (preferred) utterance.voice = preferred;
      window.speechSynthesis.speak(utterance);
    } catch (err) {
      console.warn('[SoundAlertService] Speech Synthesis error:', err);
    }
  },

  /**
   * Must be called from a click or tap once: browsers start the audio engine only after a user gesture.
   * Returns whether sound is now allowed.
   */
  async unlock(): Promise<boolean> {
    const ctx = getContext();
    if (!ctx) return false;
    try {
      if (ctx.state === 'suspended') await ctx.resume();

      return ctx.state === 'running';
    } catch {
      return false;
    }
  },

  /**
   * Plays the chime of this kind once. Never overlaps itself: if a chime is still sounding it does nothing.
   * With `speak`, the phrase for this kind follows the chime.
   */
  async playAlert(kind: AlertSoundKind, options: { speak?: boolean; force?: boolean; phrase?: string } = {}): Promise<PlayResult> {
    if (!options.force && !this.isEnabled()) return 'disabled';
    const ctx = getContext();
    if (!ctx) return 'unsupported';

    const now = Date.now();
    if (now < chimeEndsAt) return 'busy';

    try {
      if (ctx.state === 'suspended') await ctx.resume();
    } catch {
      return 'blocked';
    }
    if (ctx.state !== 'running') return 'blocked';

    const file = SOUND_FILES[kind];
    const buffer = file ? await loadBuffer(ctx, file) : null;
    if (buffer) {
      const source = ctx.createBufferSource();
      source.buffer = buffer;
      source.connect(ctx.destination);
      source.start();
      const lengthMs = Math.round(buffer.duration * 1000);
      chimeEndsAt = Date.now() + lengthMs + 200;
      if (options.speak) {
        setTimeout(() => this.speakText(options.phrase ?? PHRASES[kind]), lengthMs + 150);
      }

      return 'played';
    }

    const pattern = PATTERNS[kind];
    const start = ctx.currentTime + 0.02;
    let longest = 0;
    for (const [frequency, offsetMs, lengthMs] of pattern) {
      const osc = ctx.createOscillator();
      const gain = ctx.createGain();
      const from = start + offsetMs / 1000;
      const to = from + lengthMs / 1000;
      osc.type = 'sine';
      osc.frequency.setValueAtTime(frequency, from);
      gain.gain.setValueAtTime(0.0001, from);
      gain.gain.exponentialRampToValueAtTime(0.5, from + 0.02);
      gain.gain.exponentialRampToValueAtTime(0.0001, to);
      osc.connect(gain).connect(ctx.destination);
      osc.start(from);
      osc.stop(to + 0.02);
      longest = Math.max(longest, offsetMs + lengthMs);
    }
    chimeEndsAt = now + longest + 200;

    if (options.speak) {
      setTimeout(() => this.speakText(options.phrase ?? PHRASES[kind]), longest + 150);
    }

    return 'played';
  },

  async triggerNewOrderAlert(): Promise<void> {
    await this.playAlert('order', { speak: true });
  },

  async triggerPaymentVerificationAlert(): Promise<void> {
    await this.playAlert('payment', { speak: true });
  },

  async triggerCustomerAttentionAlert(): Promise<void> {
    await this.playAlert('chat', { speak: true });
  },

  async triggerDineInOrderAlert(tableNumber: string = '1'): Promise<void> {
    const result = await this.playAlert('order');
    if (result === 'played') {
      const tableText = tableNumber ? `Table ${tableNumber}` : 'a table';
      setTimeout(() => this.speakText(`New dine-in order received for ${tableText}!`), 900);
    }
  },
};
