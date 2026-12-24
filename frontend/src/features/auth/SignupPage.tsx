import { useState, useMemo, useEffect, useRef, type FormEvent, type ReactNode } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { Loader2, Eye, EyeOff, ArrowLeft, ArrowRight, Pencil, User, Mail, Lock, KeyRound, Store, Building2, MapPin, Phone, Home, type LucideIcon } from 'lucide-react';
import { signupSchema, SignupFormData, normalizePakistaniPhone } from '../../lib/validations';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { AuthField, AuthNotice, AuthShell, authLinkClass } from './AuthShell';
import { authApi } from '../../api/auth.api';
import { useWorkspaceStore } from '../../store/workspace.store';
import { SignupPlanStep } from './SignupPlanStep';
import { useMonthlyOnboarding } from './useMonthlyOnboarding';
import { SignupProgress, SignupStepInfo } from './SignupSteps';
import { BrandLogo } from '../../components/shared/BrandLogo';

// ─── Password Strength Helpers ────────────────────────────────────────────────

const PASSWORD_CRITERIA = [
  { id: 'length',    short: '8 or more characters', test: (p: string) => p.length >= 8 },
  { id: 'uppercase', short: 'a capital letter',     test: (p: string) => /[A-Z]/.test(p) },
  { id: 'lowercase', short: 'a small letter',       test: (p: string) => /[a-z]/.test(p) },
  { id: 'number',    short: 'a number',             test: (p: string) => /[0-9]/.test(p) },
  { id: 'special',   short: 'a symbol (!@#…)',      test: (p: string) => /[^A-Za-z0-9]/.test(p) },
];

// Inputs with a small icon on their left: a little taller, the text moved past the icon.
const ICON_CLASS = 'pointer-events-none absolute left-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-ink-subtle';
const ICON_INPUT = 'h-12 pl-10 sm:h-12';

function WithIcon({ icon: Icon, children }: { icon: LucideIcon; children: ReactNode }) {
  return (
    <div className="relative">
      <Icon className={ICON_CLASS} aria-hidden="true" />
      {children}
    </div>
  );
}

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

// ─── Steps ────────────────────────────────────────────────────────────────────

const LAST_STEP = 3;

/** Where each field the server can refuse is asked, so a refused sign-up opens the step that holds the field. */
const FIELD_STEP: Record<string, number> = {
  name: 1, email: 1, password: 1,
  phone: 2, business_name: 2, address: 2, city: 2, area: 2,
};

const PAKISTAN_CITIES = [
  'Karachi', 'Lahore', 'Islamabad', 'Rawalpindi', 'Faisalabad', 'Multan', 'Hyderabad', 'Peshawar', 'Quetta', 'Sialkot',
  'Gujranwala', 'Sukkur', 'Larkana', 'Bahawalpur', 'Sargodha', 'Sahiwal', 'Abbottabad', 'Mardan', 'Nawabshah', 'Mirpur Khas',
];

/** What is kept while the owner moves between steps or reloads the page. Never the password. */
export const SIGNUP_DRAFT_KEY = 'orderpilot_signup_draft_v2';

interface Draft {
  businessName: string;
  address: string;
  city: string;
  area: string;
  name: string;
  email: string;
  phone: string;
}

const EMPTY_DRAFT: Draft = { businessName: '', address: '', city: '', area: '', name: '', email: '', phone: '' };

function readDraft(): Draft {
  try {
    const raw = typeof window !== 'undefined' ? window.sessionStorage.getItem(SIGNUP_DRAFT_KEY) : null;
    if (!raw) return EMPTY_DRAFT;
    const parsed = JSON.parse(raw);
    const out = { ...EMPTY_DRAFT };
    if (parsed && typeof parsed === 'object') {
      (Object.keys(EMPTY_DRAFT) as Array<keyof Draft>).forEach((k) => {
        if (typeof parsed[k] === 'string') out[k] = parsed[k].slice(0, 500);
      });
    }
    return out;
  } catch {
    return EMPTY_DRAFT;
  }
}

type Availability = { available: boolean; message?: string };

