import { useState } from 'react';
import { Link, useNavigate, useLocation } from 'react-router-dom';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { AlertCircle, Loader2, Eye, EyeOff, Sparkles } from 'lucide-react';
import { loginSchema, LoginFormData } from '../../lib/validations';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Card } from '../../components/ui/card';
import { authApi } from '../../api/auth.api';
import { useWorkspaceStore } from '../../store/workspace.store';

export function LoginPage() {
  const navigate = useNavigate();
  const location = useLocation();
  const searchParams = new URLSearchParams(location.search);
  const initialError = searchParams.get('error') || (location.state as any)?.error;
  const [apiError, setApiError] = useState<string | null>(initialError || null);
  const [showPassword, setShowPassword] = useState(false);
  const { setUser, setWorkspace } = useWorkspaceStore();
  // Superadmins with an authenticator get a ticket after the password, then enter the 6-digit code.
  const [challenge, setChallenge] = useState<string | null>(null);
  const [code, setCode] = useState('');
  const [verifying, setVerifying] = useState(false);

  const {
    register,
    handleSubmit,
    setValue,
    watch,
    getValues,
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
    try {
      const first = await authApi.login(data.email.trim(), data.password, Boolean(data.rememberMe));
      if (first.twoFactorRequired) {
        setChallenge(first.challenge);
        return;
      }
      completeSignIn(first);
    } catch (err: any) {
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
      setResendMsg('Please enter your email address first.');
      return;
    }
    try {
      setResendStatus('sending');
      await authApi.resendVerificationEmail(emailVal);
      setResendStatus('sent');
      setResendMsg('Verification link resent! Please check your inbox.');
    } catch (err: any) {
      setResendStatus('error');
      setResendMsg(err.message || 'Failed to resend verification link.');
    }
  };

  return (
    <div className="min-h-screen bg-grid-pattern flex items-center justify-center p-4 sm:p-6 text-brand-slate">
      <main className="w-full max-w-[440px] flex flex-col items-center">
        <Card className="w-full p-7 sm:p-9 relative overflow-hidden border-brand-border shadow-modal rounded-2xl">
          <div className="absolute top-0 left-0 right-0 h-1 bg-gradient-to-r from-emerald-500 via-brand-primary to-teal-500" />

          {/* Header */}
          <header className="flex flex-col items-center text-center mb-7">
            <Link to="/" className="inline-block mb-4 hover:opacity-90 transition-opacity">
              <img
                src="/brand/logo.png"
                alt="OrderPilot"
                className="h-12 w-auto object-contain"
              />
            </Link>
            <h1 className="text-xl sm:text-2xl font-bold tracking-tight text-brand-navy mb-1.5">
              Welcome back to OrderPilot
            </h1>
            <p className="text-sm text-brand-muted">
              Log in to your account to continue
            </p>
          </header>

          {apiError && (
            <div className={`p-3.5 mb-4 rounded-xl border text-xs font-medium flex items-start gap-2.5 ${
              isVerificationError
                ? 'bg-blue-50 border-blue-200 text-blue-900'
                : apiError.includes('pending SuperAdmin approval')
                  ? 'bg-amber-50 border-amber-200 text-amber-900'
                  : apiError.toLowerCase().includes('suspended') || (apiError.includes('trial period') && apiError.includes('expired'))
                    ? 'bg-rose-50 border-rose-200 text-rose-900'
                    : 'bg-red-50 border-red-200 text-red-700'
            }`}>
              <AlertCircle className={`w-4 h-4 shrink-0 mt-0.5 ${
                isVerificationError
                  ? 'text-blue-600'
                  : apiError.includes('pending SuperAdmin approval')
                    ? 'text-amber-600'
                    : apiError.toLowerCase().includes('suspended')
                      ? 'text-rose-600'
                      : 'text-red-600'
              }`} />
              <div className="flex-1 leading-relaxed whitespace-pre-line">
                <div>{apiError}</div>
                {isVerificationError && (
                  <div className="mt-2 pt-2 border-t border-blue-200/60 flex items-center justify-between gap-2">
                    <button
                      type="button"
                      disabled={resendStatus === 'sending'}
                      onClick={handleResend}
                      className="font-semibold text-blue-700 hover:text-blue-900 underline disabled:opacity-50 text-left"
                    >
                      {resendStatus === 'sending' ? 'Sending...' : 'Resend verification link'}
                    </button>
                    {resendMsg && (
                      <span className={`text-[11px] font-medium ${resendStatus === 'sent' ? 'text-emerald-700' : 'text-red-600'}`}>
                        {resendMsg}
                      </span>
                    )}
                  </div>
                )}
              </div>
            </div>
          )}

          {challenge && (
            <form onSubmit={onSubmitCode} className="space-y-4" aria-label="Two-factor sign-in">
              <p className="text-sm text-brand-muted text-left">
                Open your authenticator app and enter the 6-digit code for OrderPilot. Lost your phone? Use one of your recovery codes.
              </p>
              <Input
                id="two-factor-code"
                aria-label="Authenticator code"
                autoComplete="one-time-code"
                autoFocus
                placeholder="123456"
                value={code}
                onChange={(e) => setCode(e.target.value)}
              />
              <Button type="submit" variant="navy" disabled={verifying || code.trim().length < 6} className="w-full h-11 text-sm font-semibold flex items-center justify-center gap-2">
                {verifying && <Loader2 className="w-4 h-4 animate-spin" />}
                <span>{verifying ? 'Checking...' : 'Verify and sign in'}</span>
              </Button>
              <button type="button" onClick={() => { setChallenge(null); setCode(''); setApiError(null); }} className="w-full text-xs text-brand-muted hover:underline">
                Back to sign in
              </button>
            </form>
          )}

          {/* Form */}

          <form onSubmit={handleSubmit(onSubmit)} className={challenge ? 'hidden' : 'space-y-4'}>
            <div className="space-y-1.5 text-left">
              <label
                className="block text-xs font-semibold uppercase tracking-wider text-brand-slate"
                htmlFor="email"
              >
                Business Email
              </label>
              <Input
                id="email"
                type="email"
                placeholder="you@business.pk"
                {...register('email')}
              />
              {errors.email && (
                <p className="text-xs text-status-danger">{errors.email.message}</p>
              )}
            </div>

            <div className="space-y-1.5 text-left">
              <div className="flex items-center justify-between">
                <label
                  className="block text-xs font-semibold uppercase tracking-wider text-brand-slate"
                  htmlFor="password"
                >
                  Password
                </label>
                <Link
                  to="/forgot-password"
                  className="text-xs font-medium text-brand-primary hover:text-brand-primary-hover hover:underline"
                >
                  Forgot password?
                </Link>
              </div>
              <div className="relative flex items-center">
                <Input
                  id="password"
                  type={showPassword ? 'text' : 'password'}
                  placeholder="••••••••••••"
                  className="pr-10"
                  {...register('password')}
                />
                <button
                  type="button"
                  onClick={() => setShowPassword(!showPassword)}
                  className="absolute right-3 text-brand-muted hover:text-brand-navy transition-colors"
                  aria-label={showPassword ? 'Hide password' : 'Show password'}
                >
                  {showPassword ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                </button>
              </div>
              {errors.password && (
                <p className="text-xs text-status-danger">{errors.password.message}</p>
              )}
            </div>

            <div className="flex items-center justify-between pt-1">
              <label className="flex items-center text-xs text-brand-muted cursor-pointer select-none">
                <input
                  type="checkbox"
                  {...register('rememberMe')}
                  className="h-4 w-4 rounded border-brand-border text-brand-primary focus:ring-brand-primary/20 mr-2"
                />
                Remember me
              </label>
            </div>

            <div className="pt-2">
              <Button
                type="submit"
                variant="navy"
                disabled={isSubmitting}
                className="w-full h-11 text-sm font-semibold flex items-center justify-center gap-2"
              >
                {isSubmitting && <Loader2 className="w-4 h-4 animate-spin" />}
                <span>{isSubmitting ? 'Signing in...' : 'Log in to Workspace'}</span>
              </Button>
            </div>
          </form>

          {/* Footer Navigation */}
          <div className="mt-6 pt-5 border-t border-brand-border text-center">
            <p className="text-xs text-brand-muted">
              Don't have an OrderPilot account?{' '}
              <Link
                to="/signup"
                className="font-semibold text-brand-primary hover:underline ml-1"
              >
                Create an account
              </Link>
            </p>
          </div>
        </Card>

        {/* Hyderabad Footnote */}
        <p className="mt-6 text-xs text-brand-muted/80 text-center">
          OrderPilot Pakistan • Designed for businesses in Hyderabad & Sindh
        </p>
      </main>
    </div>
  );
}
