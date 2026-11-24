import * as React from 'react';
import { useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { Loader2, ArrowLeft } from 'lucide-react';
import { AuthField, AuthShell, authLinkClass } from './AuthShell';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { authApi } from '../../api/auth.api';

type VerifyState = 'ready' | 'verifying' | 'success' | 'expired' | 'already_verified' | 'error';

export function VerifyEmailPage() {
  const [searchParams] = useSearchParams();
  const navigate = useNavigate();

  const id = searchParams.get('id') || '';
  const hash = searchParams.get('hash') || '';
  const expires = searchParams.get('expires') || '';
  const signature = searchParams.get('signature') || '';

  const hasRequiredParams = Boolean(id && hash && expires && signature);

  const [state, setState] = useState<VerifyState>(hasRequiredParams ? 'ready' : 'error');
  const [errorMessage, setErrorMessage] = useState(
    hasRequiredParams ? '' : 'This verification link is missing required parameters.'
  );

  const [resendEmail, setResendEmail] = useState('');
  const [resendStatus, setResendStatus] = useState<'idle' | 'sending' | 'sent' | 'error'>('idle');
  const [resendMsg, setResendMsg] = useState('');

  const handleVerify = async () => {
    setState('verifying');
    setErrorMessage('');

    try {
      await authApi.verifyEmail(id, hash, expires, signature);
      setState('success');
    } catch (err: any) {
      const code = err.code || '';
      const msg = err.message || '';

      if (code === 'EXPIRED_VERIFICATION_LINK' || msg.toLowerCase().includes('expired')) {
        setState('expired');
        setErrorMessage(msg || 'This verification link has expired.');
      } else if (code === 'EMAIL_ALREADY_VERIFIED' || msg.toLowerCase().includes('already been verified')) {
        setState('already_verified');
        setErrorMessage(msg || 'This email address has already been verified.');
      } else {
        setState('error');
        setErrorMessage(msg || 'Invalid or corrupted verification link.');
      }
    }
  };

  const handleResend = async (e: React.FormEvent) => {
    e.preventDefault();
    const cleanEmail = resendEmail.trim();
    if (!cleanEmail) {
      setResendMsg('Enter your email address first.');
      return;
    }

    try {
      setResendStatus('sending');
      setResendMsg('');
      await authApi.resendVerificationEmail(cleanEmail);
      setResendStatus('sent');
      setResendMsg('If an unverified account exists for this email, a verification link has been sent.');
    } catch (err: any) {
      setResendStatus('error');
      setResendMsg(err.message || 'We could not send a new link. Try again in a minute.');
    }
  };

  const resendForm = (buttonLabel: string) => (
    <form onSubmit={handleResend} className="space-y-4" noValidate>
      <AuthField id="resend-email" label="Your email" help="We will send a new verification link to this address.">
        {(describedBy) => (
          <Input
            id="resend-email"
            type="email"
            autoComplete="email"
            placeholder="you@business.pk"
            value={resendEmail}
            onChange={(e) => setResendEmail(e.target.value)}
            aria-describedby={describedBy}
          />
        )}
      </AuthField>
      <Button type="submit" disabled={resendStatus === 'sending'} className="h-11 w-full">
        {resendStatus === 'sending' ? 'Sending…' : buttonLabel}
      </Button>
      {resendMsg && (
        <p role="status" className={`text-sm ${resendStatus === 'sent' ? 'text-success' : 'text-danger'}`}>{resendMsg}</p>
      )}
    </form>
  );

  const copy: Record<VerifyState, { title: string; description: React.ReactNode }> = {
    ready: { title: 'Verify your email', description: 'Confirm that this email address belongs to you.' },
    verifying: { title: 'Checking your link', description: 'This takes a moment.' },
    success: {
      title: 'Email verified',
      description: 'Your restaurant also needs approval by the OrderPilot team. You can log in as soon as it is approved.',
    },
    already_verified: { title: 'Email already verified', description: 'You can log in to your account.' },
    expired: { title: 'This link has expired', description: 'Links stay valid for 60 minutes. Ask for a new one below.' },
    error: { title: 'This link does not work', description: errorMessage || 'The link is incomplete or was changed. Ask for a new one below.' },
  };

  return (
    <AuthShell
      title={copy[state].title}
      description={copy[state].description}
      footer={(
        <Link to="/login" className={authLinkClass}>
          <ArrowLeft className="mr-1.5 h-4 w-4" aria-hidden="true" />
          Back to log in
        </Link>
      )}
    >
      {state === 'ready' && (
        <Button onClick={handleVerify} className="h-11 w-full">
          Verify email address
        </Button>
      )}

      {state === 'verifying' && (
        <p role="status" className="flex items-center gap-2 text-base text-ink-muted">
          <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />
          Checking…
        </p>
      )}

      {(state === 'success' || state === 'already_verified') && (
        <Button onClick={() => navigate('/login')} className="h-11 w-full">
          Go to log in
        </Button>
      )}

      {state === 'expired' && resendForm('Send a new link')}
      {state === 'error' && resendForm('Send a new link')}
    </AuthShell>
  );
}
