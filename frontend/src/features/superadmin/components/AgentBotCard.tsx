import { useState } from 'react';
import { Bot, Loader2 } from 'lucide-react';
import { toast } from 'sonner';
import { cn } from '../../../lib/utils';

export interface AgentBotInfo {
  /** The platform-wide rollout mode: off, opt_in (only restaurants switched on) or all. */
  platform_mode: string;
  /** False when the new assistant is not available on this server at all. */
  kernel_available: boolean;
  /** This restaurant's own switch: true (on), false (off) or null (follow the platform setting). */
  override: boolean | null;
  /** Whether new customer chats of this restaurant go to the new assistant right now. */
  uses_new_assistant: boolean;
  /** Staging only: this restaurant is the test restaurant, and only the allowed numbers reach the new assistant. */
  pilot_here?: boolean;
}

const MODE_TEXT: Record<string, string> = {
  off: 'Off: no restaurant uses the new assistant unless it is switched on below',
  opt_in: 'Only restaurants switched on below use the new assistant',
  all: 'Every restaurant uses the new assistant unless it is switched off below',
};

interface Props {
  info: AgentBotInfo;
  onChange: (override: boolean | null) => Promise<void>;
}

/** Lets the SuperAdmin choose which WhatsApp assistant answers one restaurant (the new one or the older one). */
export function AgentBotCard({ info, onChange }: Props) {
  const [busy, setBusy] = useState(false);

  const choose = async (value: boolean | null) => {
    if (busy || value === info.override) return;
    setBusy(true);
    try {
      await onChange(value);
      toast.success('Saved. It applies to new customer chats; chats already in progress stay as they are.');
    } catch {
      toast.error('Could not save. Try again.');
    } finally {
      setBusy(false);
    }
  };

  const options: { label: string; value: boolean | null }[] = [
    { label: 'Follow platform setting', value: null },
    { label: 'Always on', value: true },
    { label: 'Always off', value: false },
  ];

  return (
    <div className="bg-white rounded-2xl border border-brand-border/80 p-5 shadow-xs space-y-3" data-testid="agent-bot-card">
      <div className="flex items-start gap-3 border-b border-brand-border/60 pb-3">
        <div className="mt-0.5 rounded-lg bg-brand-primary/10 p-2 text-brand-primary">
          <Bot className="h-4 w-4" />
        </div>
        <div>
          <h2 className="text-base font-bold text-brand-navy">WhatsApp assistant version</h2>
          <p className="text-xs text-brand-muted">
            Which assistant answers this restaurant's customers: the new one (agent) or the older one.
          </p>
        </div>
      </div>

      {!info.kernel_available && (
        <p className="rounded-lg bg-amber-50 p-2 text-xs text-amber-800">
          The new assistant is not available on this server, so the older one answers everyone.
        </p>
      )}

      <p className="text-sm text-brand-navy">
        Right now this restaurant uses the{' '}
        <span className={cn('font-bold', info.uses_new_assistant ? 'text-emerald-700' : 'text-slate-700')}>
          {info.uses_new_assistant ? 'new assistant' : 'older assistant'}
        </span>
        .
      </p>
      <p className="text-xs text-brand-muted">Platform setting: {MODE_TEXT[info.platform_mode] ?? info.platform_mode}.</p>
      {info.pilot_here && (
        <p className="text-xs text-brand-muted">
          This is the staging test restaurant: only the allowed test numbers reach the new assistant, whatever is chosen here.
        </p>
      )}

      <div className="flex flex-wrap items-center gap-2" role="group" aria-label="Assistant version for this restaurant">
        {options.map((option) => (
          <button
            key={option.label}
            type="button"
            disabled={busy}
            aria-pressed={info.override === option.value}
            onClick={() => void choose(option.value)}
            className={cn(
              'rounded-lg border px-3 py-1.5 text-xs font-semibold transition-colors disabled:opacity-60',
              info.override === option.value
                ? 'border-brand-primary bg-brand-primary text-white'
                : 'border-brand-border text-brand-slate hover:bg-brand-bg',
            )}
          >
            {option.label}
          </button>
        ))}
        {busy && <Loader2 className="h-4 w-4 animate-spin text-brand-muted" />}
      </div>
    </div>
  );
}
