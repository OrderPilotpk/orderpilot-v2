import { useState, useMemo, useEffect } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { AlertCircle, Loader2, Eye, EyeOff, Check, X, ShieldCheck, Clock, Sparkles, ArrowRight, ArrowLeft, Utensils, MapPin, Globe, DollarSign, Mail } from 'lucide-react';
import { signupSchema, SignupFormData, normalizePakistaniPhone } from '../../lib/validations';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Card } from '../../components/ui/card';
import { authApi } from '../../api/auth.api';
import { PublicSubscriptionPlanVersion, subscriptionBillingApi } from '../../api/subscription-billing.api';
import { useWorkspaceStore } from '../../store/workspace.store';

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
  0: { label: '',          color: 'text-brand-muted',   barColor: 'bg-brand-border' },
  1: { label: 'Weak',      color: 'text-red-500',       barColor: 'bg-red-500'      },
  2: { label: 'Weak',      color: 'text-red-500',       barColor: 'bg-red-500'      },
  3: { label: 'Fair',      color: 'text-amber-500',     barColor: 'bg-amber-400'    },
  4: { label: 'Good',      color: 'text-emerald-500',   barColor: 'bg-emerald-400'  },
  5: { label: 'Strong 🔒', color: 'text-emerald-600',   barColor: 'bg-emerald-500'  },
};

const DAYS_LIST = [
  { key: 1, label: 'Mon' },
  { key: 2, label: 'Tue' },
  { key: 3, label: 'Wed' },
  { key: 4, label: 'Thu' },
  { key: 5, label: 'Fri' },
  { key: 6, label: 'Sat' },
  { key: 0, label: 'Sun' },
];

