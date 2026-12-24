import { ApiError } from '../../api/http';
import type { PlanErrorInfo } from '../superadmin/finance/plans/planLogic';

export const OVERRIDE_REASON_MIN = 3;
export const OVERRIDE_REASON_MAX = 500;

/** Readable wording for a rejected feature override (`VALIDATION_ERROR` with `error.details.reason`, `FEATURE_NOT_OVERRIDABLE`). */
export function overrideErrorInfo(error: unknown): PlanErrorInfo {
  if (error instanceof ApiError) {
    const details = (error.details && typeof error.details === 'object' ? error.details : {}) as Record<string, unknown>;
    if (error.code === 'FEATURE_NOT_OVERRIDABLE') return { message: 'This feature cannot be overridden for a restaurant.', items: [] };
    if (error.code === 'VALIDATION_ERROR' || error.status === 422) {
      const reason = Array.isArray(details.reason) ? details.reason.filter((x): x is string => typeof x === 'string') : [];
      return { message: 'The override was not saved.', items: reason.length ? reason : [`Enter a reason of ${OVERRIDE_REASON_MIN} to ${OVERRIDE_REASON_MAX} characters.`] };
    }
    if (error.status === 403) return { message: 'You are not allowed to change feature overrides.', items: [] };
  }
  return { message: 'The override could not be saved. Nothing was changed; try again.', items: [] };
}
