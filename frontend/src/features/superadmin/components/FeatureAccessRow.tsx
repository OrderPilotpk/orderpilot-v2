import React from 'react';
import { CheckCircle2, XCircle } from 'lucide-react';
import { cn } from '../../../lib/utils';

interface FeatureAccessRowProps {
  featureKey: string;
  featureName: string;
  description?: string;
  planAccess: boolean | string | null;
  adminOverride: boolean | null;
  finalAccess: boolean;
  overrideReason?: string;
  onToggleOverride: (override: boolean | null) => void;
  onReasonChange?: (reason: string) => void;
}

export function FeatureAccessRow({
  featureKey,
  featureName,
  description,
  planAccess,
  adminOverride,
  finalAccess,
  overrideReason = '',
  onToggleOverride,
  onReasonChange,
}: FeatureAccessRowProps) {
  const isNoPlan = planAccess === null || planAccess === 'No active plan';
  const planAccessDisplay = isNoPlan
    ? 'No active plan'
    : typeof planAccess === 'string'
    ? planAccess
    : planAccess
    ? 'Included'
    : 'Not Included';
  const planAccessBool = !isNoPlan && (typeof planAccess === 'string' ? planAccess !== 'Not Included' && planAccess !== 'false' : Boolean(planAccess));

  return (
    <tr className="hover:bg-brand-bg/40 transition-colors border-b border-brand-border/40">
      {/* Feature Name & Description */}
      <td className="px-4 py-3.5 text-brand-navy max-w-xs">
        <div>
          <div className="flex items-center gap-2">
            <span className="text-xs font-bold">{featureName}</span>
            {adminOverride !== null && (
              <span
                className={cn(
                  'px-1.5 py-0.5 rounded text-[10px] font-bold border',
                  adminOverride
                    ? 'bg-purple-50 text-purple-700 border-purple-200'
                    : 'bg-rose-50 text-rose-700 border-rose-200'
                )}
              >
                Override Active
              </span>
            )}
          </div>
          {description && (
            <p className="text-[11px] text-slate-400 font-normal mt-0.5 leading-snug">
              {description}
            </p>
          )}
        </div>
      </td>

      {/* Plan Access */}
      <td className="px-4 py-3.5 text-brand-muted font-medium whitespace-nowrap">
        {isNoPlan ? (
          <span className="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-medium bg-slate-100 text-slate-500 border border-slate-200">
            No active plan
          </span>
        ) : (
          <div className="flex items-center gap-1.5">
            {planAccessBool ? (
              <CheckCircle2 className="w-4 h-4 text-emerald-600 shrink-0" />
            ) : (
              <XCircle className="w-4 h-4 text-slate-400 shrink-0" />
            )}
            <span className="text-xs">{planAccessDisplay}</span>
          </div>
        )}
      </td>

      {/* Admin Override 3-Way Segmented Control */}
      <td className="px-4 py-3.5 whitespace-nowrap">
        <div className="inline-flex rounded-xl p-0.5 bg-slate-100 border border-slate-200 text-xs">
          <button
            type="button"
            onClick={() => onToggleOverride(null)}
            className={cn(
              'px-2.5 py-1 rounded-lg font-semibold transition-all text-[11px]',
              adminOverride === null
                ? 'bg-white text-slate-800 shadow-xs border border-slate-200/80'
                : 'text-slate-500 hover:text-slate-800'
            )}
            title="Revert to tenant's subscription plan"
          >
            Plan Default
          </button>
          <button
            type="button"
            onClick={() => onToggleOverride(true)}
            className={cn(
              'px-2.5 py-1 rounded-lg font-semibold transition-all text-[11px]',
              adminOverride === true
                ? 'bg-emerald-600 text-white shadow-xs'
                : 'text-slate-500 hover:text-emerald-700'
            )}
            title="Force enable this feature regardless of plan"
          >
            Force ON
          </button>
          <button
            type="button"
            onClick={() => onToggleOverride(false)}
            className={cn(
              'px-2.5 py-1 rounded-lg font-semibold transition-all text-[11px]',
              adminOverride === false
                ? 'bg-rose-600 text-white shadow-xs'
                : 'text-slate-500 hover:text-rose-700'
            )}
            title="Force disable this feature regardless of plan"
          >
            Force OFF
          </button>
        </div>
      </td>

      {/* Final Access Badge */}
      <td className="px-4 py-3.5 whitespace-nowrap">
        <div className="flex flex-col gap-0.5">
          <span
            className={cn(
              'inline-flex items-center gap-1 px-2.5 py-0.5 rounded-md text-xs font-bold border w-fit',
              finalAccess
                ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                : 'bg-slate-100 text-slate-500 border-slate-200'
            )}
          >
            {finalAccess ? <CheckCircle2 className="w-3.5 h-3.5" /> : <XCircle className="w-3.5 h-3.5" />}
            {finalAccess ? 'Enabled' : 'Disabled'}
          </span>
          <span className="text-[10px] text-slate-400 font-medium">
            {adminOverride === true
              ? 'Overridden ON'
              : adminOverride === false
              ? 'Overridden OFF'
              : 'Via Plan'}
          </span>
        </div>
      </td>

      {/* Override Reason Field */}
      <td className="px-4 py-3.5">
        <input
          type="text"
          value={overrideReason}
          disabled={adminOverride === null}
          onChange={(e) => onReasonChange && onReasonChange(e.target.value)}
          placeholder={adminOverride !== null ? 'e.g. Special trial grant' : 'No override active'}
          className="w-full max-w-xs px-2.5 py-1 text-xs bg-brand-bg/60 border border-brand-border rounded focus:bg-white focus:outline-none focus:ring-1 focus:ring-brand-primary text-brand-navy placeholder:text-brand-placeholder disabled:opacity-40 disabled:cursor-not-allowed"
        />
      </td>
    </tr>
  );
}
