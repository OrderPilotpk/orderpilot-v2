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
  // The server now requires a reason of 3 to 500 characters for an override, so the text is saved when the field is left (not per keystroke).
  const [draft, setDraft] = React.useState(overrideReason);
  React.useEffect(() => setDraft(overrideReason), [overrideReason]);
  const commitReason = () => {
    const next = draft.trim();
    if (onReasonChange && next.length >= 3 && next !== overrideReason) onReasonChange(next);
    else setDraft(overrideReason);
  };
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
    <tr className="hover:bg-counter/40 transition-colors border-b border-line/40">
      {/* Feature Name & Description */}
      <td className="px-4 py-3.5 text-ink max-w-xs">
        <div>
          <div className="flex items-center gap-2">
            <span className="text-xs font-bold">{featureName}</span>
            {adminOverride !== null && (
              <span
                className={cn(
                  'px-1.5 py-0.5 rounded text-xs font-bold border',
                  adminOverride
                    ? 'bg-counter text-ink border-line'
                    : 'bg-danger-soft text-danger border-danger/30'
                )}
              >
                Override Active
              </span>
            )}
          </div>
          {description && (
            <p className="text-xs text-ink-subtle font-normal mt-0.5 leading-snug">
              {description}
            </p>
          )}
        </div>
      </td>

      {/* Plan Access */}
      <td className="px-4 py-3.5 text-ink-muted font-medium whitespace-nowrap">
        {isNoPlan ? (
          <span className="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-counter text-ink-muted border border-line">
            No active plan
          </span>
        ) : (
          <div className="flex items-center gap-1.5">
            {planAccessBool ? (
              <CheckCircle2 className="w-4 h-4 text-accent-strong shrink-0" />
            ) : (
              <XCircle className="w-4 h-4 text-ink-subtle shrink-0" />
            )}
            <span className="text-xs">{planAccessDisplay}</span>
          </div>
        )}
      </td>

      {/* Admin Override 3-Way Segmented Control */}
      <td className="px-4 py-3.5 whitespace-nowrap">
        <div className="inline-flex rounded-xl p-0.5 bg-counter border border-line text-xs">
          <button
            type="button"
            onClick={() => onToggleOverride(null)}
            className={cn(
              'px-2.5 py-1 rounded-lg font-semibold transition-colors text-xs',
              adminOverride === null
                ? 'bg-paper text-ink border border-line'
                : 'text-ink-muted hover:text-ink'
            )}
            title="Revert to tenant's subscription plan"
          >
            Plan Default
          </button>
          <button
            type="button"
            onClick={() => onToggleOverride(true)}
            className={cn(
              'px-2.5 py-1 rounded-lg font-semibold transition-colors text-xs',
              adminOverride === true
                ? 'bg-accent text-white'
                : 'text-ink-muted hover:text-accent-strong'
            )}
            title="Force enable this feature regardless of plan"
          >
            Force ON
          </button>
          <button
            type="button"
            onClick={() => onToggleOverride(false)}
            className={cn(
              'px-2.5 py-1 rounded-lg font-semibold transition-colors text-xs',
              adminOverride === false
                ? 'bg-danger text-white'
                : 'text-ink-muted hover:text-danger'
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
                ? 'bg-accent-soft text-accent-strong border-accent/30'
                : 'bg-counter text-ink-muted border-line'
            )}
          >
            {finalAccess ? <CheckCircle2 className="w-3.5 h-3.5" /> : <XCircle className="w-3.5 h-3.5" />}
            {finalAccess ? 'Enabled' : 'Disabled'}
          </span>
          <span className="text-xs text-ink-subtle font-medium">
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
          aria-label={`Override reason for ${featureName}`}
          value={draft}
          disabled={adminOverride === null}
          onChange={(e) => setDraft(e.target.value)}
          onBlur={commitReason}
          onKeyDown={(e) => { if (e.key === 'Enter') commitReason(); }}
          maxLength={500}
          placeholder={adminOverride !== null ? 'e.g. Special trial grant' : 'No override active'}
          className="w-full max-w-xs px-2.5 py-1 text-xs bg-counter/60 border border-line rounded focus:bg-paper focus:outline-none focus:ring-1 focus:ring-accent text-ink placeholder:text-ink-subtle disabled:opacity-40 disabled:cursor-not-allowed"
        />
      </td>
    </tr>
  );
}
