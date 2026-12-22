import { useState, useMemo, useEffect, useRef, type FormEvent } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { Loader2, Eye, EyeOff, Check, X, ArrowLeft, ArrowRight, Pencil } from 'lucide-react';
import { signupSchema, SignupFormData, normalizePakistaniPhone } from '../../lib/validations';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { AuthField, AuthNotice, AuthShell, authLinkClass } from './AuthShell';
import { authApi } from '../../api/auth.api';
import { useWorkspaceStore } from '../../store/workspace.store';
import { SignupPlanStep, paygTermsText } from './SignupPlanStep';
import { useMonthlyOnboarding } from './useMonthlyOnboarding';
import { ChoiceCard, SignupProgress, SignupStepInfo } from './SignupSteps';
import { formatPrice } from '../superadmin/finance/plans/planLogic';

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

// ─── Steps ────────────────────────────────────────────────────────────────────

const LAST_STEP = 4;

/** Where each field the server can refuse is asked, so a refused sign-up opens the step that holds the field. */
const FIELD_STEP: Record<string, number> = {
  name: 1, email: 1, password: 1,
  phone: 2, business_name: 2, address: 2, city: 2, area: 2,
  delivery: 3, takeaway: 3, dine_in: 3, cuisine: 3, prep_time: 3, hours: 3,
};

const PAKISTAN_CITIES = [
  'Karachi', 'Lahore', 'Islamabad', 'Rawalpindi', 'Faisalabad', 'Multan', 'Hyderabad', 'Peshawar', 'Quetta', 'Sialkot',
  'Gujranwala', 'Sukkur', 'Larkana', 'Bahawalpur', 'Sargodha', 'Sahiwal', 'Abbottabad', 'Mardan', 'Nawabshah', 'Mirpur Khas',
];

const CUISINES = ['Desi', 'Fast food', 'BBQ', 'Pizza', 'Chinese', 'Karahi', 'Biryani', 'Cafe', 'Bakery', 'Desserts', 'Seafood'];

const PREP_TIMES = [10, 15, 20, 30, 45];

export type MenuStart = 'photos' | 'csv' | 'manual' | 'later';

const MENU_STARTS: Array<{ value: MenuStart; title: string; detail: string }> = [
  { value: 'photos', title: 'From photos of my menu', detail: 'AI reads a menu card or pamphlet; you check it before saving (if your plan includes it).' },
  { value: 'csv', title: 'From a spreadsheet', detail: 'Upload a CSV file with names, categories and prices.' },
  { value: 'manual', title: 'I will type it in', detail: 'Add dishes one by one in Menu.' },
  { value: 'later', title: 'Decide later', detail: 'You can add the menu any time after approval.' },
];

const MENU_START_NEXT: Record<MenuStart, string> = {
  photos: 'Add your menu: open Menu, then More, then Import from photos.',
  csv: 'Add your menu: open Menu, then More, then Import from CSV.',
  manual: 'Add your menu: open Menu and press Add item.',
  later: 'Add your menu from the Menu page whenever you are ready.',
};

/** What is kept while the owner moves between steps or reloads the page. Never the password. */
export const SIGNUP_DRAFT_KEY = 'orderpilot_signup_draft_v1';

interface Draft {
  businessName: string;
  address: string;
  city: string;
  area: string;
  name: string;
  email: string;
  phone: string;
  delivery: boolean;
  takeaway: boolean;
  dineIn: boolean;
  cuisine: string;
  prepTime: number;
  hoursMode: 'default' | 'same';
  openTime: string;
  closeTime: string;
  menuStart: MenuStart;
}

const EMPTY_DRAFT: Draft = {
  businessName: '', address: '', city: '', area: '', name: '', email: '', phone: '',
  delivery: true, takeaway: true, dineIn: false, cuisine: '', prepTime: 20,
  hoursMode: 'default', openTime: '12:00', closeTime: '00:00', menuStart: 'later',
};

function readDraft(): Draft {
  try {
    const raw = typeof window !== 'undefined' ? window.sessionStorage.getItem(SIGNUP_DRAFT_KEY) : null;
    if (!raw) return EMPTY_DRAFT;
    const parsed = JSON.parse(raw);
    return { ...EMPTY_DRAFT, ...(parsed && typeof parsed === 'object' ? parsed : {}) };
  } catch {
    return EMPTY_DRAFT;
  }
}

