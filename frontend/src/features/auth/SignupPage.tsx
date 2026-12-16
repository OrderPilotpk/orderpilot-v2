import { useState, useMemo, useEffect } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { Loader2, Eye, EyeOff, Check, X } from 'lucide-react';
import { signupSchema, SignupFormData, normalizePakistaniPhone } from '../../lib/validations';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { AuthField, AuthNotice, AuthShell, authLinkClass } from './AuthShell';
import { authApi } from '../../api/auth.api';
import { useWorkspaceStore } from '../../store/workspace.store';
import { SignupPlanStep } from './SignupPlanStep';
import { useMonthlyOnboarding } from './useMonthlyOnboarding';

// ─── Password Strength Helpers ────────────────────────────────────────────────

const PASSWORD_CRITERIA = [
  { id: 'length',    label: 'At least 8 characters',        test: (p: string) => p.length >= 8 },
  { id: 'uppercase', label: 'One uppercase letter (A-Z)',    test: (p: string) => /[A-Z]/.test(p) },
  { id: 'lowercase', label: 'One lowercase letter (a-z)',    test: (p: string) => /[a-z]/.test(p) },
  { id: 'number',    label: 'One number (0-9)',              test: (p: string) => /[0-9]/.test(p) },
  { id: 'special',   label: 'One special character (!@#…)',  test: (p: string) => /[^A-Za-z0-9]/.test(p) },
];

type StrengthLevel = 0 | 1 | 2 | 3 | 4 | 5;

const STRENGTH_META: Record<StrengthLevel, { label: string; color: string; barColor: string }> = {
  0: { label: '',       color: 'text-ink-muted', barColor: 'bg-line' },
  1: { label: 'Weak',   color: 'text-danger',    barColor: 'bg-danger' },
  2: { label: 'Weak',   color: 'text-danger',    barColor: 'bg-danger' },
  3: { label: 'Fair',   color: 'text-warning',   barColor: 'bg-warning' },
  4: { label: 'Good',   color: 'text-success',   barColor: 'bg-success' },
  5: { label: 'Strong', color: 'text-success',   barColor: 'bg-success' },
};

function usePasswordStrength(password: string) {
  return useMemo(() => {
    if (!password) return { score: 0 as StrengthLevel, passed: [] };
    const passed = PASSWORD_CRITERIA.filter(c => c.test(password)).map(c => c.id);
    return { score: passed.length as StrengthLevel, passed };
  }, [password]);
}

function generateCryptoPassword(length = 16): string {
  const uppercase = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
  const lowercase = 'abcdefghijkmnopqrstuvwxyz';
  const numbers = '23456789';
  const symbols = '!@#$%^&*()_+-=';
  const allChars = uppercase + lowercase + numbers + symbols;

  const array = new Uint8Array(length);
  window.crypto.getRandomValues(array);

  const res: string[] = [
    uppercase[array[0] % uppercase.length],
    lowercase[array[1] % lowercase.length],
    numbers[array[2] % numbers.length],
    symbols[array[3] % symbols.length],
  ];

  for (let i = 4; i < length; i++) {
    res.push(allChars[array[i] % allChars.length]);
  }

  const shuffleArray = new Uint8Array(length);
  window.crypto.getRandomValues(shuffleArray);
  for (let i = length - 1; i > 0; i--) {
    const j = shuffleArray[i] % (i + 1);
    [res[i], res[j]] = [res[j], res[i]];
  }

  return res.join('');
}

