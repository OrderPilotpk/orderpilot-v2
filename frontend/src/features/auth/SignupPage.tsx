import { useState, useMemo, useEffect } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { AlertCircle, Loader2, Eye, EyeOff, Check, X } from 'lucide-react';
import { signupSchema, SignupFormData } from '../../lib/validations';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Card } from '../../components/ui/card';
import { authApi } from '../../api/auth.api';
import { useWorkspaceStore } from '../../store/workspace.store';

// ─── Password Strength Helpers ────────────────────────────────────────────────

const PASSWORD_CRITERIA = [
  { id: 'length',    label: 'At least 8 characters',        test: (p: string) => p.length >= 8 },
  { id: 'uppercase', label: 'One uppercase letter (A-Z)',    test: (p: string) => /[A-Z]/.test(p) },
  { id: 'number',    label: 'One number (0-9)',              test: (p: string) => /[0-9]/.test(p) },
  { id: 'special',   label: 'One special character (!@#…)',  test: (p: string) => /[^A-Za-z0-9]/.test(p) },
];

type StrengthLevel = 0 | 1 | 2 | 3 | 4;

const STRENGTH_META: Record<StrengthLevel, { label: string; color: string; barColor: string }> = {
  0: { label: '',          color: 'text-brand-muted',   barColor: 'bg-brand-border' },
  1: { label: 'Weak',      color: 'text-red-500',       barColor: 'bg-red-500'      },
  2: { label: 'Fair',      color: 'text-amber-500',     barColor: 'bg-amber-400'    },
  3: { label: 'Good',      color: 'text-emerald-500',   barColor: 'bg-emerald-400'  },
  4: { label: 'Strong 🔒', color: 'text-emerald-600',   barColor: 'bg-emerald-500'  },
};

function usePasswordStrength(password: string) {
  return useMemo(() => {
    if (!password) return { score: 0 as StrengthLevel, passed: [] };
    const passed = PASSWORD_CRITERIA.filter(c => c.test(password)).map(c => c.id);
    return { score: passed.length as StrengthLevel, passed };
  }, [password]);
}