/** "12:00" -> "12:00 PM": the time as owners say it. */
function clock(value: string): string {
  const [h, m] = value.split(':').map(Number);
  if (!Number.isFinite(h) || !Number.isFinite(m)) return value;
  const suffix = h >= 12 ? 'PM' : 'AM';
  const hour = h % 12 === 0 ? 12 : h % 12;
  return `${hour}:${String(m).padStart(2, '0')} ${suffix}`;
}

export function SignupPage() {
  const navigate = useNavigate();
  const [apiError, setApiError] = useState<string | null>(null);
  const [showPassword, setShowPassword] = useState(false);
  const initial = useMemo(readDraft, []);

  const [step, setStep] = useState(1);
  const [furthest, setFurthest] = useState(1);
  const headingRef = useRef<HTMLHeadingElement>(null);
  const firstRender = useRef(true);

  // Step 2: the restaurant
  const [businessNameInput, setBusinessNameInput] = useState(initial.businessName);
  const [businessNameError, setBusinessNameError] = useState<string | null>(null);
  const [address, setAddress] = useState(initial.address);
  const [addressError, setAddressError] = useState<string | null>(null);
  const [city, setCity] = useState(initial.city);
  const [area, setArea] = useState(initial.area);
  // Business type fixed as 'restaurant' by default
  const businessTypeInput = 'restaurant';

  // Step 3: how the restaurant serves
  const [delivery, setDelivery] = useState(initial.delivery);
  const [takeaway, setTakeaway] = useState(initial.takeaway);
  const [dineIn, setDineIn] = useState(initial.dineIn);
  const [serveError, setServeError] = useState<string | null>(null);
  const [cuisine, setCuisine] = useState(initial.cuisine);
  const [prepTime, setPrepTime] = useState(initial.prepTime);
  const [hoursMode, setHoursMode] = useState<Draft['hoursMode']>(initial.hoursMode);
  const [openTime, setOpenTime] = useState(initial.openTime);
  const [closeTime, setCloseTime] = useState(initial.closeTime);
  const [hoursError, setHoursError] = useState<string | null>(null);
  const [menuStart, setMenuStart] = useState<MenuStart>(initial.menuStart);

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
  const [submittedMenuStart, setSubmittedMenuStart] = useState<MenuStart>('later');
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
    const draft: Draft = {
      businessName: businessNameInput, address, city, area, name: watchedName || '', email: watchedEmail || '', phone: watchedPhone || '',
      delivery, takeaway, dineIn, cuisine, prepTime, hoursMode, openTime, closeTime, menuStart,
    };
    try {
      window.sessionStorage.setItem(SIGNUP_DRAFT_KEY, JSON.stringify(draft));
    } catch {
      // Storage full or blocked: the form still works, only the draft is not kept.
    }
  }, [businessNameInput, address, city, area, watchedName, watchedEmail, watchedPhone, delivery, takeaway, dineIn, cuisine, prepTime, hoursMode, openTime, closeTime, menuStart, isPendingSubmitted]);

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

  const validateServe = (): string | null => (!delivery && !takeaway && !dineIn ? 'Choose at least one way customers get their food.' : null);
  const validateHours = (): string | null => {
    if (hoursMode !== 'same') return null;
    if (!/^\d{2}:\d{2}$/.test(openTime) || !/^\d{2}:\d{2}$/.test(closeTime)) return 'Enter an opening and a closing time.';
    if (openTime === closeTime) return 'The opening and closing times cannot be the same.';
    return null;
  };

  const focusField = (id: string) => {
    window.setTimeout(() => (document.getElementById(id) as HTMLElement | null)?.focus(), 0);
  };

  /** Checks one step; shows every problem in it at once and focuses the first. */
  const checkStep = async (n: number): Promise<boolean> => {
    if (n === 1) {
      const ok = await trigger(['name', 'email', 'password']);
      if (!ok) {
        const values = getValues();
        const first = !signupSchema.shape.name.safeParse(values.name).success ? 'name' : !signupSchema.shape.email.safeParse(values.email).success ? 'email' : 'password';
        focusField(first);
      }
      return ok;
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
      return !bizErr && !addrErr && phoneOk;
    }
    if (n === 3) {
      const sErr = validateServe();
      const hErr = validateHours();
      setServeError(sErr);
      setHoursError(hErr);
      if (sErr) focusField('serve-delivery');
      else if (hErr) focusField('open-time');
      return !sErr && !hErr;
    }
    return true;
  };

  const openStep = (n: number) => {
    setApiError(null);
    setStep(n);
  };

  const goNext = async () => {
    setApiError(null);
    if (!(await checkStep(step))) return;
    const next = Math.min(LAST_STEP, step + 1);
    setFurthest((f) => Math.max(f, next));
    setStep(next);
  };

  const onSubmit = async (data: SignupFormData) => {
    setApiError(null);
    // Every step again: a field changed on an earlier step after it was checked is caught here, on its own step.
    for (let n = 1; n < LAST_STEP; n++) {
      if (!(await checkStep(n))) {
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

      // Hours: the same hours every day, or (left to Settings) the server's default week, flagged so the owner is reminded.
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
        ...(cuisine.trim() ? { cuisine: cuisine.trim() } : {}),
        prep_time: prepTime,
        delivery,
        takeaway,
        dine_in: dineIn,
        ...(hoursMode === 'same'
          ? { hours: Array.from({ length: 7 }, (_, day) => ({ day_of_week: day, open_time: openTime, close_time: closeTime, is_closed: false })) }
          : {}),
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
        setSubmittedMenuStart(menuStart);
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
          if (k === 'hours') setHoursError(message(k));
          if (k === 'delivery' || k === 'takeaway' || k === 'dine_in') setServeError(message(k));
        });
        const target = Math.min(...fields.map((k) => FIELD_STEP[k]));
        setStep(target);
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
              <li data-testid="signup-next-menu">{MENU_START_NEXT[submittedMenuStart]}</li>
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
    { title: 'Your account', hint: 'You log in with this email and password.' },
    { title: 'Your restaurant', hint: 'Your assistant uses these to answer customers.' },
    { title: 'How you serve', hint: 'You can change all of this later in Settings.' },
    { title: onboarding.enabled ? 'Plan and confirm' : 'Check and confirm', hint: 'Check your details, then start your free trial.' },
  ];

  const serveSummary = [delivery && 'Delivery', takeaway && 'Pickup', dineIn && 'Dine-in'].filter(Boolean).join(', ');
  const chosenPlanForSummary = onboarding.enabled && !paygSelected ? onboarding.plans.find((p) => p.slug === planSlug) ?? null : null;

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
    {
      step: 3,
      label: 'How you serve',
      rows: [
        ['Orders', serveSummary],
        ['Hours', hoursMode === 'same' ? `Every day, ${clock(openTime)} to ${clock(closeTime)}` : 'Set later (12:00 PM to 12:00 AM until then)'],
        ['Menu', MENU_STARTS.find((m) => m.value === menuStart)?.title ?? ''],
      ],
    },
  ];

  const stepHidden = (n: number) => step !== n;

  return (
    <AuthShell
      title="Start your free trial"
      description="Four short steps. No payment needed."
      width="form"
      footer={<p>Already have an account? <Link to="/login" className={authLinkClass}>Log in</Link></p>}
    >
      <SignupProgress steps={STEPS} current={step} furthest={furthest} onOpen={openStep} />

      <h2 ref={headingRef} tabIndex={-1} className="text-lg font-semibold text-ink focus:outline-none" data-testid="signup-step-title">
        {STEPS[step - 1].title}
      </h2>
      <p className="mb-5 mt-0.5 text-sm text-ink-muted">{STEPS[step - 1].hint}</p>

      {apiError && <AuthNotice tone="danger" testId="signup-notice">{apiError}</AuthNotice>}

      <form onSubmit={onFormSubmit} className="space-y-6" noValidate>
        {/* Step 1: the login */}
        <fieldset className="space-y-5" hidden={stepHidden(1)} data-testid="signup-step-1">
          <legend className="sr-only">Your account</legend>

          <AuthField id="name" label="Your full name" required error={errors.name?.message}>
            {(describedBy, invalid) => (
              <Input id="name" type="text" autoComplete="name" placeholder="Ali Raza" aria-describedby={describedBy} aria-invalid={invalid || undefined} {...register('name')} />
            )}
          </AuthField>

          <AuthField id="email" label="Email" required help="You log in with this email. We send a link to verify it." error={errors.email?.message}>
            {(describedBy, invalid) => (
              <Input id="email" type="email" inputMode="email" autoComplete="email" placeholder="hello@urbanbites.pk" aria-describedby={describedBy} aria-invalid={invalid || undefined} {...register('email')} />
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

        {/* Step 2: the restaurant */}
        <fieldset className="space-y-5" hidden={stepHidden(2)} data-testid="signup-step-2">
          <legend className="sr-only">Your restaurant</legend>

          <AuthField id="businessName" label="Restaurant name" required help="As customers know it. It is shown on your storefront and in WhatsApp replies." error={businessNameError}>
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

          <div className="grid gap-5 sm:grid-cols-2">
            <AuthField id="city" label="City">
              {(describedBy) => (
                <>
                  <Input id="city" type="text" list="signup-cities" autoComplete="address-level2" placeholder="Hyderabad" value={city} onChange={(e) => setCity(e.target.value)} aria-describedby={describedBy} />
                  <datalist id="signup-cities">
                    {PAKISTAN_CITIES.map((c) => <option key={c} value={c} />)}
                  </datalist>
                </>
              )}
            </AuthField>
            <AuthField id="area" label="Area">
              {(describedBy) => (
                <Input id="area" type="text" autoComplete="address-level3" placeholder="Latifabad Unit 7" value={area} onChange={(e) => setArea(e.target.value)} aria-describedby={describedBy} />
              )}
            </AuthField>
          </div>

          <AuthField id="address" label="Full address" required help="Riders and customers use it to find you." error={addressError}>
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
        </fieldset>

        {/* Step 3: how the restaurant serves */}
        <div className="space-y-6" hidden={stepHidden(3)} data-testid="signup-step-3">
          <fieldset className="space-y-2.5" aria-describedby={serveError ? 'serve-error' : undefined}>
            <legend className="mb-2 text-sm font-medium text-ink">How do customers get their food? <span className="text-ink-subtle">(choose all that apply)</span></legend>
            <div className="grid gap-2.5 sm:grid-cols-3">
              <ChoiceCard type="checkbox" name="serve" id="serve-delivery" checked={delivery} onChange={(v) => { setDelivery(v); setServeError(null); }} title="Delivery" detail="You deliver to them" testId="serve-delivery" />
              <ChoiceCard type="checkbox" name="serve" id="serve-takeaway" checked={takeaway} onChange={(v) => { setTakeaway(v); setServeError(null); }} title="Pickup" detail="They collect it" testId="serve-takeaway" />
              <ChoiceCard type="checkbox" name="serve" id="serve-dine-in" checked={dineIn} onChange={(v) => { setDineIn(v); setServeError(null); }} title="Dine-in" detail="They eat at your place" testId="serve-dine-in" />
            </div>
            {serveError && <p id="serve-error" className="text-sm text-danger">{serveError}</p>}
          </fieldset>

          <div className="space-y-5">
            <AuthField id="cuisine" label="Main cuisine" help="Optional. Helps the assistant describe you.">
              {(describedBy) => (
                <>
                  <Input id="cuisine" type="text" list="signup-cuisines" placeholder="Desi, Fast food..." value={cuisine} onChange={(e) => setCuisine(e.target.value)} aria-describedby={describedBy} maxLength={100} />
                  <datalist id="signup-cuisines">
                    {CUISINES.map((c) => <option key={c} value={c} />)}
                  </datalist>
                </>
              )}
            </AuthField>
            <fieldset>
              <legend className="mb-1.5 text-sm font-medium text-ink">Usual time to prepare an order</legend>
              <div className="grid grid-cols-5 gap-1.5">
                {PREP_TIMES.map((m) => (
                  <label
                    key={m}
                    className={`inline-flex min-h-[44px] cursor-pointer items-center justify-center whitespace-nowrap rounded-lg border px-1 text-sm font-medium tabular-nums transition-colors focus-within:ring-2 focus-within:ring-accent ${prepTime === m ? 'border-accent bg-accent-soft/50 text-ink' : 'border-line text-ink-muted hover:bg-counter'}`}
                  >
                    <input type="radio" name="prep" value={m} checked={prepTime === m} onChange={() => setPrepTime(m)} className="sr-only" />
                    {m} min
                  </label>
                ))}
              </div>
            </fieldset>
          </div>

          <fieldset className="space-y-2.5">
            <legend className="mb-2 text-sm font-medium text-ink">Opening hours</legend>
            <div className="grid gap-2.5 sm:grid-cols-2">
              <ChoiceCard type="radio" name="hours" id="hours-default" checked={hoursMode === 'default'} onChange={() => { setHoursMode('default'); setHoursError(null); }} title="Set them later" detail="Open 12:00 PM to 12:00 AM until you change it" testId="hours-default" />
              <ChoiceCard type="radio" name="hours" id="hours-same" checked={hoursMode === 'same'} onChange={() => setHoursMode('same')} title="Same hours every day" detail="Choose the times now" testId="hours-same" />
            </div>
            {hoursMode === 'same' && (
              <div className="grid grid-cols-2 gap-3 rounded-xl border border-line bg-counter/50 p-3.5">
                <div className="space-y-1.5">
                  <label htmlFor="open-time" className="text-sm font-medium text-ink">Opens</label>
                  <Input id="open-time" type="time" value={openTime} onChange={(e) => { setOpenTime(e.target.value); setHoursError(null); }} aria-invalid={Boolean(hoursError) || undefined} aria-describedby={hoursError ? 'hours-error' : 'hours-help'} />
                </div>
                <div className="space-y-1.5">
                  <label htmlFor="close-time" className="text-sm font-medium text-ink">Closes</label>
                  <Input id="close-time" type="time" value={closeTime} onChange={(e) => { setCloseTime(e.target.value); setHoursError(null); }} aria-invalid={Boolean(hoursError) || undefined} aria-describedby={hoursError ? 'hours-error' : 'hours-help'} />
                </div>
                <p id="hours-help" className="col-span-2 text-sm text-ink-muted">Closing after midnight is fine, for example 2:00 AM. Different hours per day can be set in Settings.</p>
                {hoursError && <p id="hours-error" className="col-span-2 text-sm text-danger">{hoursError}</p>}
              </div>
            )}
          </fieldset>

          <fieldset className="space-y-2.5">
            <legend className="mb-2 text-sm font-medium text-ink">How will you add your menu?</legend>
            <div className="grid gap-2.5 sm:grid-cols-2">
              {MENU_STARTS.map((m) => (
                <ChoiceCard key={m.value} type="radio" name="menu-start" id={`menu-start-${m.value}`} checked={menuStart === m.value} onChange={() => setMenuStart(m.value)} title={m.title} detail={m.detail} testId={`menu-start-${m.value}`} />
              ))}
            </div>
            <p className="text-sm text-ink-muted">You add the menu after your account is approved. We show you where.</p>
          </fieldset>
        </div>

        {/* Step 4: plan, a check of everything, and the terms */}
        <div className="space-y-6" hidden={stepHidden(4)} data-testid="signup-step-4">
          <section aria-label="Your details" className="divide-y divide-line rounded-xl border border-line" data-testid="signup-summary">
            {summary.map((block) => (
              <div key={block.step} className="flex items-start gap-3 p-3.5">
                <dl className="min-w-0 flex-1 space-y-1">
                  <dt className="text-sm font-semibold text-ink">{block.label}</dt>
                  {block.rows.filter(([, v]) => v).map(([k, v]) => (
                    <dd key={k} className="flex gap-2 text-sm">
                      <span className="w-20 shrink-0 text-ink-muted">{k}</span>
                      <span className="min-w-0 break-words text-ink">{v}</span>
                    </dd>
                  ))}
                </dl>
                <Button type="button" variant="ghost" size="sm" onClick={() => openStep(block.step)} aria-label={`Edit ${block.label.toLowerCase()}`}>
                  <Pencil className="h-3.5 w-3.5" aria-hidden="true" />
                  Edit
                </Button>
              </div>
            ))}
          </section>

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
        </div>

        {/* Back and Continue; the last step starts the trial */}
        <div className="space-y-2 border-t border-line pt-5">
          <div className="flex items-center gap-3">
            {step > 1 && (
              <Button type="button" variant="outline" onClick={() => openStep(step - 1)} disabled={isSubmitting} className="h-11 gap-1.5">
                <ArrowLeft className="h-4 w-4" aria-hidden="true" />
                Back
              </Button>
            )}
            {step < LAST_STEP ? (
              <Button type="submit" className="h-11 flex-1 gap-1.5" data-testid="signup-continue">
                Continue
                <ArrowRight className="h-4 w-4" aria-hidden="true" />
              </Button>
            ) : (
              <Button type="submit" disabled={isSubmitting} className="h-11 flex-1 gap-2">
                {isSubmitting && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />}
                <span>{isSubmitting ? 'Sending your request…' : 'Start free trial'}</span>
              </Button>
            )}
          </div>
          {step === LAST_STEP && (
            <p className="text-center text-sm text-ink-muted">
              No payment needed. The trial starts when your account is approved.
              {chosenPlanForSummary ? ` Then ${chosenPlanForSummary.name} at ${formatPrice(chosenPlanForSummary.price.amount_minor)} per month.` : ''}
              {paygSelected && onboarding.payg ? ` Then pay as you go: ${paygTermsText(onboarding.payg)}.` : ''}
            </p>
          )}
        </div>
      </form>
    </AuthShell>
  );
}
