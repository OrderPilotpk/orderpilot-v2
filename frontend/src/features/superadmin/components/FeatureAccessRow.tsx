import React from 'react';
import { CheckCircle2, XCircle, Sparkles } from 'lucide-react';
import { cn } from '../../../lib/utils';

interface FeatureAccessRowProps {
  featureName: string;
  planAccess: boolean | string;
  adminOverride: boolean;
  finalAccess: boolean;
  overrideReason?: string;
  onToggleOverride: (enabled: boolean) => void;
  onReasonChange?: (reason: string) => void;
}

export function FeatureAccessRow({
  featureName,
  planAccess,
  adminOverride,
  finalAccess,
  overrideReason = '',
  onToggleOverride,
  onReasonChange,
}: FeatureAccessRowProps) {
  const planAccessDisplay = typeof planAccess === 'string' ? planAccess : planAccess ? 'Included' : 'Not Included';
  const planAccessBool = typeof planAccess === 'string' ? planAccess !== 'Not Included' && planAccess !== 'false' : planAccess;

  return (
    <tr className="hover:bg-brand-bg/40 transition-colors border-b border-brand-border/40">
      <td className="px-4 py-3.5 font-semibold text-brand-navy">
        <div className="flex items-center gap-2">
          <span>{featureName}</span>
          {adminOverride && (
            <span className="px-1.5 py-0.2 rounded text-[10px] font-bold bg-purple-100 text-purple-700 border border-purple-200">
              Override Active
            </span>
          )}
        </div>
      </td>

      {/* Plan Access */}
      <td className="px-4 py-3.5 text-brand-muted font-medium">
        <div className="flex items-center gap-1.5">
          {planAccessBool ? (
            <CheckCircle2 className="w-4 h-4 text-emerald-600 shrink-0" />
          ) : (
            <XCircle className="w-4 h-4 text-slate-400 shrink-0" />
          )}
          <span>{planAccessDisplay}</span>
        </div>
      </td>

      {/* Admin Override Toggle */}
      <td className="px-4 py-3.5">
        <label className="relative inline-flex items-center cursor-pointer">
          <input
            type="checkbox"
            checked={adminOverride}
            onChange={(e) => onToggleOverride(e.target.checked)}
            className="sr-only peer"
          />
          <div className="w-9 h-5 bg-slate-200 peer-focus:outline-none rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-slate-300 after:border after:rounded-full after:h-4 after:w-4 after:transition-all peer-checked:bg-brand-primary"></div>
          <span className="ml-2 text-xs font-semibold text-brand-slate">
            {adminOverride ? 'OVERRIDE ON' : 'OFF'}
          </span>
        </label>
      </td>

      {/* Final Access Badge */}
      <td className="px-4 py-3.5">
        <span
          className={cn(
            'inline-flex items-center gap-1 px-2.5 py-1 rounded-md text-xs font-bold border',
            finalAccess
              ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
              : 'bg-slate-100 text-slate-500 border-slate-200'
          )}
        >
          {finalAccess ? <CheckCircle2 className="w-3.5 h-3.5" /> : <XCircle className="w-3.5 h-3.5" />}
          {finalAccess ? 'Enabled' : 'Disabled'}
        </span>
      </td>

      {/* Override Reason Field */}
      <td className="px-4 py-3.5">
        <input
          type="text"
          value={overrideReason}
          disabled={!adminOverride}
          onChange={(e) => onReasonChange && onReasonChange(e.target.value)}
          placeholder={adminOverride ? 'e.g. Trial access for client' : 'No override reason'}
          className="w-full max-w-xs px-2.5 py-1 text-xs bg-brand-bg/60 border border-brand-border rounded focus:bg-white focus:outline-none focus:ring-1 focus:ring-brand-primary text-brand-navy placeholder:text-brand-placeholder disabled:opacity-50 disabled:cursor-not-allowed"
        />
      </td>
    </tr>
  );
}
