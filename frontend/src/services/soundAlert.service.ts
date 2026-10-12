/**
 * Real-Time Sound & Voice Alert Service for OrderPilot v2
 * Handles playback of custom audio files with Web Speech Synthesis (TTS) fallback.
 */

const SOUND_ALERTS_KEY = 'orderpilot_sound_alerts_enabled';

export const soundAlertService = {
  /**
   * Check if sound alerts are currently enabled by the store manager.
   * Defaults to true if key is not present.
   */
  isEnabled(): boolean {
    if (typeof window === 'undefined' || typeof localStorage === 'undefined' || typeof localStorage.getItem !== 'function') return false;
    try {
      const stored = localStorage.getItem(SOUND_ALERTS_KEY);
      return stored === null ? true : stored === 'true';
    } catch {
      return false;
    }
  },

  /**
   * Enable or disable sound alerts.
   */
  setEnabled(enabled: boolean): void {
    if (typeof window === 'undefined' || typeof localStorage === 'undefined' || typeof localStorage.setItem !== 'function') return;
    try {
      localStorage.setItem(SOUND_ALERTS_KEY, String(enabled));
    } catch {
      // ignore
    }
  },

  /**
   * Play fallback Web Speech Synthesis (Text-To-Speech)
   */
  speakText(text: string): void {
    if (typeof window === 'undefined' || !('speechSynthesis' in window)) return;

    try {
      // Cancel any ongoing speech to avoid overlapping queued utterances
      window.speechSynthesis.cancel();

      const utterance = new SpeechSynthesisUtterance(text);
      utterance.lang = 'en-US';
      utterance.rate = 1.0;
      utterance.pitch = 1.0;
      utterance.volume = 1.0;

      // Select a natural English voice if available
      const voices = window.speechSynthesis.getVoices();
      const preferredVoice = voices.find(
        (v) => (v.lang.startsWith('en') && v.name.includes('Natural')) || v.lang === 'en-US'
      );
      if (preferredVoice) {
        utterance.voice = preferredVoice;
      }

      window.speechSynthesis.speak(utterance);
    } catch (err) {
      console.warn('[SoundAlertService] Speech Synthesis error:', err);
    }
  },

  /**
   * Attempt to play custom audio file, falling back to Web Speech Synthesis.
   */
  async playSoundOrSpeak(soundPath: string, fallbackText: string): Promise<void> {
    if (!this.isEnabled()) return;

    try {
      const audio = new Audio(soundPath);
      
      // Listen for errors (e.g. 404 Not Found)
      let playFailed = false;
      
      audio.onerror = () => {
        playFailed = true;
        this.speakText(fallbackText);
      };

      await audio.play().catch((err) => {
        if (!playFailed) {
          // Play failed (e.g. file missing or browser policy block), fallback to TTS
          this.speakText(fallbackText);
        }
      });
    } catch (err) {
      // General error, fallback to TTS
      this.speakText(fallbackText);
    }
  },

  /**
   * Trigger "New order received!" alert.
   */
  async triggerNewOrderAlert(): Promise<void> {
    await this.playSoundOrSpeak('/sounds/new_order.mp3', 'New order received!');
  },

  /**
   * Trigger "Payment verification required!" alert.
   */
  async triggerPaymentVerificationAlert(): Promise<void> {
    await this.playSoundOrSpeak('/sounds/payment_verification.mp3', 'Payment verification required!');
  },

  /**
   * Trigger "Customer needs attention!" alert.
   */
  async triggerCustomerAttentionAlert(): Promise<void> {
    await this.playSoundOrSpeak('/sounds/customer_attention.mp3', 'Customer needs attention!');
  },

  /**
   * Trigger "New dine-in order received for Table X!" alert.
   */
  async triggerDineInOrderAlert(tableNumber: string = '1'): Promise<void> {
    const tableText = tableNumber ? `Table ${tableNumber}` : 'a table';
    await this.playSoundOrSpeak(
      '/sounds/dine_in_order.mp3',
      `New dine-in order received for ${tableText}!`
    );
  },
};
