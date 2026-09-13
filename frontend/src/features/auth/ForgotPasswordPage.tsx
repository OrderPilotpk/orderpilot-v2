import { useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Card } from '../../components/ui/card';
import { ArrowLeft, CheckCircle2, AlertCircle, Loader2, KeyRound, Eye, EyeOff } from 'lucide-react';
import { authApi } from '../../api/auth.api';

export function ForgotPasswordPage() {
  const navigate = useNavigate();
  const [email, setEmail] = useState('');
  const [resetCode, setResetCode] = useState('');
  const [newPassword, setNewPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [step, setStep] = useState<1 | 2 | 3>(1); // 1: Email Request, 2: Code & New Password, 3: Success
  const [loading, setLoading] = useState(false);
  const [errorMsg, setErrorMsg] = useState<string | null>(null);
  const [devResetCodeHint, setDevResetCodeHint] = useState<string | null>(null);

  // Step 1: Request Password Reset Code
  const handleRequestCode = async (e: React.FormEvent) => {
    e.preventDefault();
    setErrorMsg(null);
    setLoading(true);
    try {
      const res = await authApi.forgotPassword(email.trim());
      if (res.reset_code) {
        setDevResetCodeHint(res.reset_code);
      }
      setStep(2);
    } catch (err: any) {
      setErrorMsg(err.message || 'Failed to send reset link. Please check your email.');
    } finally {
      setLoading(false);
    }
  };

  // Step 2: Reset Password with Code & New Password
  const handleResetPassword = async (e: React.FormEvent) => {
    e.preventDefault();
    setErrorMsg(null);
    if (!resetCode.trim()) {
      setErrorMsg('Please enter the 6-digit reset code.');
      return;
    }
    if (newPassword.length < 8) {
      setErrorMsg('Password must be at least 8 characters long.');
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
      setErrorMsg(err.message || 'Invalid or expired reset code. Please try again.');
    } finally {
      setLoading(false);
    }
  };

  return (
    <div className="min-h-screen bg-grid-pattern flex items-center justify-center p-4 sm:p-6 text-brand-slate">
      <main className="w-full max-w-[440px] flex flex-col items-center">
        <Card className="w-full p-7 sm:p-9 relative overflow-hidden border-brand-border shadow-modal rounded-2xl">
          <div className="absolute top-0 left-0 right-0 h-1 bg-gradient-to-r from-emerald-500 via-brand-primary to-teal-500" />

          <header className="flex flex-col items-center text-center mb-6">
            <Link to="/" className="inline-block mb-3 hover:opacity-90 transition-opacity">
              <img
                src="/brand/logo.png"
                alt="OrderPilot"
                className="h-12 w-auto object-contain"
              />
            </Link>
            <h1 className="text-xl sm:text-2xl font-bold tracking-tight text-brand-navy mb-1.5">
              {step === 1 ? 'Forgot Password' : step === 2 ? 'Reset Password' : 'Password Reset Complete'}
            </h1>
            <p className="text-sm text-brand-muted">
              {step === 1
                ? 'Enter your business email to receive a password reset code'
                : step === 2
                ? `Enter the reset code sent to ${email}`
                : 'Your password has been updated successfully'}
            </p>
          </header>

          {errorMsg && (
            <div className="p-3 mb-4 rounded-xl bg-red-50 border border-red-200 text-xs text-red-700 font-medium flex items-center gap-2">
              <AlertCircle className="w-4 h-4 text-red-600 shrink-0" />
              <span>{errorMsg}</span>
            </div>
          )}

          {/* STEP 1: Email Request */}
          {step === 1 && (
            <form onSubmit={handleRequestCode} className="space-y-4">
              <div className="space-y-1.5 text-left">
                <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate" htmlFor="email">
                  Business Email
                </label>
                <Input
                  id="email"
                  type="email"
                  value={email}
                  onChange={(e) => setEmail(e.target.value)}
                  placeholder="you@business.pk"
                  required
                />
              </div>

              <div className="pt-2">
                <Button
                  type="submit"
                  variant="navy"
                  disabled={loading}
                  className="w-full h-11 text-sm font-semibold flex items-center justify-center gap-2"
                >
                  {loading && <Loader2 className="w-4 h-4 animate-spin" />}
                  <span>{loading ? 'Sending Code...' : 'Send Reset Code'}</span>
                </Button>
              </div>

              <div className="pt-2 text-center">
                <Link
                  to="/login"
                  className="inline-flex items-center text-xs font-semibold text-brand-muted hover:text-brand-navy transition-colors"
                >
                  <ArrowLeft className="w-3.5 h-3.5 mr-1" />
                  Back to Log in
                </Link>
              </div>
            </form>
          )}

          {/* STEP 2: Code & New Password */}
          {step === 2 && (
            <form onSubmit={handleResetPassword} className="space-y-4">
              {devResetCodeHint && (
                <div className="p-3 rounded-xl bg-emerald-50 border border-emerald-200 text-xs text-emerald-800 font-medium flex items-center gap-2">
                  <KeyRound className="w-4 h-4 text-emerald-600 shrink-0" />
                  <span>Reset Code: <strong className="font-mono text-sm tracking-wider">{devResetCodeHint}</strong></span>
                </div>
              )}

              <div className="space-y-1.5 text-left">
                <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate" htmlFor="resetCode">
                  6-Digit Reset Code
                </label>
                <Input
                  id="resetCode"
                  type="text"
                  value={resetCode}
                  onChange={(e) => setResetCode(e.target.value)}
                  placeholder="e.g. 123456"
                  className="font-mono tracking-widest text-center text-base"
                  maxLength={6}
                  required
                />
              </div>

              <div className="space-y-1.5 text-left">
                <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate" htmlFor="newPassword">
                  New Password
                </label>
                <div className="relative flex items-center">
                  <Input
                    id="newPassword"
                    type={showPassword ? 'text' : 'password'}
                    value={newPassword}
                    onChange={(e) => setNewPassword(e.target.value)}
                    placeholder="At least 8 characters"
                    className="pr-10"
                    required
                  />
                  <button
                    type="button"
                    onClick={() => setShowPassword(!showPassword)}
                    className="absolute right-3 text-brand-muted hover:text-brand-navy transition-colors"
                  >
                    {showPassword ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                  </button>
                </div>
              </div>

              <div className="pt-2">
                <Button
                  type="submit"
                  variant="navy"
                  disabled={loading}
                  className="w-full h-11 text-sm font-semibold flex items-center justify-center gap-2"
                >
                  {loading && <Loader2 className="w-4 h-4 animate-spin" />}
                  <span>{loading ? 'Resetting Password...' : 'Update Password & Log In'}</span>
                </Button>
              </div>

              <div className="pt-2 text-center">
                <button
                  type="button"
                  onClick={() => setStep(1)}
                  className="inline-flex items-center text-xs font-semibold text-brand-muted hover:text-brand-navy transition-colors"
                >
                  <ArrowLeft className="w-3.5 h-3.5 mr-1" />
                  Use a different email
                </button>
              </div>
            </form>
          )}

          {/* STEP 3: Success Screen */}
          {step === 3 && (
            <div className="text-center py-4 space-y-4">
              <div className="w-14 h-14 rounded-full bg-status-success-bg text-status-success flex items-center justify-center mx-auto shadow-sm">
                <CheckCircle2 className="w-8 h-8 text-status-success-text" />
              </div>
              <div>
                <h3 className="text-base font-bold text-brand-navy">All Set!</h3>
                <p className="text-xs text-brand-muted mt-1">
                  Your password for <strong className="text-brand-slate">{email}</strong> has been updated securely.
                </p>
              </div>
              <Button
                variant="navy"
                onClick={() => navigate('/login')}
                className="w-full h-11 text-sm font-semibold mt-4"
              >
                Log In to Workspace
              </Button>
            </div>
          )}
        </Card>
      </main>
    </div>
  );
}