const TIME_OPTIONS = [
  { value: '08:00:00', label: '08:00 AM' },
  { value: '09:00:00', label: '09:00 AM' },
  { value: '10:00:00', label: '10:00 AM' },
  { value: '11:00:00', label: '11:00 AM' },
  { value: '12:00:00', label: '12:00 PM' },
  { value: '13:00:00', label: '01:00 PM' },
  { value: '14:00:00', label: '02:00 PM' },
  { value: '15:00:00', label: '03:00 PM' },
  { value: '16:00:00', label: '04:00 PM' },
  { value: '17:00:00', label: '05:00 PM' },
  { value: '18:00:00', label: '06:00 PM' },
  { value: '19:00:00', label: '07:00 PM' },
  { value: '20:00:00', label: '08:00 PM' },
  { value: '21:00:00', label: '09:00 PM' },
  { value: '22:00:00', label: '10:00 PM' },
  { value: '23:00:00', label: '11:00 PM' },
  { value: '00:00:00', label: '12:00 AM Midnight' },
  { value: '01:00:00', label: '01:00 AM' },
  { value: '02:00:00', label: '02:00 AM' },
  { value: '03:00:00', label: '03:00 AM' },
];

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
  const [step, setStep] = useState<1 | 2>(1);
  const [apiError, setApiError] = useState<string | null>(null);
  const [showPassword, setShowPassword] = useState(false);
  const [billingModel, setBillingModel] = useState<'pay_per_order' | 'monthly_subscription'>('pay_per_order');
  const [monthlyPlans, setMonthlyPlans] = useState<PublicSubscriptionPlanVersion[]>([]);
  const [selectedPlanVersionId, setSelectedPlanVersionId] = useState<string | null>(null);
  const [plansLoading, setPlansLoading] = useState(true);
  const [plansError, setPlansError] = useState<string | null>(null);

  // Step 1: Business Information Fields (Matching exact design)
  const [businessNameInput, setBusinessNameInput] = useState('');
  const [businessNameError, setBusinessNameError] = useState<string | null>(null);
  const [address, setAddress] = useState('');
  const [addressError, setAddressError] = useState<string | null>(null);
  const [openTime, setOpenTime] = useState('12:00:00');
  const [closeTime, setCloseTime] = useState('00:00:00');
  const [activeDays, setActiveDays] = useState<number[]>([1, 2, 3, 4, 5, 6, 0]); // Mon-Sun by default
  const [timezone, setTimezone] = useState('Asia/Karachi');
  const [currency, setCurrency] = useState('PKR');

  // Business type fixed as 'restaurant' by default
  const businessTypeInput = 'restaurant';

  // Step 2 Operational Setup State
  const [city, setCity] = useState('');
  const [area, setArea] = useState('');
  const [cuisine, setCuisine] = useState('');
  const [prepTime, setPrepTime] = useState(20);
  const [delivery, setDelivery] = useState(true);
  const [takeaway, setTakeaway] = useState(true);
  const [dineIn, setDineIn] = useState(true);

  const [isPendingSubmitted, setIsPendingSubmitted] = useState(false);
  const [submittedBizName, setSubmittedBizName] = useState('');
  const [submittedEmail, setSubmittedEmail] = useState('');
  const [resendStatus, setResendStatus] = useState<'idle' | 'sending' | 'sent' | 'error'>('idle');
  const [resendMsg, setResendMsg] = useState('');
  const [submittedBillingModel, setSubmittedBillingModel] = useState<'pay_per_order' | 'monthly_subscription'>('pay_per_order');

  const { currentUser, setUser, setWorkspace } = useWorkspaceStore();

  const {
    register,
    handleSubmit,
    watch,
    setValue,
    trigger,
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

  useEffect(() => {
    let active = true;
    subscriptionBillingApi.publicPlans()
      .then((plans) => {
        if (!active) return;
        setMonthlyPlans(plans);
        setPlansError(null);
      })
      .catch(() => {
        if (active) setPlansError('Monthly plans are temporarily unavailable. You can still choose Pay Per Order.');
      })
      .finally(() => {
        if (active) setPlansLoading(false);
      });
    return () => { active = false; };
  }, []);

  const monthlyPlansAvailable = !plansLoading && !plansError && monthlyPlans.length > 0;
  const selectedPlanIsCurrent = selectedPlanVersionId !== null
    && monthlyPlans.some((plan) => plan.version_id === selectedPlanVersionId);

  useEffect(() => {
    if (monthlyPlansAvailable && (selectedPlanVersionId === null || selectedPlanIsCurrent)) return;

    setSelectedPlanVersionId(null);
    if (billingModel === 'monthly_subscription') {
      setBillingModel('pay_per_order');
    }
  }, [billingModel, monthlyPlansAvailable, selectedPlanIsCurrent, selectedPlanVersionId]);

  const passwordValue = watch('password', '');
  const { score, passed } = usePasswordStrength(passwordValue);
  const strengthMeta = STRENGTH_META[score];

  const validateBusinessName = (val: string): string | null => {
    const trimmed = val.trim();
    if (!trimmed) {
      return 'Business Name is required.';
    }
    if (trimmed.length > 255) {
      return 'Business Name cannot exceed 255 characters.';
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
      return 'Business Address is required.';
    }
    if (trimmed.length > 500) {
      return 'Business Address cannot exceed 500 characters.';
    }
    return null;
  };

  const handleAddressChange = (val: string) => {
    setAddress(val);
    if (addressError) {
      setAddressError(validateAddress(val));
    }
  };

  const toggleDay = (dayKey: number) => {
    if (activeDays.includes(dayKey)) {
      if (activeDays.length > 1) {
        setActiveDays(activeDays.filter(d => d !== dayKey));
      }
    } else {
      setActiveDays([...activeDays, dayKey]);
    }
  };

  const handleNextStep = async () => {
    setApiError(null);
    const bizErr = validateBusinessName(businessNameInput);
    const addrErr = validateAddress(address);
    setBusinessNameError(bizErr);
    setAddressError(addrErr);

    const isValid = await trigger(['name', 'email', 'phone', 'password', 'agreeTerms']);
    if (isValid && !bizErr && !addrErr) {
      setStep(2);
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
      setStep(1);
      return;
    }
    if (billingModel === 'monthly_subscription' && (!monthlyPlansAvailable || !selectedPlanIsCurrent)) {
      setApiError('Select a current Monthly plan before submitting your registration.');
      return;
    }

    try {
      const cleanPhone = normalizePakistaniPhone(data.phone);
      if (!cleanPhone) {
        setStep(1);
        return;
      }

      // Build canonical business hours array for DB
      const hoursPayload = [0, 1, 2, 3, 4, 5, 6].map((day) => ({
        day_of_week: day,
        open_time: openTime,
        close_time: closeTime,
        is_closed: !activeDays.includes(day),
      }));

      const result = await authApi.signup({
        name: data.name.trim(),
        email: data.email.trim(),
        password: data.password,
        phone: cleanPhone,
        business_name: finalBizName,
        business_type: businessTypeInput,
        requested_billing_model: billingModel,
        requested_plan: billingModel === 'pay_per_order' ? 'trial' : undefined,
        requested_plan_version_id: billingModel === 'monthly_subscription' ? selectedPlanVersionId ?? undefined : undefined,
        address: finalAddress,
        timezone,
        currency,
        hours: hoursPayload,
        city: city.trim() || undefined,
        area: area.trim() || undefined,
        cuisine: cuisine.trim() || undefined,
        prep_time: prepTime,
        delivery,
        takeaway,
        dine_in: dineIn,
      });

      if (result.approval_pending) {
        setSubmittedBizName(finalBizName);
        setSubmittedEmail(data.email.trim());
        setSubmittedBillingModel(billingModel);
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
      setApiError(err.message || 'Registration failed. Please check your details and try again.');
    }
  };

  if (isPendingSubmitted) {
    return (
      <div className="min-h-screen bg-grid-pattern flex items-center justify-center p-4 sm:p-6 text-brand-slate">
        <main className="w-full max-w-[480px] flex flex-col items-center">
          <Card className="w-full p-7 sm:p-9 relative overflow-hidden border-brand-border shadow-modal rounded-2xl text-center space-y-5">
            <div className="absolute top-0 left-0 right-0 h-1 bg-gradient-to-r from-emerald-500 via-brand-primary to-teal-500" />

            <div className="w-16 h-16 rounded-full bg-emerald-50 border border-emerald-200 text-emerald-600 flex items-center justify-center mx-auto">
              <Clock className="w-8 h-8 animate-pulse" />
            </div>

            <div className="space-y-2">
              <h2 className="text-xl font-bold text-brand-navy">Registration Received!</h2>
              <p className="text-xs text-brand-muted leading-relaxed">
                Your account registration request for <strong className="text-brand-navy font-semibold">{submittedBizName}</strong> has been submitted successfully and is currently <span className="font-semibold text-amber-600">pending SuperAdmin approval</span>.
              </p>
            </div>

            <div className="p-3.5 rounded-xl bg-blue-50 border border-blue-200/80 text-left text-xs space-y-2 text-blue-900">
              <div className="flex items-center gap-2 font-bold text-blue-900">
                <Mail className="w-4 h-4 text-blue-600 shrink-0" />
                <span>Verify Your Email Address</span>
              </div>
              <p className="text-[11px] text-blue-800 leading-relaxed">
                A verification link has been sent to <strong className="font-semibold">{submittedEmail}</strong>. You must verify your email to access the dashboard once your restaurant is approved.
              </p>
              <div className="pt-1 flex items-center justify-between gap-2">
                <button
                  type="button"
                  disabled={resendStatus === 'sending'}
                  onClick={async () => {
                    try {
                      setResendStatus('sending');
                      await authApi.resendVerificationEmail(submittedEmail);
                      setResendStatus('sent');
                      setResendMsg('Verification email resent! Please check your inbox.');
                    } catch (err: any) {
                      setResendStatus('error');
                      setResendMsg(err.message || 'Failed to resend verification email.');
                    }
                  }}
                  className="text-[11px] font-semibold text-blue-700 hover:text-blue-900 underline disabled:opacity-50 text-left"
                >
                  {resendStatus === 'sending' ? 'Sending...' : 'Resend verification email'}
                </button>
                {resendMsg && (
                  <span className={`text-[11px] font-medium ${resendStatus === 'sent' ? 'text-emerald-700' : 'text-red-600'}`}>
                    {resendMsg}
                  </span>
                )}
              </div>
            </div>

            <div className="p-3.5 rounded-xl bg-slate-50 border border-slate-200/80 text-left text-xs space-y-2 text-slate-600">
              <div className="flex items-center gap-2 font-bold text-brand-navy">
                <ShieldCheck className="w-4 h-4 text-emerald-600" />
                <span>Next Steps for Activation:</span>
              </div>
              <ul className="list-disc list-inside space-y-1 text-[11px] text-slate-600">
                <li>Verify your email address using the link sent to your inbox.</li>
                <li>SuperAdmin will review your restaurant account request.</li>
                {submittedBillingModel === 'monthly_subscription' ? (
                  <li>Upon approval, your selected Monthly subscription will be activated with a <strong>14-Day Free Trial</strong> starting on approval.</li>
                ) : (
                  <li>Upon approval, your selected Pay Per Order billing model will be activated.</li>
                )}
                <li>No online payment is required for setup.</li>
              </ul>
            </div>

            <div className="pt-2">
              <Button
                onClick={() => navigate('/login')}
                variant="navy"
                className="w-full h-11 text-sm font-semibold"
              >
                Return to Login Page
              </Button>
            </div>
          </Card>
        </main>
      </div>
    );
  }

  return (
    <div className="min-h-screen bg-grid-pattern flex items-center justify-center p-4 sm:p-6 text-brand-slate">
      <main className="w-full max-w-[540px] flex flex-col items-center">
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

            {step === 1 ? (
              <>
                <h1 className="text-xl sm:text-2xl font-bold tracking-tight text-brand-navy mb-1 text-left w-full">
                  Business Information
                </h1>
                <p className="text-xs text-brand-muted text-left w-full">
                  Tell us about your business in Pakistan. We'll set up your WhatsApp AI assistant with this data.
                </p>
              </>
            ) : (
              <>
                <h1 className="text-xl sm:text-2xl font-bold tracking-tight text-brand-navy mb-1 text-left w-full">
                  Operational Setup & Plan
                </h1>
                <p className="text-xs text-brand-muted text-left w-full">
                  Configure order fulfillment rules, cuisine focus, and select your platform plan.
                </p>
              </>
            )}

            {/* Stepper Progress Bar */}
            <div className="flex items-center justify-center gap-2 mt-4 w-full">
              <div className={`h-1.5 flex-1 rounded-full transition-all duration-300 ${step >= 1 ? 'bg-brand-primary' : 'bg-slate-200'}`} />
              <div className={`h-1.5 flex-1 rounded-full transition-all duration-300 ${step >= 2 ? 'bg-brand-primary' : 'bg-slate-200'}`} />
            </div>
          </header>

          {apiError && (
            <div className="p-3 mb-4 rounded-xl bg-red-50 border border-red-200 text-xs text-red-700 font-medium flex items-center gap-2">
              <AlertCircle className="w-4 h-4 text-red-600 shrink-0" />
              <span>{apiError}</span>
            </div>
          )}

          <form onSubmit={handleSubmit(onSubmit)} className="space-y-4">
            {/* ── STEP 1: BUSINESS INFORMATION ── */}
            {step === 1 && (
              <>
                <div className="space-y-1 text-left">
                  <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate" htmlFor="businessName">
                    BUSINESS NAME *
                  </label>
                  <Input
                    id="businessName"
                    type="text"
                    placeholder="Urban Bites Hyderabad"
                    value={businessNameInput}
                    onChange={(e) => handleBusinessNameChange(e.target.value)}
                    required
                  />
                  {businessNameError && (
                    <p className="text-xs text-status-danger">{businessNameError}</p>
                  )}
                </div>

                <div className="space-y-1 text-left">
                  <div className="flex items-center justify-between">
                    <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate" htmlFor="phone">
                      BUSINESS WHATSAPP NUMBER *
                    </label>
                    <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-emerald-50 border border-emerald-200 text-[10px] font-bold text-emerald-700">
                      <span className="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-pulse" />
                      WhatsApp First
                    </span>
                  </div>
                  <div className="relative flex items-center">
                    <span className="absolute left-3.5 text-xs font-bold text-brand-slate pointer-events-none select-none flex items-center gap-1">
                      <span>🇵🇰 +92</span>
                    </span>
                    <Input
                      id="phone"
                      type="tel"
                      className="pl-20"
                      placeholder="312 3456789"
                      {...register('phone')}
                    />
                  </div>
                  <p className="text-[11px] text-brand-muted">This number will be connected to your AI assistant for customer orders and inquiries.</p>
                  {errors.phone && (
                    <p className="text-xs text-status-danger">{errors.phone.message}</p>
                  )}
                </div>

                <div className="space-y-1 text-left">
                  <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate" htmlFor="email">
                    BUSINESS EMAIL
                  </label>
                  <Input
                    id="email"
                    type="email"
                    placeholder="hello@urbanbites.pk"
                    {...register('email')}
                  />
                  {errors.email && (
                    <p className="text-xs text-status-danger">{errors.email.message}</p>
                  )}
                </div>

                <div className="space-y-1 text-left">
                  <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate" htmlFor="address">
                    BUSINESS ADDRESS *
                  </label>
                  <Input
                    id="address"
                    type="text"
                    placeholder="House # 12, Latifabad Unit 7, Hyderabad, Sindh, Pakistan"
                    value={address}
                    onChange={(e) => handleAddressChange(e.target.value)}
                    required
                  />
                  {addressError && (
                    <p className="text-xs text-status-danger">{addressError}</p>
                  )}
                </div>

                {/* OPERATING HOURS & DAYS Section */}
                <div className="p-3.5 bg-slate-50/80 border border-slate-200/80 rounded-xl space-y-3 text-left">
                  <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate">
                    OPERATING HOURS & DAYS
                  </label>

                  <div className="grid grid-cols-2 gap-3">
                    <div className="space-y-1">
                      <span className="text-[11px] font-medium text-brand-muted">Opening Time</span>
                      <select
                        value={openTime}
                        onChange={(e) => setOpenTime(e.target.value)}
                        className="w-full h-10 px-3 text-xs border border-brand-border rounded-xl bg-white focus:outline-none focus:ring-2 focus:ring-brand-primary/20 text-brand-navy font-medium"
                      >
                        {TIME_OPTIONS.map((t) => (
                          <option key={t.value} value={t.value}>{t.label}</option>
                        ))}
                      </select>
                    </div>

                    <div className="space-y-1">
                      <span className="text-[11px] font-medium text-brand-muted">Closing Time</span>
                      <select
                        value={closeTime}
                        onChange={(e) => setCloseTime(e.target.value)}
                        className="w-full h-10 px-3 text-xs border border-brand-border rounded-xl bg-white focus:outline-none focus:ring-2 focus:ring-brand-primary/20 text-brand-navy font-medium"
                      >
                        {TIME_OPTIONS.map((t) => (
                          <option key={t.value} value={t.value}>{t.label}</option>
                        ))}
                      </select>
                    </div>
                  </div>

                  <div className="space-y-1 pt-1">
                    <span className="text-[11px] font-medium text-brand-muted">Active Days</span>
                    <div className="flex items-center gap-1.5 flex-wrap">
                      {DAYS_LIST.map((d) => {
                        const active = activeDays.includes(d.key);
                        return (
                          <button
                            key={d.key}
                            type="button"
                            onClick={() => toggleDay(d.key)}
                            className={`px-3 py-1.5 text-xs font-semibold rounded-lg border transition-all ${
                              active
                                ? 'bg-emerald-50 text-emerald-700 border-emerald-300 font-bold shadow-xs'
                                : 'bg-white text-slate-400 border-slate-200 hover:bg-slate-50'
                            }`}
                          >
                            {d.label}
                          </button>
                        );
                      })}
                    </div>
                  </div>
                </div>

                <div className="grid grid-cols-2 gap-3 text-left">
                  <div className="space-y-1">
                    <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate">
                      TIMEZONE
                    </label>
                    <select
                      value={timezone}
                      onChange={(e) => setTimezone(e.target.value)}
                      className="w-full h-10 px-3 text-xs border border-brand-border rounded-xl bg-white focus:outline-none focus:ring-2 focus:ring-brand-primary/20 text-brand-navy font-medium"
                    >
                      <option value="Asia/Karachi">(GMT+05:00) Asia/Karachi</option>
                      <option value="Asia/Dubai">(GMT+04:00) Asia/Dubai</option>
                      <option value="UTC">(GMT+00:00) UTC</option>
                    </select>
                  </div>

                  <div className="space-y-1">
                    <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate">
                      CURRENCY
                    </label>
                    <select
                      value={currency}
                      onChange={(e) => setCurrency(e.target.value)}
                      className="w-full h-10 px-3 text-xs border border-brand-border rounded-xl bg-white focus:outline-none focus:ring-2 focus:ring-brand-primary/20 text-brand-navy font-medium"
                    >
                      <option value="PKR">PKR - Pakistani Rupee (Rs)</option>
                      <option value="AED">AED - UAE Dirham</option>
                      <option value="USD">USD - US Dollar ($)</option>
                    </select>
                  </div>
                </div>

                {/* Account Admin Credentials */}
                <div className="pt-2 space-y-3 border-t border-brand-border/60">
                  <div className="space-y-1 text-left">
                    <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate" htmlFor="name">
                      YOUR FULL NAME *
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
                    <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate" htmlFor="password">
                      CREATE PASSWORD *
                    </label>
                    <div className="relative flex items-center">
                      <Input
                        id="password"
                        type={showPassword ? 'text' : 'password'}
                        placeholder="At least 8 characters"
                        className="pr-28"
                        {...register('password')}
                      />
                      <div className="absolute right-2 flex items-center gap-1.5">
                        <button
                          type="button"
                          onClick={() => {
                            const newPass = generateCryptoPassword(16);
                            setValue('password', newPass, { shouldValidate: true, shouldDirty: true });
                            setShowPassword(true);
                          }}
                          className="text-[11px] font-semibold text-emerald-700 hover:text-emerald-800 bg-emerald-50 hover:bg-emerald-100 border border-emerald-200/80 px-2 py-0.5 rounded-md transition-all flex items-center gap-1 shrink-0"
                          title="Generate cryptographically strong password"
                        >
                          <Sparkles className="w-3 h-3 text-emerald-600" />
                          <span>Generate</span>
                        </button>
                        <button
                          type="button"
                          onClick={() => setShowPassword(!showPassword)}
                          className="p-1 text-brand-muted hover:text-brand-navy transition-colors"
                          aria-label={showPassword ? 'Hide password' : 'Show password'}
                        >
                          {showPassword ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                        </button>
                      </div>
                    </div>

                    {/* Password Strength Meter */}
                    {passwordValue.length > 0 && (
                      <div className="mt-2 space-y-2">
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
                    type="button"
                    variant="navy"
                    onClick={handleNextStep}
                    className="w-full h-11 text-sm font-semibold flex items-center justify-center gap-2"
                  >
                    <span>Next Step: Operational Setup</span>
                    <ArrowRight className="w-4 h-4" />
                  </Button>
                </div>
              </>
            )}

            {/* ── STEP 2: RESTAURANT OPERATIONS SETUP & PLAN SELECTION ── */}
            {step === 2 && (
              <>
                <div className="p-3 bg-brand-bg/60 border border-brand-border/80 rounded-xl space-y-1 text-left">
                  <h3 className="text-xs font-bold text-brand-navy flex items-center gap-1.5">
                    <Utensils className="w-3.5 h-3.5 text-brand-primary" />
                    <span>Fulfillment & Plan Selection</span>
                  </h3>
                  <p className="text-[11px] text-brand-muted">
                    Configure order fulfillment rules, cuisine focus, and select your platform plan.
                  </p>
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  <div className="space-y-1 text-left">
                    <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate" htmlFor="city">
                      City
                    </label>
                    <Input
                      id="city"
                      type="text"
                      placeholder="e.g. Hyderabad"
                      value={city}
                      onChange={(e) => setCity(e.target.value)}
                    />
                  </div>

                  <div className="space-y-1 text-left">
                    <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate" htmlFor="area">
                      Area / Neighborhood
                    </label>
                    <Input
                      id="area"
                      type="text"
                      placeholder="e.g. Latifabad Unit 7"
                      value={area}
                      onChange={(e) => setArea(e.target.value)}
                    />
                  </div>
                </div>

                <div className="space-y-1 text-left">
                  <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate" htmlFor="cuisine">
                    Cuisine / Category Focus
                  </label>
                  <Input
                    id="cuisine"
                    type="text"
                    placeholder="e.g. Burgers, Steaks & Fast Food"
                    value={cuisine}
                    onChange={(e) => setCuisine(e.target.value)}
                  />
                </div>

                <div className="space-y-1 text-left">
                  <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate">
                    Average Preparation Time
                  </label>
                  <div className="grid grid-cols-4 gap-2">
                    {[15, 20, 30, 45].map((mins) => (
                      <button
                        key={mins}
                        type="button"
                        onClick={() => setPrepTime(mins)}
                        className={`py-2 text-xs font-semibold rounded-xl border transition-all ${
                          prepTime === mins
                            ? 'bg-brand-primary text-white border-brand-primary shadow-xs'
                            : 'bg-white text-brand-slate border-brand-border hover:bg-brand-bg'
                        }`}
                      >
                        {mins} mins
                      </button>
                    ))}
                  </div>
                </div>

                <div className="space-y-1.5 text-left pt-1">
                  <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate">
                    Enabled Service Channels
                  </label>
                  <div className="grid grid-cols-3 gap-2">
                    <label className="flex items-center gap-2 p-2.5 rounded-xl border border-brand-border bg-white cursor-pointer select-none hover:bg-brand-bg/50 transition-colors">
                      <input
                        type="checkbox"
                        checked={delivery}
                        onChange={(e) => setDelivery(e.target.checked)}
                        className="rounded border-brand-border text-brand-primary focus:ring-brand-primary/20"
                      />
                      <span className="text-xs font-semibold text-brand-slate">Delivery</span>
                    </label>

                    <label className="flex items-center gap-2 p-2.5 rounded-xl border border-brand-border bg-white cursor-pointer select-none hover:bg-brand-bg/50 transition-colors">
                      <input
                        type="checkbox"
                        checked={takeaway}
                        onChange={(e) => setTakeaway(e.target.checked)}
                        className="rounded border-brand-border text-brand-primary focus:ring-brand-primary/20"
                      />
                      <span className="text-xs font-semibold text-brand-slate">Takeaway</span>
                    </label>

                    <label className="flex items-center gap-2 p-2.5 rounded-xl border border-brand-border bg-white cursor-pointer select-none hover:bg-brand-bg/50 transition-colors">
                      <input
                        type="checkbox"
                        checked={dineIn}
                        onChange={(e) => setDineIn(e.target.checked)}
                        className="rounded border-brand-border text-brand-primary focus:ring-brand-primary/20"
                      />
                      <span className="text-xs font-semibold text-brand-slate">Dine-in</span>
                    </label>
                  </div>
                </div>

                {/* Billing model and public Monthly plan selection */}
                <div className="space-y-1.5 text-left pt-1">
                  <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate">
                    Billing Model *
                  </label>
                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                    <button
                      type="button"
                      onClick={() => setBillingModel('pay_per_order')}
                      className={`p-3 rounded-xl border-2 cursor-pointer transition-all relative ${
                        billingModel === 'pay_per_order'
                          ? 'border-emerald-600 bg-emerald-50/50 shadow-xs'
                          : 'border-slate-200 bg-white hover:border-slate-300'
                      }`}
                    >
                      <div className="flex items-center justify-between mb-1">
                        <span className="text-xs font-bold text-slate-900">Pay Per Order</span>
                        <span className="text-[10px] font-bold uppercase px-1.5 py-0.5 rounded bg-emerald-100 text-emerald-800">
                          Recommended
                        </span>
                      </div>
                      <p className="text-xs font-bold text-emerald-700">Order-based billing</p>
                      <p className="text-[11px] text-slate-500 mt-1">Commercial billing applies to eligible managed orders after approval.</p>
                    </button>
                    <button
                      type="button"
                      disabled={!monthlyPlansAvailable}
                      aria-describedby="monthly-plan-availability"
                      onClick={() => setBillingModel('monthly_subscription')}
                      className={`p-3 rounded-xl border-2 transition-all ${
                        billingModel === 'monthly_subscription'
                          ? 'border-brand-primary bg-brand-primary/5 shadow-xs'
                          : 'border-slate-200 bg-white hover:border-slate-300'
                      } ${
                        monthlyPlansAvailable
                          ? 'cursor-pointer'
                          : 'cursor-not-allowed opacity-60'
                      }`}
                    >
                      <div className="flex items-center justify-between mb-1">
                        <span className="text-xs font-bold text-slate-900">Monthly Subscription</span>
                      </div>
                      <p className="text-xs font-bold text-brand-navy">Choose a published monthly plan</p>
                      <p className="text-[11px] text-slate-500 mt-1">Your 14-day trial begins only after SuperAdmin approval.</p>
                    </button>
                  </div>

                  <p id="monthly-plan-availability" className="text-xs text-brand-muted" role="status" aria-live="polite">
                    {plansLoading
                      ? 'Monthly plans are loading. Please wait before selecting a Monthly plan.'
                      : !monthlyPlansAvailable
                        ? 'Monthly plans currently unavailable. You can still choose Pay Per Order.'
                        : 'Choose a current Monthly plan to start a 14-day trial after approval.'}
                  </p>

                  {billingModel === 'monthly_subscription' && (
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5 pt-2">
                      {plansLoading && <p className="text-xs text-brand-muted">Loading current Monthly plans…</p>}
                      {plansError && <p className="text-xs text-status-danger sm:col-span-2">{plansError}</p>}
                      {!plansLoading && !plansError && monthlyPlans.length === 0 && <p className="text-xs text-brand-muted sm:col-span-2">No Monthly plans are currently available.</p>}
                      {monthlyPlans.map((plan) => (
                        <button key={plan.version_id} type="button" onClick={() => setSelectedPlanVersionId(plan.version_id)} className={`p-3 rounded-xl border-2 text-left transition-all ${selectedPlanVersionId === plan.version_id ? 'border-brand-primary bg-brand-primary/5' : 'border-slate-200 bg-white hover:border-slate-300'}`}>
                          <p className="text-xs font-bold text-slate-900">{plan.name ?? 'Monthly plan'}</p>
                          <p className="text-xs font-bold text-brand-navy mt-1">{new Intl.NumberFormat('en-PK', { style: 'currency', currency: plan.currency }).format(plan.price_minor / 100)} <span className="text-[10px] font-normal text-slate-500">/ mo</span></p>
                          {plan.description && <p className="text-[11px] text-slate-500 mt-1">{plan.description}</p>}
                        </button>
                      ))}
                    </div>
                  )}
                </div>

                <div className="pt-3 flex items-center justify-between gap-3">
                  <Button
                    type="button"
                    variant="outline"
                    onClick={() => setStep(1)}
                    className="h-11 px-4 text-xs font-semibold flex items-center gap-1.5"
                  >
                    <ArrowLeft className="w-3.5 h-3.5" />
                    <span>Back</span>
                  </Button>

                  <Button
                    type="submit"
                    variant="navy"
                    disabled={isSubmitting}
                    className="h-11 flex-1 text-sm font-semibold flex items-center justify-center gap-2"
                  >
                    {isSubmitting && <Loader2 className="w-4 h-4 animate-spin" />}
                    <span>{isSubmitting ? 'Submitting registration...' : 'Submit Registration Request'}</span>
                  </Button>
                </div>
              </>
            )}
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
