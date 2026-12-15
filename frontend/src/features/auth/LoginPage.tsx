import { useState } from 'react';
import { Link, useNavigate, useLocation } from 'react-router-dom';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { Loader2 } from 'lucide-react';
import { loginSchema, LoginFormData } from '../../lib/validations';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { PasswordInput } from '../../components/ui/password-input';
import { AuthField, AuthNotice, AuthShell, authLinkClass } from './AuthShell';
import { authApi } from '../../api/auth.api';
import { PendingTermsCard } from './PendingTermsCard';
import { useWorkspaceStore } from '../../store/workspace.store';

export function LoginPage() {
  const navigate = useNavigate();
  const location = useLocation();
  const searchParams = new URLSearchParams(location.search);
  const initialError = searchParams.get('error') || (location.state as any)?.error;
  const [apiError, setApiError] = useState<string | null>(initialError || null);
  const { setUser, setWorkspace } = useWorkspaceStore();
  // Superadmins with an authenticator get a ticket after the password, then enter the 6-digit code.
  const [challenge, setChallenge] = useState<string | null>(null);
  const [code, setCode] = useState('');
  const [verifying, setVerifying] = useState(false);
  // A restaurant still waiting for approval: the typed credentials (memory only) let the owner review updated terms, if there are any.
  const [selectedRestaurant, setSelectedRestaurant] = useState<string | null>(null);
  const [pendingCreds, setPendingCreds] = useState<{ email: string; password: string } | null>(null);

  const {
    register,
    handleSubmit,
    watch,
    formState: { errors, isSubmitting },
  } = useForm<LoginFormData>({
    resolver: zodResolver(loginSchema),
    defaultValues: {
      email: '',
      password: '',
      rememberMe: true,
    },
  });

  const onSubmit = async (data: LoginFormData) => {

    setApiError(null);
    setPendingCreds(null);
    setSelectedRestaurant(null);
    try {
      const first = await authApi.login(data.email.trim(), data.password, Boolean(data.rememberMe));
      if (first.twoFactorRequired) {
        setChallenge(first.challenge);
        return;
      }
      completeSignIn(first);
    } catch (err: any) {
      if (err?.code === 'REGISTRATION_PENDING') setPendingCreds({ email: data.email.trim(), password: data.password });
      setApiError(err.message || 'Login failed. Please check your credentials.');
    }
  };

  const onSubmitCode = async (event: React.FormEvent) => {
    event.preventDefault();
    if (!challenge) return;
    setApiError(null);
    setVerifying(true);
    try {
      completeSignIn(await authApi.verifyTwoFactor(challenge, code.trim()));
    } catch (err: any) {
      setApiError(err.message || 'That code is not right.');
      setCode('');
    } finally {
      setVerifying(false);
    }
  };

  const completeSignIn = (result: Exclude<Awaited<ReturnType<typeof authApi.login>>, { twoFactorRequired: true }>) => {
    {
      setUser(result.user);
      if (result.business) {
        setWorkspace({
          id: result.business.id,
          name: result.business.name,
          vertical: result.business.type,
          currency: result.business.currency,
        });
      }
      if (result.user?.is_superadmin) {
        navigate('/admin', { replace: true });
      } else {
        const fromState = (location.state as any)?.from;
        const target = (fromState && fromState !== '/dashboard' && !fromState.startsWith('/admin'))
          ? fromState
          : '/dashboard';
        navigate(target, { replace: true });
      }
    }
  };



  const [resendStatus, setResendStatus] = useState<'idle' | 'sending' | 'sent' | 'error'>('idle');
  const [resendMsg, setResendMsg] = useState('');

  const isVerificationError = apiError ? (apiError.toLowerCase().includes('verification') || apiError.toLowerCase().includes('verified')) : false;

  const handleResend = async () => {
    const emailVal = watch('email')?.trim();
    if (!emailVal) {
      setResendMsg('Enter your email address first.');
      return;
    }
    try {
      setResendStatus('sending');
      await authApi.resendVerificationEmail(emailVal);
      setResendStatus('sent');
      setResendMsg('Sent again. Check your inbox.');
    } catch (err: any) {
      setResendStatus('error');
      setResendMsg(err.message || 'We could not resend the link. Try again in a minute.');
    }
  };

  // While the owner reviews one restaurant's terms, the notice names that restaurant, never another.
  const noticeText = apiError && selectedRestaurant && apiError.includes('pending SuperAdmin approval')
    ? `Your account registration for '${selectedRestaurant}' is pending SuperAdmin approval. Your free trial will start once an administrator approves your account.`
    : apiError;
  const noticeTone = !apiError
    ? null
    : isVerificationError
      ? 'info'
      : apiError.includes('pending SuperAdmin approval')
        ? 'warning'
        : 'danger';

  return (
    <AuthShell
      title={challenge ? 'Enter your sign-in code' : 'Log in to OrderPilot'}
      description={challenge ? undefined : 'Use the email and password you signed up with.'}
      footer={challenge ? undefined : (
        <p>
          New to OrderPilot?{' '}
          <Link to="/signup" className={authLinkClass}>Create an account</Link>
        </p>
      )}
    >
      {apiError && noticeTone && (
        <AuthNotice tone={noticeTone} testId="login-notice">
          <p data-testid="login-notice-text">{noticeText}</p>
          {isVerificationError && (
            <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1">
              <button
                type="button"
                disabled={resendStatus === 'sending'}
                onClick={handleResend}
                className={authLinkClass + ' disabled:opacity-50'}
              >
                {resendStatus === 'sending' ? 'Sending…' : 'Resend verification link'}
              </button>
              {resendMsg && (
                <span className={resendStatus === 'sent' ? 'text-success' : 'text-danger'}>{resendMsg}</span>
              )}
            </div>
          )}
        </AuthNotice>
      )}

      {pendingCreds && <PendingTermsCard email={pendingCreds.email} password={pendingCreds.password} onSelected={setSelectedRestaurant} />}

      {challenge && (
        <form onSubmit={onSubmitCode} className="space-y-4" aria-label="Two-factor sign-in">
          <p className="text-base text-ink-muted">
            Open your authenticator app and enter the 6-digit code for OrderPilot. Lost your phone? Use one of your recovery codes.
          </p>
          <Input
            id="two-factor-code"
            aria-label="Authenticator code"
            autoComplete="one-time-code"
            inputMode="numeric"
            autoFocus
            placeholder="123456"
            value={code}
            onChange={(e) => setCode(e.target.value)}
            className="text-center text-lg tracking-[0.3em] tabular-nums"
          />
          <Button type="submit" disabled={verifying || code.trim().length < 6} className="h-11 w-full gap-2">
            {verifying && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />}
            <span>{verifying ? 'Checking…' : 'Verify and sign in'}</span>
          </Button>
          <Button type="button" variant="ghost" onClick={() => { setChallenge(null); setCode(''); setApiError(null); }} className="h-11 w-full">
            Back to sign in
          </Button>
        </form>
      )}

      <form
        onSubmit={(event) => {
          // A new attempt starts clean: the banner from the last attempt must not sit next to this attempt's field messages.
          setApiError(null);
          setResendStatus('idle');
          setResendMsg('');
          return handleSubmit(onSubmit)(event);
        }}
        onChange={() => { if (apiError) setApiError(null); }}
        className={challenge ? 'hidden' : 'space-y-5'}
        noValidate
      >
        <AuthField id="email" label="Email" error={errors.email?.message}>
          {(describedBy, invalid) => (
            <Input
              id="email"
              type="email"
              autoComplete="email"
              placeholder="you@business.pk"
              aria-describedby={describedBy}
              aria-invalid={invalid || undefined}
              {...register('email')}
            />
          )}
        </AuthField>

        <AuthField
          id="password"
          label="Password"
          error={errors.password?.message}
          aside={<Link to="/forgot-password" className={authLinkClass + ' text-sm'}>Forgot password?</Link>}
        >
          {(describedBy, invalid) => (
            <PasswordInput
              id="password"
              autoComplete="current-password"
              placeholder="••••••••••••"
              aria-describedby={describedBy}
              aria-invalid={invalid || undefined}
              {...register('password')}
            />
          )}
        </AuthField>

        <label className="flex min-h-[44px] cursor-pointer select-none items-center gap-3 text-base text-ink">
          <input
            type="checkbox"
            {...register('rememberMe')}
            className="h-5 w-5 rounded border-line-strong text-accent accent-accent focus-visible:ring-2 focus-visible:ring-accent"
          />
          Keep me logged in on this device
        </label>

        <Button type="submit" disabled={isSubmitting} className="h-11 w-full gap-2">
          {isSubmitting && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />}
          <span>{isSubmitting ? 'Logging in…' : 'Log in'}</span>
        </Button>
      </form>
    </AuthShell>
  );
}
