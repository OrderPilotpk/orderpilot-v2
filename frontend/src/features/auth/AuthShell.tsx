import * as React from 'react';
import { Link } from 'react-router-dom';
import { AlertCircle, CheckCircle2, Info } from 'lucide-react';
import { cn } from '../../lib/utils';
import { BrandLogo } from '../../components/shared/BrandLogo';

/**
 * The frame every sign-in and first-run screen shares: the OrderPilot logo, one heading, one plain sentence, the form,
 * and a quiet footer line. One column, one flat paper surface on the counter background, no decoration.
 */
export function AuthShell({
  title,
  description,
  children,
  footer,
  width = 'narrow',
}: {
  title: React.ReactNode;
  description?: React.ReactNode;
  children: React.ReactNode;
  footer?: React.ReactNode;
  width?: 'narrow' | 'wide' | 'form';
}) {
  return (
    <div className="min-h-screen bg-counter px-4 py-8 text-ink sm:py-14">
      <main className={cn('mx-auto w-full', width === 'form' ? 'max-w-[600px]' : width === 'wide' ? 'max-w-[520px]' : 'max-w-[440px]')}>
        <Link to="/" className="mb-6 inline-flex min-h-[44px] items-center rounded-lg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-offset-2" aria-label="OrderPilot home">
          <BrandLogo className="h-14 w-auto sm:h-16" />
        </Link>
        <section className="rounded-xl border border-line bg-paper p-6 sm:p-8" aria-labelledby="auth-title">
          <h1 id="auth-title" className="text-2xl font-semibold text-ink">{title}</h1>
          {description && <p className="mt-1.5 text-base text-ink-muted">{description}</p>}
          <div className="mt-6">{children}</div>
        </section>
        {footer && <div className="mt-5 text-center text-sm text-ink-muted">{footer}</div>}
      </main>
    </div>
  );
}

/** One labelled field: sentence-case label, optional help, and the error right under the control, wired for screen readers. */
export function AuthField({
  id,
  label,
  required,
  help,
  error,
  aside,
  children,
}: {
  id: string;
  label: string;
  required?: boolean;
  help?: React.ReactNode;
  error?: string | null;
  aside?: React.ReactNode;
  children: (describedBy: string | undefined, invalid: boolean) => React.ReactNode;
}) {
  const helpId = help ? `${id}-help` : undefined;
  const errorId = error ? `${id}-error` : undefined;
  const describedBy = [helpId, errorId].filter(Boolean).join(' ') || undefined;
  return (
    <div className="space-y-1.5">
      <div className="flex min-h-[24px] items-center justify-between gap-3">
        <label htmlFor={id} className="text-sm font-medium text-ink">
          {label}
          {required && <span className="text-ink-subtle"> (required)</span>}
        </label>
        {aside}
      </div>
      {children(describedBy, Boolean(error))}
      {help && <p id={helpId} className="text-sm text-ink-muted">{help}</p>}
      {error && <p id={errorId} className="text-sm text-danger">{error}</p>}
    </div>
  );
}

type NoticeTone = 'danger' | 'warning' | 'info' | 'success';

const NOTICE_TONE: Record<NoticeTone, string> = {
  danger: 'border-danger/30 bg-danger-soft text-ink',
  warning: 'border-warning/30 bg-warning-soft text-ink',
  info: 'border-line bg-counter text-ink',
  success: 'border-success/30 bg-success-soft text-ink',
};

const NOTICE_ICON: Record<NoticeTone, string> = {
  danger: 'text-danger',
  warning: 'text-warning',
  info: 'text-ink-muted',
  success: 'text-success',
};

/** A message about the whole form (server error, pending approval, link sent). Announced to screen readers. */
export function AuthNotice({ tone, children, testId }: { tone: NoticeTone; children: React.ReactNode; testId?: string }) {
  const Icon = tone === 'success' ? CheckCircle2 : tone === 'info' ? Info : AlertCircle;
  return (
    <div
      role={tone === 'danger' ? 'alert' : 'status'}
      data-testid={testId}
      className={cn('mb-5 flex items-start gap-2.5 rounded-lg border p-3.5 text-sm', NOTICE_TONE[tone])}
    >
      <Icon className={cn('mt-0.5 h-4 w-4 shrink-0', NOTICE_ICON[tone])} aria-hidden="true" />
      <div className="min-w-0 flex-1 whitespace-pre-line">{children}</div>
    </div>
  );
}

/** The plain text-link style used for secondary actions on these screens (44px tall on phones). */
export const authLinkClass =
  'inline-flex min-h-[44px] min-w-[44px] items-center justify-center font-medium text-accent hover:text-accent-strong hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-offset-2 rounded sm:min-h-0';
