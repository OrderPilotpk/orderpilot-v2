import { expect } from 'vitest';
import { fireEvent, screen, waitFor } from '@testing-library/react';
import { SIGNUP_DRAFT_KEY } from '../features/auth/SignupPage';

/** The sign-up step shown now (1 to 3), read from "Step N of 4". */
export function currentSignupStep(): number {
  const text = screen.getByTestId('signup-step-count').textContent || '';
  return Number(/Step (\d+)/.exec(text)?.[1] ?? 0);
}

/** Presses Continue until the given step is open (each step is checked first, so the form must be valid up to it). */
export async function continueToStep(target = 3): Promise<void> {
  while (currentSignupStep() < target) {
    const before = currentSignupStep();
    fireEvent.click(screen.getByTestId('signup-continue'));
    await waitFor(() => expect(currentSignupStep()).toBeGreaterThan(before));
  }
}

/** The draft survives a reload on purpose; tests start clean. */
export function clearSignupDraft(): void {
  try {
    window.sessionStorage.removeItem(SIGNUP_DRAFT_KEY);
  } catch {
    // no storage in this environment
  }
}