export function SignupPage() {
  const navigate = useNavigate();
  const [apiError, setApiError] = useState<string | null>(null);
  const [showPassword, setShowPassword] = useState(false);
  const { currentUser, setUser, setWorkspace } = useWorkspaceStore();

  const {
    register,
    handleSubmit,
    watch,
    setValue,
    formState: { errors, isSubmitting },
  } = useForm<SignupFormData>({
    resolver: zodResolver(signupSchema),
    defaultValues: {
      name: currentUser?.name || '',
      email: currentUser?.email || '',
      phone: currentUser?.phone ? currentUser.phone.replace(/^\+92\s?/, '') : '',
      password: '',
      agreeTerms: true,
    },
  });

  useEffect(() => {
    if (currentUser?.name) setValue('name', currentUser.name);
    if (currentUser?.email) setValue('email', currentUser.email);
    if (currentUser?.phone) {
      setValue('phone', currentUser.phone.replace(/^\+92\s?/, ''));
    }
  }, [currentUser, setValue]);

  const passwordValue = watch('password', '');
  const { score, passed } = usePasswordStrength(passwordValue);
  const strengthMeta = STRENGTH_META[score];

  const onSubmit = async (data: SignupFormData) => {
    setApiError(null);
    try {
      let cleanPhone: string | undefined = undefined;
      if (data.phone) {
        let digits = data.phone.replace(/[^0-9]/g, '');
        if (digits.startsWith('92')) digits = digits.substring(2);
        if (digits.startsWith('0')) digits = digits.substring(1);
        cleanPhone = digits ? `+92${digits}` : undefined;
      }

      if (authApi.isAuthenticated()) {
        const updated = await authApi.updateProfile({
          name: data.name.trim(),
          phone: cleanPhone,
        });
        setUser({ name: updated.name, phone: updated.phone });
        navigate('/onboarding');
        return;
      }

      const result = await authApi.signup({
        name: data.name.trim(),
        email: data.email.trim(),
        password: data.password,
        phone: cleanPhone,
        business_name: `${data.name.trim()}'s Business`,
        business_type: 'restaurant',
      });

      setUser(result.user);
      if (result.business) {
        setWorkspace({
          id: result.business.id,
          name: result.business.name,
          vertical: result.business.type,
          currency: result.business.currency,
        });
      }

      navigate('/onboarding');
    } catch (err: any) {
      setApiError(err.message || 'Registration failed. Please check your details and try again.');
    }
  };

  return (
    <div className="min-h-screen bg-grid-pattern flex items-center justify-center p-4 sm:p-6 text-brand-slate">
      <main className="w-full max-w-[460px] flex flex-col items-center">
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
            <h1 className="text-xl sm:text-2xl font-bold tracking-tight text-brand-navy mb-1">
              Start your OrderPilot account
            </h1>
            <p className="text-sm text-brand-muted">
              Automate orders & WhatsApp communications in minutes
            </p>
          </header>

          {apiError && (
            <div className="p-3 mb-4 rounded-xl bg-red-50 border border-red-200 text-xs text-red-700 font-medium flex items-center gap-2">
              <AlertCircle className="w-4 h-4 text-red-600 shrink-0" />
              <span>{apiError}</span>
            </div>
          )}

          <form onSubmit={handleSubmit(onSubmit)} className="space-y-3.5">
            <div className="space-y-1 text-left">
              <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate" htmlFor="name">
                Your Full Name
              </label>
              <Input
                id="name"
                type="text"
                placeholder="Ali Raza"
                {...register('name')}
              />
              {errors.name && (
                <p className="text-xs text-status-danger">{errors.name.message}</p>
              )}
            </div>

            <div className="space-y-1 text-left">
              <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate" htmlFor="email">
                Business Email
              </label>
              <Input
                id="email"
                type="email"
                placeholder="ali@business.pk"
                {...register('email')}
              />
              {errors.email && (
                <p className="text-xs text-status-danger">{errors.email.message}</p>
              )}
            </div>

            <div className="space-y-1 text-left">
              <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate" htmlFor="phone">
                WhatsApp Phone Number
              </label>
              <div className="relative flex items-center">
                <span className="absolute left-3.5 text-sm font-semibold text-brand-muted pointer-events-none select-none">
                  +92
                </span>
                <Input
                  id="phone"
                  type="tel"
                  className="pl-14"
                  placeholder="300 1234567"
                  {...register('phone')}
                />
              </div>
              {errors.phone && (
                <p className="text-xs text-status-danger">{errors.phone.message}</p>
              )}
            </div>

            <div className="space-y-1 text-left">
              <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate" htmlFor="password">
                Create Password
              </label>
              <div className="relative flex items-center">
                <Input
                  id="password"
                  type={showPassword ? 'text' : 'password'}
                  placeholder="At least 8 characters"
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

              {/* ── Password Strength Meter ─────────────────────────── */}
              {passwordValue.length > 0 && (
                <div className="mt-2 space-y-2">
                  {/* Segmented bar */}
                  <div className="flex items-center gap-1.5">
                    {[1, 2, 3, 4].map((seg) => (
                      <div
                        key={seg}
                        className={[
                          'h-1.5 flex-1 rounded-full transition-all duration-300',
                          score >= seg ? strengthMeta.barColor : 'bg-brand-border',
                        ].join(' ')}
                      />
                    ))}
                    <span className={`text-xs font-semibold ml-1 min-w-[48px] text-right transition-colors duration-200 ${strengthMeta.color}`}>
                      {strengthMeta.label}
                    </span>
                  </div>

                  {/* Criteria checklist */}
                  <ul className="grid grid-cols-2 gap-x-3 gap-y-1">
                    {PASSWORD_CRITERIA.map((c) => {
                      const ok = passed.includes(c.id);
                      return (
                        <li key={c.id} className={`flex items-center gap-1.5 text-[11px] font-medium transition-colors duration-200 ${ok ? 'text-emerald-600' : 'text-brand-muted'}`}>
                          {ok
                            ? <Check className="w-3 h-3 shrink-0 text-emerald-500" />
                            : <X    className="w-3 h-3 shrink-0 text-brand-border" />}
                          {c.label}
                        </li>
                      );
                    })}
                  </ul>
                </div>
              )}

              {errors.password && (
                <p className="text-xs text-status-danger">{errors.password.message}</p>
              )}
            </div>

            <div className="flex items-start pt-1">
              <input
                id="terms"
                type="checkbox"
                {...register('agreeTerms')}
                className="mt-0.5 h-4 w-4 rounded border-brand-border text-brand-primary focus:ring-brand-primary/20 mr-2"
              />
              <label htmlFor="terms" className="text-xs text-brand-muted leading-tight cursor-pointer select-none">
                I agree to the OrderPilot Terms of Service and Privacy Policy.
              </label>
            </div>
            {errors.agreeTerms && (
              <p className="text-xs text-status-danger">{errors.agreeTerms.message}</p>
            )}

            <div className="pt-2">
              <Button
                type="submit"
                variant="navy"
                disabled={isSubmitting}
                className="w-full h-11 text-sm font-semibold flex items-center justify-center gap-2"
              >
                {isSubmitting && <Loader2 className="w-4 h-4 animate-spin" />}
                <span>{isSubmitting ? 'Creating account...' : 'Continue to Onboarding'}</span>
              </Button>
            </div>
          </form>

          <div className="mt-5 pt-4 border-t border-brand-border text-center">
            <p className="text-xs text-brand-muted">
              Already have an account?{' '}
              <Link to="/login" className="font-semibold text-brand-primary hover:underline ml-1">
                Log in
              </Link>
            </p>
          </div>
        </Card>
      </main>
    </div>
  );
}
