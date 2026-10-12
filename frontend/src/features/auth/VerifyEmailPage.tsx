import { useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { CheckCircle2, AlertCircle, Mail, Loader2, ArrowLeft } from 'lucide-react';
import { Card } from '../../components/ui/card';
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
      setResendMsg('Please enter your email address.');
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
      setResendMsg(err.message || 'Failed to resend verification email.');
    }
  };

  return (
    <div className="min-h-screen bg-grid-pattern flex items-center justify-center p-4 sm:p-6 text-brand-slate">
      <main className="w-full max-w-[460px] flex flex-col items-center">
        <Card className="w-full p-7 sm:p-9 relative overflow-hidden border-brand-border shadow-modal rounded-2xl text-center space-y-6">
          <div className="absolute top-0 left-0 right-0 h-1 bg-gradient-to-r from-emerald-500 via-brand-primary to-teal-500" />

          {/* Brand Header */}
          <div className="flex flex-col items-center">
            <Link to="/" className="inline-block mb-3 hover:opacity-90 transition-opacity">
              <img
                src="/brand/logo.png"
                alt="OrderPilot"
                className="h-10 w-auto object-contain"
              />
            </Link>
          </div>

          {/* 1. READY TO CONFIRM */}
          {state === 'ready' && (
            <div className="space-y-4">
              <div className="w-16 h-16 rounded-full bg-blue-50 border border-blue-200 text-blue-600 flex items-center justify-center mx-auto">
                <Mail className="w-8 h-8" />
              </div>
              <div className="space-y-1.5">
                <h1 className="text-xl font-bold text-brand-navy">Confirm Email Verification</h1>
                <p className="text-xs text-brand-muted leading-relaxed">
                  Click the button below to confirm your email address and verify ownership of your OrderPilot account.
                </p>
              </div>
              <Button
                onClick={handleVerify}
                variant="navy"
                className="w-full h-11 text-sm font-semibold"
              >
                Verify Email Address
              </Button>
            </div>
          )}

          {/* 2. VERIFYING SPINNER */}
          {state === 'verifying' && (
            <div className="space-y-4 py-4">
              <div className="w-16 h-16 rounded-full bg-blue-50 border border-blue-200 text-blue-600 flex items-center justify-center mx-auto">
                <Loader2 className="w-8 h-8 animate-spin" />
              </div>
              <div className="space-y-1.5">
                <h1 className="text-xl font-bold text-brand-navy">Verifying Your Email</h1>
                <p className="text-xs text-brand-muted">
                  Please wait while we validate your verification token...
                </p>
              </div>
            </div>
          )}

          {/* 3. SUCCESS */}
          {state === 'success' && (
            <div className="space-y-4">
              <div className="w-16 h-16 rounded-full bg-emerald-50 border border-emerald-200 text-emerald-600 flex items-center justify-center mx-auto">
                <CheckCircle2 className="w-8 h-8" />
              </div>
              <div className="space-y-2">
                <h1 className="text-xl font-bold text-brand-navy">Email Verified Successfully!</h1>
                <p className="text-xs text-brand-muted leading-relaxed">
                  Your email address has been verified. Please note that restaurant account access also requires <strong className="text-brand-navy">SuperAdmin approval</strong>. You will be able to log in once your account is approved.
                </p>
              </div>
              <Button
                onClick={() => navigate('/login')}
                variant="navy"
                className="w-full h-11 text-sm font-semibold"
              >
                Proceed to Login
              </Button>
            </div>
          )}

          {/* 4. ALREADY VERIFIED */}
          {state === 'already_verified' && (
            <div className="space-y-4">
              <div className="w-16 h-16 rounded-full bg-emerald-50 border border-emerald-200 text-emerald-600 flex items-center justify-center mx-auto">
                <CheckCircle2 className="w-8 h-8" />
              </div>
              <div className="space-y-2">
                <h1 className="text-xl font-bold text-brand-navy">Already Verified</h1>
                <p className="text-xs text-brand-muted leading-relaxed">
                  This email address has already been verified. You may proceed to log in to your account.
                </p>
              </div>
              <Button
                onClick={() => navigate('/login')}
                variant="navy"
                className="w-full h-11 text-sm font-semibold"
              >
                Go to Login
              </Button>
            </div>
          )}

          {/* 5. EXPIRED */}
          {state === 'expired' && (
            <div className="space-y-4">
              <div className="w-16 h-16 rounded-full bg-amber-50 border border-amber-200 text-amber-600 flex items-center justify-center mx-auto">
                <AlertCircle className="w-8 h-8" />
              </div>
              <div className="space-y-2">
                <h1 className="text-xl font-bold text-brand-navy">Verification Link Expired</h1>
                <p className="text-xs text-brand-muted leading-relaxed">
                  Verification links expire after 60 minutes for your security. Enter your email below to receive a new link.
                </p>
              </div>
              <form onSubmit={handleResend} className="space-y-3 pt-2 text-left">
                <Input
                  type="email"
                  placeholder="your.email@business.pk"
                  value={resendEmail}
                  onChange={(e) => setResendEmail(e.target.value)}
                  className="w-full text-xs"
                />
                <Button
                  type="submit"
                  disabled={resendStatus === 'sending'}
                  variant="navy"
                  className="w-full h-10 text-xs font-semibold"
                >
                  {resendStatus === 'sending' ? 'Sending...' : 'Resend Verification Email'}
                </Button>
                {resendMsg && (
                  <p className={`text-xs text-center ${resendStatus === 'sent' ? 'text-emerald-700' : 'text-red-600'}`}>
                    {resendMsg}
                  </p>
                )}
              </form>
            </div>
          )}

          {/* 6. GENERAL ERROR */}
          {state === 'error' && (
            <div className="space-y-4">
              <div className="w-16 h-16 rounded-full bg-red-50 border border-red-200 text-red-600 flex items-center justify-center mx-auto">
                <AlertCircle className="w-8 h-8" />
              </div>
              <div className="space-y-2">
                <h1 className="text-xl font-bold text-brand-navy">Verification Failed</h1>
                <p className="text-xs text-red-600 leading-relaxed font-medium">
                  {errorMessage || 'Invalid or corrupted verification link.'}
                </p>
              </div>
              <form onSubmit={handleResend} className="space-y-3 pt-2 text-left">
                <label className="block text-xs font-semibold text-brand-slate">
                  Request a new verification link:
                </label>
                <Input
                  type="email"
                  placeholder="your.email@business.pk"
                  value={resendEmail}
                  onChange={(e) => setResendEmail(e.target.value)}
                  className="w-full text-xs"
                />
                <Button
                  type="submit"
                  disabled={resendStatus === 'sending'}
                  variant="navy"
                  className="w-full h-10 text-xs font-semibold"
                >
                  {resendStatus === 'sending' ? 'Sending...' : 'Send New Link'}
                </Button>
                {resendMsg && (
                  <p className={`text-xs text-center ${resendStatus === 'sent' ? 'text-emerald-700' : 'text-red-600'}`}>
                    {resendMsg}
                  </p>
                )}
              </form>
            </div>
          )}

          {/* Bottom Back Link */}
          <div className="pt-2 border-t border-slate-100">
            <Link
              to="/login"
              className="inline-flex items-center gap-1.5 text-xs font-semibold text-brand-primary hover:text-brand-primary-hover transition-colors"
            >
              <ArrowLeft className="w-3.5 h-3.5" />
              <span>Back to Login</span>
            </Link>
          </div>
        </Card>
      </main>
    </div>
  );
}