export function SignupPage() {
  const navigate = useNavigate();
  const [apiError, setApiError] = useState<string | null>(null);
  const [showPassword, setShowPassword] = useState(false);

  // Step 1: Business Information Fields (Matching exact design)
  const [businessNameInput, setBusinessNameInput] = useState('');
  const [businessNameError, setBusinessNameError] = useState<string | null>(null);
  const [address, setAddress] = useState('');
  const [addressError, setAddressError] = useState<string | null>(null);
  // Business type fixed as 'restaurant' by default
  const businessTypeInput = 'restaurant';

  const [city, setCity] = useState('');

  // Monthly onboarding (only while the backend reports the control on; otherwise none of this renders or is sent).
  const onboarding = useMonthlyOnboarding();
  // A pricing card on the marketing site links here with ?plan=<slug>: that plan starts selected. The consent box is never pre-ticked, and an
  // unknown or withdrawn slug simply selects nothing (the plan is matched against the live published list before anything is sent).
  const [planSlug, setPlanSlug] = useState<string | null>(() => {
    if (typeof window === 'undefined') return null;
    const wanted = new URLSearchParams(window.location.search).get('plan');
    return wanted && /^[a-z0-9][a-z0-9-]{0,80}$/.test(wanted) ? wanted : null;
  });
  // ?model=payg preselects pay-as-you-go (only when the backend lists it, and only when no plan was named).
  const [paygWanted, setPaygWanted] = useState<boolean>(() => {
    if (typeof window === 'undefined') return false;
    const q = new URLSearchParams(window.location.search);
    return q.get('model') === 'payg' && !q.get('plan');
  });
  const paygSelected = paygWanted && onboarding.payg !== null;
  const [planConsent, setPlanConsent] = useState(false);
  const [planNotice, setPlanNotice] = useState<string | null>(null);

  const [isPendingSubmitted, setIsPendingSubmitted] = useState(false);
  const [submittedBizName, setSubmittedBizName] = useState('');
  const [submittedEmail, setSubmittedEmail] = useState('');
  const [resendStatus, setResendStatus] = useState<'idle' | 'sending' | 'sent' | 'error'>('idle');
  const [resendMsg, setResendMsg] = useState('');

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
      agreeTerms: false as unknown as true,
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

  const validateBusinessName = (val: string): string | null => {
    const trimmed = val.trim();
    if (!trimmed) {
      return 'Add your business name.';
    }
    if (trimmed.length > 255) {
      return 'Keep the business name under 255 characters.';
    }
    return null;
  };

  const handleBusinessNameChange = (val: string) => {
    setBusinessNameInput(val);
    if (businessNameError) {
      setBusinessNameError(validateBusinessName(val));
    }
  };

  const validateAddress = (val: string): string | null => {
    const trimmed = val.trim();
    if (!trimmed) {
      return 'Add your business address.';
    }
    if (trimmed.length > 500) {
      return 'Keep the address under 500 characters.';
    }
    return null;
  };

  const handleAddressChange = (val: string) => {
    setAddress(val);
    if (addressError) {
      setAddressError(validateAddress(val));
    }
  };

  const onSubmit = async (data: SignupFormData) => {
    setApiError(null);
    const finalBizName = businessNameInput.trim();
    const finalAddress = address.trim();
    const bizErr = validateBusinessName(finalBizName);
    const addrErr = validateAddress(finalAddress);
    if (bizErr || addrErr) {
      setBusinessNameError(bizErr);
      setAddressError(addrErr);
      return;
    }

    const chosenPayg = onboarding.enabled && paygSelected ? onboarding.payg : null;
    const chosenPlan = onboarding.enabled && !chosenPayg ? onboarding.plans.find((p) => p.slug === planSlug) ?? null : null;
    if (onboarding.enabled && ((!chosenPlan && !chosenPayg) || !planConsent)) {
      setPlanNotice(!chosenPlan && !chosenPayg ? 'Choose a plan to continue.' : chosenPayg ? 'Accept the pay-as-you-go terms to continue.' : 'Accept the plan and its price to continue.');
      return;
    }
    setPlanNotice(null);

    try {
      const cleanPhone = normalizePakistaniPhone(data.phone);
      if (!cleanPhone) {
        return;
      }

      // Opening hours, cuisine, prep time, delivery / takeaway / dine-in, timezone and currency are set in Settings
      // after sign-up (the server starts the account with default hours). Every account starts a free trial after approval.
      const result = await authApi.signup({
        name: data.name.trim(),
        email: data.email.trim(),
        password: data.password,
        phone: cleanPhone,
        business_name: finalBizName,
        business_type: businessTypeInput,
        address: finalAddress,
        city: city.trim() || undefined,
        ...(chosenPlan ? {
          plan_slug: chosenPlan.slug,
          plan_version: chosenPlan.version,
          price_minor: chosenPlan.price.amount_minor,
          currency: chosenPlan.price.currency,
          pricing_consent: true,
          pricing_terms_version: onboarding.termsVersion ?? undefined,
        } : {}),
        ...(chosenPayg ? {
          commercial_model: 'payg' as const,
          payg_terms_version: chosenPayg.terms_version,
          pricing_consent: true,
          pricing_terms_version: onboarding.termsVersion ?? undefined,
        } : {}),
      });

      if (result.approval_pending) {
        setSubmittedBizName(finalBizName);
        setSubmittedEmail(data.email.trim());
        setIsPendingSubmitted(true);
        return;
      }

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
      if ((chosenPlan || chosenPayg) && (err?.code === 'PLAN_TERMS_CHANGED' || err?.code === 'PRICING_TERMS_CHANGED' || err?.code === 'PLAN_NOT_AVAILABLE' || err?.code === 'PAYG_TERMS_CHANGED' || err?.code === 'PAYG_NOT_AVAILABLE')) {
        // The price, version or wording changed (or the plan was withdrawn) since it was shown: show the current plans and ask again.
        setPlanConsent(false);
        if (err.code === 'PLAN_NOT_AVAILABLE') setPlanSlug(null);
        if (err.code === 'PAYG_NOT_AVAILABLE') setPaygWanted(false);
        await onboarding.refresh();
        setPlanNotice(err.code === 'PLAN_NOT_AVAILABLE' || err.code === 'PAYG_NOT_AVAILABLE'
          ? 'That option is no longer available. Choose one of the options shown.'
          : 'The price or terms of this plan changed. Check the current price below and accept it again.');
        return;
      }
      setApiError(err.message || 'Registration failed. Please check your details and try again.');
    }
  };

  // One press of the button shows every problem at once (the business fields are checked outside the schema).
  const onInvalid = () => {
    setBusinessNameError(validateBusinessName(businessNameInput));
    setAddressError(validateAddress(address));
  };

  if (isPendingSubmitted) {
    return (
      <AuthShell
        title="Registration received"
        description={<>We have your request for <strong className="font-semibold text-ink">{submittedBizName}</strong>. It is waiting for approval by the OrderPilot team.</>}
        width="wide"
      >
        <div className="space-y-5">
          <section className="rounded-lg border border-line p-4" aria-labelledby="verify-heading">
            <h2 id="verify-heading" className="text-base font-semibold text-ink">Verify your email</h2>
            <p className="mt-1 text-base text-ink-muted">
              We sent a verification link to <strong className="font-semibold text-ink">{submittedEmail}</strong>. You need it to log in once your restaurant is approved.
            </p>
            <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
              <button
                type="button"
                disabled={resendStatus === 'sending'}
                onClick={async () => {
                  try {
                    setResendStatus('sending');
                    await authApi.resendVerificationEmail(submittedEmail);
                    setResendStatus('sent');
                    setResendMsg('Sent again. Check your inbox.');
                  } catch (err: any) {
                    setResendStatus('error');
                    setResendMsg(err.message || 'We could not resend the email. Try again in a minute.');
                  }
                }}
                className={authLinkClass + ' disabled:opacity-50'}
              >
                {resendStatus === 'sending' ? 'Sending…' : 'Resend verification email'}
              </button>
              {resendMsg && <span className={resendStatus === 'sent' ? 'text-success' : 'text-danger'}>{resendMsg}</span>}
            </div>
          </section>

          <section aria-labelledby="next-heading">
            <h2 id="next-heading" className="text-base font-semibold text-ink">What happens next</h2>
            <ol className="mt-2 list-decimal space-y-1.5 pl-5 text-base text-ink-muted">
              <li>Open the link in the email to verify your address.</li>
              <li>The OrderPilot team reviews your restaurant.</li>
              <li>Your free trial starts as soon as your account is approved. No payment is needed to set up.</li>
            </ol>
          </section>

          <Button onClick={() => navigate('/login')} className="h-11 w-full">
            Go to log in
          </Button>
        </div>
      </AuthShell>
    );
  }

  return (
    <AuthShell
      title="Start your free trial"
      description="Tell us about your restaurant. We use it to set up your WhatsApp assistant."
      width="wide"
      footer={<p>Already have an account? <Link to="/login" className={authLinkClass}>Log in</Link></p>}
    >
      {apiError && <AuthNotice tone="danger" testId="signup-notice">{apiError}</AuthNotice>}

      <form onSubmit={handleSubmit(onSubmit, onInvalid)} className="space-y-6" noValidate>
        <fieldset className="space-y-5">
          <legend className="text-base font-semibold text-ink">Your restaurant</legend>

          <AuthField id="businessName" label="Business name" required error={businessNameError}>
            {(describedBy, invalid) => (
              <Input
                id="businessName"
                type="text"
                autoComplete="organization"
                placeholder="Urban Bites Hyderabad"
                value={businessNameInput}
                onChange={(e) => handleBusinessNameChange(e.target.value)}
                aria-describedby={describedBy}
                aria-invalid={invalid || undefined}
                required
              />
            )}
          </AuthField>

          <AuthField
            id="phone"
            label="WhatsApp number for orders"
            required
            help="Customers message this number to order. Your assistant answers on it."
            error={errors.phone?.message}
          >
            {(describedBy, invalid) => (
              <div className="relative flex items-center">
                <span className="pointer-events-none absolute left-3.5 select-none text-base text-ink-muted" aria-hidden="true">+92</span>
                <Input
                  id="phone"
                  type="tel"
                  inputMode="tel"
                  autoComplete="tel-national"
                  className="pl-14"
                  placeholder="312 3456789"
                  aria-describedby={describedBy}
                  aria-invalid={invalid || undefined}
                  {...register('phone')}
                />
              </div>
            )}
          </AuthField>

          <AuthField id="address" label="Business address" required error={addressError}>
            {(describedBy, invalid) => (
              <Input
                id="address"
                type="text"
                autoComplete="street-address"
                placeholder="House 12, Latifabad Unit 7, Hyderabad"
                value={address}
                onChange={(e) => handleAddressChange(e.target.value)}
                aria-describedby={describedBy}
                aria-invalid={invalid || undefined}
                required
              />
            )}
          </AuthField>

          <AuthField id="city" label="City">
            {(describedBy) => (
              <Input id="city" type="text" autoComplete="address-level2" placeholder="Hyderabad" value={city} onChange={(e) => setCity(e.target.value)} aria-describedby={describedBy} />
            )}
          </AuthField>
        </fieldset>

        <fieldset className="space-y-5 border-t border-line pt-6">
          <legend className="sr-only">Your login</legend>
          <h2 className="text-base font-semibold text-ink" aria-hidden="true">Your login</h2>

          <AuthField id="name" label="Your full name" required error={errors.name?.message}>
            {(describedBy, invalid) => (
              <Input id="name" type="text" autoComplete="name" placeholder="Ali Raza" aria-describedby={describedBy} aria-invalid={invalid || undefined} {...register('name')} />
            )}
          </AuthField>

          <AuthField id="email" label="Email" help="You log in with this email." error={errors.email?.message}>
            {(describedBy, invalid) => (
              <Input id="email" type="email" autoComplete="email" placeholder="hello@urbanbites.pk" aria-describedby={describedBy} aria-invalid={invalid || undefined} {...register('email')} />
            )}
          </AuthField>

          <AuthField
            id="password"
            label="Password"
            required
            error={errors.password?.message}
            aside={(
              <button
                type="button"
                onClick={() => {
                  const newPass = generateCryptoPassword(16);
                  setValue('password', newPass, { shouldValidate: true, shouldDirty: true });
                  setShowPassword(true);
                }}
                className={authLinkClass + ' text-sm'}
              >
                Suggest a password
              </button>
            )}
          >
            {(describedBy, invalid) => (
              <div className="relative">
                <Input
                  id="password"
                  type={showPassword ? 'text' : 'password'}
                  autoComplete="new-password"
                  placeholder="At least 8 characters"
                  className="pr-11"
                  aria-describedby={[describedBy, passwordValue.length > 0 ? 'password-strength' : null].filter(Boolean).join(' ') || undefined}
                  aria-invalid={invalid || undefined}
                  {...register('password')}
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

          {passwordValue.length > 0 && (
            <div id="password-strength" className="space-y-2" aria-live="polite">
              <div className="flex items-center gap-1.5">
                {[1, 2, 3, 4].map((seg) => (
                  <div key={seg} className={`h-1.5 flex-1 rounded-full ${score >= seg ? strengthMeta.barColor : 'bg-line'}`} aria-hidden="true" />
                ))}
                <span className={`ml-1 min-w-[52px] text-right text-sm font-medium ${strengthMeta.color}`}>{strengthMeta.label}</span>
              </div>
              <ul className="grid grid-cols-1 gap-y-1 sm:grid-cols-2 sm:gap-x-3">
                {PASSWORD_CRITERIA.map((c) => {
                  const ok = passed.includes(c.id);
                  return (
                    <li key={c.id} className={`flex items-center gap-1.5 text-sm ${ok ? 'text-success' : 'text-ink-muted'}`}>
                      {ok ? <Check className="h-4 w-4 shrink-0" aria-hidden="true" /> : <X className="h-4 w-4 shrink-0 text-ink-subtle" aria-hidden="true" />}
                      <span>{c.label}<span className="sr-only">{ok ? ' (done)' : ' (not yet)'}</span></span>
                    </li>
                  );
                })}
              </ul>
            </div>
          )}
        </fieldset>

        {onboarding.enabled && (
          <SignupPlanStep
            plans={onboarding.plans}
            selectedSlug={planSlug}
            onSelect={(slug) => { setPlanSlug(slug); setPaygWanted(false); setPlanConsent(false); setPlanNotice(null); }}
            payg={onboarding.payg}
            paygSelected={paygSelected}
            onSelectPayg={() => { setPaygWanted(true); setPlanSlug(null); setPlanConsent(false); setPlanNotice(null); }}
            consent={planConsent}
            onConsent={(accepted) => { setPlanConsent(accepted); setPlanNotice(null); }}
            notice={planNotice}
          />
        )}

        <div className="space-y-1.5">
          <div className="flex items-start gap-3">
            <input
              id="terms"
              type="checkbox"
              aria-describedby={errors.agreeTerms ? 'terms-error' : undefined}
              aria-invalid={errors.agreeTerms ? true : undefined}
              {...register('agreeTerms')}
              className="mt-0.5 h-5 w-5 shrink-0 rounded border-line-strong text-accent accent-accent focus-visible:ring-2 focus-visible:ring-accent"
            />
            <label htmlFor="terms" className="cursor-pointer select-none text-base text-ink">
              I agree to the OrderPilot{' '}
              <a href="https://www.orderpilot.pk/terms" target="_blank" rel="noopener noreferrer" className="font-medium text-accent underline-offset-2 hover:underline">Terms of Service</a>
              {' '}and{' '}
              <a href="https://www.orderpilot.pk/privacy" target="_blank" rel="noopener noreferrer" className="font-medium text-accent underline-offset-2 hover:underline">Privacy Policy</a>.
            </label>
          </div>
          {errors.agreeTerms && <p id="terms-error" className="text-sm text-danger">{errors.agreeTerms.message}</p>}
        </div>

        <div className="space-y-2">
          <Button type="submit" disabled={isSubmitting} className="h-11 w-full gap-2">
            {isSubmitting && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />}
            <span>{isSubmitting ? 'Sending your request…' : 'Start free trial'}</span>
          </Button>
          <p className="text-center text-sm text-ink-muted">No payment needed. The trial starts when your account is approved.</p>
        </div>
      </form>
    </AuthShell>
  );
}
