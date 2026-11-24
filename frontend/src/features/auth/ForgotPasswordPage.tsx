import { useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { AuthField, AuthNotice, AuthShell, authLinkClass } from './AuthShell';
import { ArrowLeft, Loader2, Eye, EyeOff } from 'lucide-react';
import { authApi } from '../../api/auth.api';
import { validatePassword } from '../../lib/validations';

export function ForgotPasswordPage() {
  const navigate = useNavigate();
  const [searchParams] = useSearchParams();
  const urlEmail = searchParams.get('email') || '';
  const urlCode = searchParams.get('code') || searchParams.get('token') || '';

  const [email, setEmail] = useState(urlEmail);
  const [resetCode, setResetCode] = useState(urlCode);
  const [newPassword, setNewPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [step, setStep] = useState<1 | 2 | 3>(urlEmail && urlCode ? 2 : 1); // Auto-jump to Step 2 if link contains email & code
  const [loading, setLoading] = useState(false);
  const [errorMsg, setErrorMsg] = useState<string | null>(null);

  // Step 1: Request Password Reset Code
  const handleRequestCode = async (e: React.FormEvent) => {
    e.preventDefault();
    setErrorMsg(null);
    setLoading(true);
    try {
      await authApi.forgotPassword(email.trim());
      setStep(2);
    } catch (err: any) {
      setErrorMsg(err.message || 'We could not send the code. Check the email address and try again.');
    } finally {
      setLoading(false);
    }
  };

  // Step 2: Reset Password with Code & New Password
  const handleResetPassword = async (e: React.FormEvent) => {
    e.preventDefault();
    setErrorMsg(null);
    if (!resetCode.trim()) {
      setErrorMsg('Enter the 6-digit code from the email.');
      return;
    }
    const passError = validatePassword(newPassword);
    if (passError) {
      setErrorMsg(passError);
      return;
    }

    setLoading(true);
    try {
      await authApi.resetPassword({
        email: email.trim(),
        token: resetCode.trim(),
        password: newPassword,
      });
      setStep(3);
    } catch (err: any) {
      setErrorMsg(err.message || 'That code is wrong or has expired. Ask for a new one and try again.');
    } finally {
      setLoading(false);
    }
  };

  return (
    <AuthShell
      title={step === 1 ? 'Reset your password' : step === 2 ? 'Choose a new password' : 'Password changed'}
      description={step === 1
        ? 'Enter the email you log in with. We will send you a 6-digit code.'
        : step === 2
          ? <>We sent a 6-digit code to <strong className="font-semibold text-ink">{email}</strong>.</>
          : <>The password for <strong className="font-semibold text-ink">{email}</strong> is updated.</>}
      footer={step === 3 ? undefined : (
        <Link to="/login" className={authLinkClass}>
          <ArrowLeft className="mr-1.5 h-4 w-4" aria-hidden="true" />
          Back to log in
        </Link>
      )}
    >
      {errorMsg && <AuthNotice tone="danger" testId="reset-notice">{errorMsg}</AuthNotice>}

      {step === 1 && (
        <form onSubmit={handleRequestCode} className="space-y-5" noValidate>
          <AuthField id="email" label="Email">
            {(describedBy) => (
              <Input
                id="email"
                type="email"
                autoComplete="email"
                value={email}
                onChange={(e) => setEmail(e.target.value)}
                placeholder="you@business.pk"
                aria-describedby={describedBy}
                required
              />
            )}
          </AuthField>
          <Button type="submit" disabled={loading} className="h-11 w-full gap-2">
            {loading && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />}
            <span>{loading ? 'Sending the code…' : 'Send reset code'}</span>
          </Button>
        </form>
      )}

      {step === 2 && (
        <form onSubmit={handleResetPassword} className="space-y-5" noValidate>
          <AuthField id="resetCode" label="6-digit code" help="Check your inbox and spam folder. The code is in the email we just sent.">
            {(describedBy) => (
              <Input
                id="resetCode"
                type="text"
                inputMode="numeric"
                autoComplete="one-time-code"
                value={resetCode}
                onChange={(e) => setResetCode(e.target.value)}
                placeholder="123456"
                className="text-center text-lg tracking-[0.3em] tabular-nums"
                maxLength={6}
                aria-describedby={describedBy}
                required
              />
            )}
          </AuthField>

          <AuthField id="newPassword" label="New password" help="At least 8 characters, with a capital letter, a number and a symbol.">
            {(describedBy) => (
              <div className="relative">
                <Input
                  id="newPassword"
                  type={showPassword ? 'text' : 'password'}
                  autoComplete="new-password"
                  value={newPassword}
                  onChange={(e) => setNewPassword(e.target.value)}
                  placeholder="At least 8 characters"
                  className="pr-11"
                  aria-describedby={describedBy}
                  required
                />
                <button
                  type="button"
                  onClick={() => setShowPassword(!showPassword)}
                  className="absolute inset-y-0 right-0 flex w-11 items-center justify-center rounded-r-lg text-ink-subtle hover:text-ink focus-visible:outline-none focus-visible:text-accent"
                  aria-label={showPassword ? 'Hide password' : 'Show password'}
                  aria-pressed={showPassword}
                >
                  {showPassword ? <EyeOff className="h-4 w-4" aria-hidden="true" /> : <Eye className="h-4 w-4" aria-hidden="true" />}
                </button>
              </div>
            )}
          </AuthField>

          <Button type="submit" disabled={loading} className="h-11 w-full gap-2">
            {loading && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />}
            <span>{loading ? 'Saving…' : 'Save new password'}</span>
          </Button>
          <Button type="button" variant="ghost" onClick={() => setStep(1)} className="h-11 w-full">
            Use a different email
          </Button>
        </form>
      )}

      {step === 3 && (
        <div className="space-y-5">
          <AuthNotice tone="success" testId="reset-done">You can now log in with your new password.</AuthNotice>
          <Button onClick={() => navigate('/login')} className="h-11 w-full">
            Go to log in
          </Button>
        </div>
      )}
    </AuthShell>
  );
}