export function SignupPage() {
  const navigate = useNavigate();
  const [apiError, setApiError] = useState<string | null>(null);
  const [showPassword, setShowPassword] = useState(false);
  const [confirmPassword, setConfirmPassword] = useState('');
  const [confirmError, setConfirmError] = useState<string | null>(null);
  const initial = useMemo(readDraft, []);

  const [step, setStep] = useState(1);
  const [furthest, setFurthest] = useState(1);
  const [checking, setChecking] = useState(false);
  const headingRef = useRef<HTMLHeadingElement>(null);
  const firstRender = useRef(true);
  // The server's answer per value, so going back and forth does not ask again for the same email or number.
  const checked = useRef<{ email: Map<string, Availability>; phone: Map<string, Availability> }>({ email: new Map(), phone: new Map() });

  // Step 2: the restaurant
  const [businessNameInput, setBusinessNameInput] = useState(initial.businessName);
  const [businessNameError, setBusinessNameError] = useState<string | null>(null);
  const [address, setAddress] = useState(initial.address);
  const [addressError, setAddressError] = useState<string | null>(null);
  const [city, setCity] = useState(initial.city);
  const [area, setArea] = useState(initial.area);
  // Business type fixed as 'restaurant' by default
  const businessTypeInput = 'restaurant';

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
    setError,
    trigger,
    getValues,
    formState: { errors, isSubmitting },
  } = useForm<SignupFormData>({
    resolver: zodResolver(signupSchema),
    defaultValues: {
      name: currentUser?.name || initial.name,
      email: currentUser?.email || initial.email,
      phone: currentUser?.phone ? currentUser.phone.replace(/^\+92\s?/, '') : initial.phone,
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
  const watchedName = watch('name');
  const watchedEmail = watch('email');
  const watchedPhone = watch('phone');
  const { score, passed } = usePasswordStrength(passwordValue);
  const strengthMeta = STRENGTH_META[score];

  // Keep the draft (never the password) so a reload or a slip of Back does not lose what was typed.
  useEffect(() => {
    if (isPendingSubmitted) return;
    const draft: Draft = { businessName: businessNameInput, address, city, area, name: watchedName || '', email: watchedEmail || '', phone: watchedPhone || '' };
    try {
      window.sessionStorage.setItem(SIGNUP_DRAFT_KEY, JSON.stringify(draft));
    } catch {
      // Storage full or blocked: the form still works, only the draft is not kept.
    }
  }, [businessNameInput, address, city, area, watchedName, watchedEmail, watchedPhone, isPendingSubmitted]);

  // A new step: its heading takes the focus (screen readers hear where they are) and the page goes back to the top.
  useEffect(() => {
    if (firstRender.current) {
      firstRender.current = false;
      return;
    }
    headingRef.current?.focus();
    if (typeof window !== 'undefined' && typeof window.scrollTo === 'function') {
      try { window.scrollTo({ top: 0, behavior: 'smooth' }); } catch { /* not supported */ }
    }
  }, [step]);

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

  const validateConfirm = (val: string): string | null => {
    if (!val) return 'Type the password again.';
    if (val !== getValues('password')) return 'The passwords do not match.';
    return null;
  };

  const focusField = (id: string) => {
    window.setTimeout(() => (document.getElementById(id) as HTMLElement | null)?.focus(), 0);
  };

  /**
   * Asks the server whether the email or number is already registered. A failed check (offline, too many tries) lets the owner go on:
   * the sign-up itself checks again and opens this step if it is refused.
   */
  const isAvailable = async (field: 'email' | 'phone', value: string): Promise<Availability> => {
    const key = value.trim().toLowerCase();
    const known = checked.current[field].get(key);
    if (known) return known;
    try {
      setChecking(true);
      const res = await authApi.checkSignupAvailability({ [field]: value.trim() });
      const answer = res?.[field];
      if (answer && typeof answer.available === 'boolean') {
        checked.current[field].set(key, answer);
        return answer;
      }
    } catch {
      // fall through: not known
    } finally {
      setChecking(false);
    }
    return { available: true };
  };

  /** Checks one step; shows every problem in it at once and focuses the first. */
  const checkStep = async (n: number, withServer = true): Promise<boolean> => {
    if (n === 1) {
      const ok = await trigger(['name', 'email', 'password']);
      const confirmProblem = validateConfirm(confirmPassword);
      setConfirmError(confirmProblem);
      if (!ok || confirmProblem) {
        const values = getValues();
        const first = !signupSchema.shape.name.safeParse(values.name).success ? 'name'
          : !signupSchema.shape.email.safeParse(values.email).success ? 'email'
          : !signupSchema.shape.password.safeParse(values.password).success ? 'password' : 'confirmPassword';
        focusField(first);
        return false;
      }
      if (withServer) {
        const email = await isAvailable('email', getValues('email'));
        if (!email.available) {
          setError('email', { type: 'server', message: email.message || 'This email address is already registered.' });
          focusField('email');
          return false;
        }
      }
      return true;
    }
    if (n === 2) {
      const bizErr = validateBusinessName(businessNameInput);
      const addrErr = validateAddress(address);
      setBusinessNameError(bizErr);
      setAddressError(addrErr);
      const phoneOk = await trigger('phone');
      if (bizErr) focusField('businessName');
      else if (!phoneOk) focusField('phone');
      else if (addrErr) focusField('address');
      if (bizErr || addrErr || !phoneOk) return false;
      if (withServer) {
        const phone = await isAvailable('phone', normalizePakistaniPhone(getValues('phone')) ?? getValues('phone'));
        if (!phone.available) {
          setError('phone', { type: 'server', message: phone.message || 'This WhatsApp number is already registered.' });
          focusField('phone');
          return false;
        }
      }
      return true;
    }
    return true;
  };

  const openStep = (n: number) => {
    setApiError(null);
    setStep(n);
  };

  const goNext = async () => {
    setApiError(null);
    if (checking || !(await checkStep(step))) return;
    const next = Math.min(LAST_STEP, step + 1);
    setFurthest((f) => Math.max(f, next));
    setStep(next);
  };

  const onSubmit = async (data: SignupFormData) => {
    setApiError(null);
    // Every step again (without asking the server: the sign-up checks): a field changed on an earlier step is caught on its own step.
    for (let n = 1; n < LAST_STEP; n++) {
      if (!(await checkStep(n, false))) {
        setStep(n);
        return;
      }
    }
    const finalBizName = businessNameInput.trim();
    const finalAddress = address.trim();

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
        setStep(2);
        return;
      }

      // Opening hours, cuisine, prep time and delivery / pickup / dine-in are set in Settings after approval (the server starts
      // the account with default hours and reminds the owner). Every account starts a free trial after approval.
      const result = await authApi.signup({
        name: data.name.trim(),
        email: data.email.trim(),
        password: data.password,
        phone: cleanPhone,
        business_name: finalBizName,
        business_type: businessTypeInput,
        address: finalAddress,
        city: city.trim() || undefined,
        ...(area.trim() ? { area: area.trim() } : {}),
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

      try { window.sessionStorage.removeItem(SIGNUP_DRAFT_KEY); } catch { /* ignore */ }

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

      // Everything the old first-run screen asked (name, city, area, WhatsApp) is asked here already.
      navigate('/dashboard');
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
      // A refused field (email already registered, number in use...): open its step and show the message next to it.
      const details = err?.details && typeof err.details === 'object' ? (err.details as Record<string, unknown>) : null;
      const fields = details ? Object.keys(details).filter((k) => FIELD_STEP[k] !== undefined) : [];
      if (fields.length > 0) {
        const message = (k: string) => {
          const v = details![k];
          return Array.isArray(v) && typeof v[0] === 'string' ? v[0] : String(err.message || 'Check this field.');
        };
        fields.forEach((k) => {
          if (k === 'name' || k === 'email' || k === 'phone' || k === 'password') setError(k, { type: 'server', message: message(k) });
          if (k === 'business_name') setBusinessNameError(message(k));
          if (k === 'address') setAddressError(message(k));
        });
        setStep(Math.min(...fields.map((k) => FIELD_STEP[k])));
        setApiError(err.message || 'Check the highlighted field and try again.');
        return;
      }
      setApiError(err.message || 'Registration failed. Please check your details and try again.');
    }
  };

  // The last step's button checks everything; a problem in an earlier step opens that step.
  const onInvalid = (formErrors: Partial<Record<keyof SignupFormData, unknown>>) => {
    setBusinessNameError(validateBusinessName(businessNameInput));
    setAddressError(validateAddress(address));
    if (formErrors.name || formErrors.email || formErrors.password) setStep(1);
    else if (formErrors.phone) setStep(2);
  };

  const onFormSubmit = (e: FormEvent<HTMLFormElement>) => {
    if (step < LAST_STEP) {
      e.preventDefault();
      void goNext();
      return;
    }
    void handleSubmit(onSubmit, onInvalid)(e);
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
              <li data-testid="signup-next-setup">After you log in, the checklist on your dashboard shows what to set up next.</li>
            </ol>
          </section>

          <Button onClick={() => navigate('/login')} className="h-11 w-full">
            Go to log in
          </Button>
        </div>
      </AuthShell>
    );
  }

  const STEPS: SignupStepInfo[] = [
    { title: 'Your account', short: 'Account' },
    { title: 'Your restaurant', short: 'Restaurant' },
    { title: onboarding.enabled ? 'Plan and confirm' : 'Check and confirm', short: onboarding.enabled ? 'Plan' : 'Confirm' },
  ];

  const summary: Array<{ step: number; label: string; rows: Array<[string, string]> }> = [
    { step: 1, label: 'Your account', rows: [['Name', watchedName || ''], ['Email', watchedEmail || '']] },
    {
      step: 2,
      label: 'Your restaurant',
      rows: [
        ['Restaurant', businessNameInput.trim()],
        ['WhatsApp', (() => { const p = normalizePakistaniPhone(String(watchedPhone || '')); return p ? `+92 ${p.slice(3, 6)} ${p.slice(6)}` : ''; })()],
        ['Address', [address.trim(), area.trim(), city.trim()].filter(Boolean).join(', ')],
      ],
    },
  ];

  const stepHidden = (n: number) => step !== n;
  const continueLabel = checking ? 'Checking…' : 'Continue';

  return (
    <div className="min-h-screen bg-counter px-4 py-8 text-ink sm:py-12">
      <main className="mx-auto w-full max-w-[680px]">
        <header className="text-center">
          <Link to="/" className="inline-flex min-h-[44px] items-center rounded-lg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-offset-2" aria-label="OrderPilot home">
            <BrandLogo className="mx-auto h-12 w-auto sm:h-14" />
          </Link>
          <h1 id="auth-title" className="mt-4 text-2xl font-semibold text-ink sm:text-3xl">Start your free trial</h1>
          <SignupProgress steps={STEPS} current={step} furthest={furthest} onOpen={openStep} />
        </header>

        <section className="mt-6 rounded-xl border border-line border-t-4 border-t-accent bg-paper p-6 shadow-sm sm:p-8" aria-labelledby="signup-step-title">
          {/* The step name is already shown above the card; this heading is only for screen readers and keyboard focus. */}
          <h2 id="signup-step-title" ref={headingRef} tabIndex={-1} className="sr-only" data-testid="signup-step-title">
            {STEPS[step - 1].title}
          </h2>

          {apiError && <AuthNotice tone="danger" testId="signup-notice">{apiError}</AuthNotice>}

          <form onSubmit={onFormSubmit} className="space-y-6" noValidate>
            {/* Step 1: the login */}
            <fieldset className="space-y-5 [&>legend+*]:!mt-0" hidden={stepHidden(1)} data-testid="signup-step-1">
              <legend className="sr-only">Your account</legend>

              <AuthField id="name" label="Your full name" required error={errors.name?.message}>
                {(describedBy, invalid) => (
                  <WithIcon icon={User}>
                    <Input id="name" type="text" autoComplete="name" placeholder="Ali Raza" className={ICON_INPUT} aria-describedby={describedBy} aria-invalid={invalid || undefined} {...register('name')} />
                  </WithIcon>
                )}
              </AuthField>

              <AuthField id="email" label="Email" required error={errors.email?.message}>
                {(describedBy, invalid) => (
                  <WithIcon icon={Mail}>
                    <Input id="email" type="email" inputMode="email" autoComplete="email" placeholder="hello@urbanbites.pk" className={ICON_INPUT} aria-describedby={describedBy} aria-invalid={invalid || undefined} {...register('email')} />
                  </WithIcon>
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
                      setConfirmPassword(newPass);
                      setConfirmError(null);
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
                    <Lock className={ICON_CLASS} aria-hidden="true" />
                    <Input
                      id="password"
                      type={showPassword ? 'text' : 'password'}
                      autoComplete="new-password"
                      placeholder="At least 8 characters"
                      className={`${ICON_INPUT} pr-11`}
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
                  {/* Only what is still missing, in one line; nothing once the password meets every rule. */}
                  {passed.length < PASSWORD_CRITERIA.length && (
                    <p className="text-sm text-ink-muted" data-testid="password-missing">
                      Still needed: {PASSWORD_CRITERIA.filter((c) => !passed.includes(c.id)).map((c) => c.short).join(', ')}
                    </p>
                  )}
                </div>
              )}

              <AuthField id="confirmPassword" label="Confirm password" required error={confirmError}>
                {(describedBy, invalid) => (
                  <WithIcon icon={KeyRound}>
                  <Input
                    id="confirmPassword"
                    type={showPassword ? 'text' : 'password'}
                    autoComplete="new-password"
                    placeholder="Type the password again"
                    className={ICON_INPUT}
                    value={confirmPassword}
                    onChange={(e) => {
                      setConfirmPassword(e.target.value);
                      if (confirmError) setConfirmError(validateConfirm(e.target.value));
                    }}
                    aria-describedby={describedBy}
                    aria-invalid={invalid || undefined}
                    required
                  />
                  </WithIcon>
                )}
              </AuthField>
            </fieldset>

            {/* Step 2: the restaurant */}
            <fieldset className="space-y-5 [&>legend+*]:!mt-0" hidden={stepHidden(2)} data-testid="signup-step-2">
              <legend className="sr-only">Your restaurant</legend>

              <AuthField id="businessName" label="Restaurant name" required error={businessNameError}>
                {(describedBy, invalid) => (
                  <WithIcon icon={Store}>
                    <Input
                      id="businessName"
                      type="text"
                      autoComplete="organization"
                      placeholder="Urban Bites Hyderabad"
                      className={ICON_INPUT}
                      value={businessNameInput}
                      onChange={(e) => handleBusinessNameChange(e.target.value)}
                      aria-describedby={describedBy}
                      aria-invalid={invalid || undefined}
                      required
                    />
                  </WithIcon>
                )}
              </AuthField>

              <div className="grid gap-5 sm:grid-cols-2">
                <AuthField id="city" label="City">
                  {(describedBy) => (
                    <WithIcon icon={Building2}>
                      <Input id="city" type="text" list="signup-cities" autoComplete="address-level2" placeholder="Hyderabad" className={ICON_INPUT} value={city} onChange={(e) => setCity(e.target.value)} aria-describedby={describedBy} />
                      <datalist id="signup-cities">
                        {PAKISTAN_CITIES.map((c) => <option key={c} value={c} />)}
                      </datalist>
                    </WithIcon>
                  )}
                </AuthField>
                <AuthField id="area" label="Area">
                  {(describedBy) => (
                    <WithIcon icon={MapPin}>
                      <Input id="area" type="text" autoComplete="address-level3" placeholder="Latifabad Unit 7" className={ICON_INPUT} value={area} onChange={(e) => setArea(e.target.value)} aria-describedby={describedBy} />
                    </WithIcon>
                  )}
                </AuthField>
              </div>

              <AuthField
                id="phone"
                label="WhatsApp number"
                required
                error={errors.phone?.message}
              >
                {(describedBy, invalid) => (
                  <div className="relative flex items-center">
                    <Phone className={ICON_CLASS} aria-hidden="true" />
                    <span className="pointer-events-none absolute left-10 select-none text-base text-ink-muted sm:text-sm" aria-hidden="true">+92</span>
                    <Input
                      id="phone"
                      type="tel"
                      inputMode="tel"
                      autoComplete="tel-national"
                      className={`${ICON_INPUT} !pl-[4.5rem]`}
                      placeholder="312 3456789"
                      aria-describedby={describedBy}
                      aria-invalid={invalid || undefined}
                      {...register('phone')}
                    />
                  </div>
                )}
              </AuthField>

              <AuthField id="address" label="Full address" required error={addressError}>
                {(describedBy, invalid) => (
                  <WithIcon icon={Home}>
                    <Input
                      id="address"
                      type="text"
                      autoComplete="street-address"
                      placeholder="House 12, Latifabad Unit 7, Hyderabad"
                      className={ICON_INPUT}
                      value={address}
                      onChange={(e) => handleAddressChange(e.target.value)}
                      aria-describedby={describedBy}
                      aria-invalid={invalid || undefined}
                      required
                    />
                  </WithIcon>
                )}
              </AuthField>
            </fieldset>

            {/* Step 3: plan, a check of everything, and the terms */}
            <div className="space-y-6" hidden={stepHidden(3)} data-testid="signup-step-3">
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

              <section aria-label="Your details" className="grid divide-y divide-line rounded-xl border border-line bg-counter/40 sm:grid-cols-2 sm:divide-x sm:divide-y-0" data-testid="signup-summary">
                {summary.map((block) => (
                  <dl key={block.step} className="min-w-0 space-y-1 p-4">
                    <div className="flex items-center justify-between gap-2">
                      <dt className="text-sm font-semibold text-ink">{block.label}</dt>
                      <button type="button" onClick={() => openStep(block.step)} aria-label={`Edit ${block.label.toLowerCase()}`} className={authLinkClass + ' inline-flex min-h-[32px] items-center gap-1 text-sm'}>
                        <Pencil className="h-3.5 w-3.5" aria-hidden="true" />
                        Edit
                      </button>
                    </div>
                    {block.rows.filter(([, v]) => v).map(([k, v]) => (
                      <dd key={k} className="min-w-0 break-words text-sm text-ink">
                        <span className="sr-only">{k}: </span>{v}
                      </dd>
                    ))}
                  </dl>
                ))}
              </section>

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
            </div>

            {/* Back on the left, Continue on the right; the last step starts the trial */}
            <div className="flex flex-col-reverse gap-3 border-t border-line pt-6 sm:flex-row sm:items-center sm:justify-between">
              {step > 1 ? (
                <Button type="button" variant="outline" onClick={() => openStep(step - 1)} disabled={isSubmitting || checking} className="h-11 gap-1.5">
                  <ArrowLeft className="h-4 w-4" aria-hidden="true" />
                  Back
                </Button>
              ) : (
                <p className="text-center text-sm text-ink-muted sm:text-left">
                  Already have an account? <Link to="/login" className={authLinkClass}>Log in</Link>
                </p>
              )}
              {step < LAST_STEP ? (
                <Button type="submit" disabled={checking} className="h-11 gap-1.5 sm:min-w-[160px]" data-testid="signup-continue">
                  {checking && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />}
                  {continueLabel}
                  {!checking && <ArrowRight className="h-4 w-4" aria-hidden="true" />}
                </Button>
              ) : (
                <Button type="submit" disabled={isSubmitting} className="h-11 gap-2 sm:min-w-[200px]">
                  {isSubmitting && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />}
                  <span>{isSubmitting ? 'Sending your request…' : 'Start free trial'}</span>
                </Button>
              )}
            </div>
            {step === LAST_STEP && !onboarding.enabled && (
              <p className="-mt-2 text-center text-sm text-ink-muted sm:text-right">No payment needed. The trial starts when your account is approved.</p>
            )}
          </form>
        </section>

        {step > 1 && (
          <p className="mt-5 text-center text-sm text-ink-muted">
            Already have an account? <Link to="/login" className={authLinkClass}>Log in</Link>
          </p>
        )}
      </main>
    </div>
  );
}
