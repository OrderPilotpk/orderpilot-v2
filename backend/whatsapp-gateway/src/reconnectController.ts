import { logger } from './logger';

export interface ReconnectControllerOptions {
  initialDelayMs?: number;
  backoffFactor?: number;
  maxDelayMs?: number;
  maxJitterMs?: number;
  maxRetries?: number;
}

export interface SessionReconnectState {
  generation: number;
  retryCount: number;
  timer: NodeJS.Timeout | null;
  terminated: boolean;
}

export interface ScheduleResult {
  scheduled: boolean;
  delayMs?: number;
  retryCount: number;
  maxRetriesExceeded?: boolean;
}

export class ReconnectController {
  private states = new Map<string, SessionReconnectState>();

  private initialDelayMs: number;
  private backoffFactor: number;
  private maxDelayMs: number;
  private maxJitterMs: number;
  private maxRetries: number;

  constructor(options: ReconnectControllerOptions = {}) {
    this.initialDelayMs = options.initialDelayMs ?? 2000;
    this.backoffFactor = options.backoffFactor ?? 2.0;
    this.maxDelayMs = options.maxDelayMs ?? 60000;
    this.maxJitterMs = options.maxJitterMs ?? 1000;

    const envRetries = process.env.GATEWAY_MAX_RECONNECT_RETRIES
      ? parseInt(process.env.GATEWAY_MAX_RECONNECT_RETRIES, 10)
      : NaN;
    this.maxRetries = options.maxRetries ?? (!isNaN(envRetries) && envRetries > 0 ? envRetries : 10);
  }

  getMaxRetries(): number {
    return this.maxRetries;
  }


  private getOrCreateState(sessionId: string): SessionReconnectState {
    let state = this.states.get(sessionId);
    if (!state) {
      state = {
        generation: 0,
        retryCount: 0,
        timer: null,
        terminated: false,
      };
      this.states.set(sessionId, state);
    }
    return state;
  }

  getGeneration(sessionId: string): number {
    return this.states.get(sessionId)?.generation ?? 0;
  }

  nextGeneration(sessionId: string): number {
    const state = this.getOrCreateState(sessionId);
    this.clearTimer(state);
    state.generation += 1;
    state.terminated = false;
    return state.generation;
  }

  getRetryCount(sessionId: string): number {
    return this.states.get(sessionId)?.retryCount ?? 0;
  }

  isTerminated(sessionId: string): boolean {
    return this.states.get(sessionId)?.terminated ?? false;
  }

  reset(sessionId: string): void {
    const state = this.states.get(sessionId);
    if (state) {
      this.clearTimer(state);
      state.retryCount = 0;
    }
  }

  cancel(sessionId: string): void {
    const state = this.states.get(sessionId);
    if (state) {
      this.clearTimer(state);
      state.generation += 1;
    }
  }

  terminate(sessionId: string): void {
    const state = this.getOrCreateState(sessionId);
    this.clearTimer(state);
    state.generation += 1;
    state.terminated = true;
  }

  calculateDelay(retryCount: number): number {
    const base = this.initialDelayMs * Math.pow(this.backoffFactor, retryCount);
    const bounded = Math.min(base, this.maxDelayMs);
    const jitter = this.maxJitterMs > 0 ? Math.floor(Math.random() * (this.maxJitterMs + 1)) : 0;
    return bounded + jitter;
  }

  scheduleReconnect(
    sessionId: string,
    onExecute: (generation: number) => Promise<void> | void
  ): ScheduleResult {
    const state = this.getOrCreateState(sessionId);

    if (state.terminated) {
      return { scheduled: false, retryCount: state.retryCount };
    }

    if (state.retryCount >= this.maxRetries) {
      return { scheduled: false, retryCount: state.retryCount, maxRetriesExceeded: true };
    }

    const currentRetry = state.retryCount;
    const delay = this.calculateDelay(currentRetry);
    state.retryCount += 1;

    this.clearTimer(state);

    const targetGeneration = state.generation;

    state.timer = setTimeout(async () => {
      state.timer = null;
      if (state.terminated || state.generation !== targetGeneration) {
        logger.debug(
          { sessionId, targetGeneration, currentGeneration: state.generation, terminated: state.terminated },
          'Discarding stale or terminated reconnect execution'
        );
        return;
      }
      try {
        await onExecute(targetGeneration);
      } catch (err: any) {
        logger.warn({ sessionId, generation: targetGeneration, err: err?.message }, 'Error in reconnect execution callback');
      }
    }, delay);

    return {
      scheduled: true,
      delayMs: delay,
      retryCount: state.retryCount,
    };
  }

  private clearTimer(state: SessionReconnectState): void {
    if (state.timer) {
      clearTimeout(state.timer);
      state.timer = null;
    }
  }
}
