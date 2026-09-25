import { useState, useMemo, useEffect } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { AlertCircle, Loader2, Eye, EyeOff, Check, X, ShieldCheck, Clock, Sparkles, ArrowRight, ArrowLeft, Utensils, MapPin } from 'lucide-react';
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
  const [selectedPlan, setSelectedPlan] = useState<'trial' | 'starter' | 'pro' | 'business'>('trial');
  const [businessNameInput, setBusinessNameInput] = useState('');

  // Business type fixed as 'restaurant' by default (UI selector removed)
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

  const { currentUser, setUser, setWorkspace } = useWorkspaceStore();

  const {
    register,
    handleSubmit,
    watch,
    setValue,
    trigger,
    getValues,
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

  const handleNextStep = async () => {
    setApiError(null);
    const isValid = await trigger(['name', 'email', 'phone', 'password', 'agreeTerms']);
    if (isValid) {
      setStep(2);
    }
  };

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

      const finalBizName = businessNameInput.trim() || `${data.name.trim()}'s Restaurant`;

      const result = await authApi.signup({
        name: data.name.trim(),
        email: data.email.trim(),
        password: data.password,
        phone: cleanPhone,
        business_name: finalBizName,
        business_type: businessTypeInput,
        requested_plan: selectedPlan,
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

            <div className="p-3.5 rounded-xl bg-slate-50 border border-slate-200/80 text-left text-xs space-y-2 text-slate-600">
              <div className="flex items-center gap-2 font-bold text-brand-navy">
                <ShieldCheck className="w-4 h-4 text-emerald-600" />
                <span>Next Steps for Activation:</span>
              </div>
              <ul className="list-disc list-inside space-y-1 text-[11px] text-slate-600">
                <li>SuperAdmin will review your restaurant account request.</li>
                <li>Upon approval, your <strong>3-Day Free Trial</strong> on the <strong>Business Plan</strong> will start automatically.</li>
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
      <main className="w-full max-w-[500px] flex flex-col items-center">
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
              Step {step} of 2: {step === 1 ? 'Account & Business Setup' : 'Restaurant Operations Setup'}
            </p>

            {/* Stepper Progress Bar */}
            <div className="flex items-center justify-center gap-2 mt-3 w-full max-w-[200px]">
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
            {/* ── STEP 1: ACCOUNT & BUSINESS SETUP ── */}
            {step === 1 && (
              <>
                <div className="space-y-1 text-left">
                  <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate" htmlFor="name">
                    Your Full Name *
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
                  <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate" htmlFor="businessName">
                    Business / Restaurant Name *
                  </label>
                  <Input
                    id="businessName"
                    type="text"
                    placeholder="Royal Spice Grill"
                    value={businessNameInput}
                    onChange={(e) => setBusinessNameInput(e.target.value)}
                  />
                </div>

                <div className="space-y-1 text-left">
                  <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate" htmlFor="email">
                    Business Email *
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
                    WhatsApp Phone Number *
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

                {/* Plan Selection Cards */}
                <div className="space-y-1.5 text-left pt-1">
                  <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate">
                    Select Platform Plan *
                  </label>
                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                    {/* 3-Day Free Trial (Default) */}
                    <div
                      onClick={() => setSelectedPlan('trial')}
                      className={`p-3 rounded-xl border-2 cursor-pointer transition-all relative ${
                        selectedPlan === 'trial'
                          ? 'border-emerald-600 bg-emerald-50/50 shadow-xs'
                          : 'border-slate-200 bg-white hover:border-slate-300'
                      }`}
                    >
                      <div className="flex items-center justify-between mb-1">
                        <span className="text-xs font-bold text-slate-900">3-Day Free Trial</span>
                        <span className="text-[10px] font-bold uppercase px-1.5 py-0.5 rounded bg-emerald-100 text-emerald-800">
                          Recommended
                        </span>
                      </div>
                      <p className="text-xs font-bold text-emerald-700">Rs. 0 <span className="text-[10px] font-normal text-slate-500">for 3 days</span></p>
                      <p className="text-[11px] text-slate-500 mt-1">Full access to Business Plan features upon approval.</p>
                    </div>

                    {/* Starter Plan */}
                    <div
                      onClick={() => setSelectedPlan('starter')}
                      className={`p-3 rounded-xl border-2 cursor-pointer transition-all ${
                        selectedPlan === 'starter'
                          ? 'border-brand-primary bg-brand-primary/5 shadow-xs'
                          : 'border-slate-200 bg-white hover:border-slate-300'
                      }`}
                    >
                      <div className="flex items-center justify-between mb-1">
                        <span className="text-xs font-bold text-slate-900">Starter Plan</span>
                      </div>
                      <p className="text-xs font-bold text-brand-navy">Rs. 9,999 <span className="text-[10px] font-normal text-slate-500">/ mo</span></p>
                      <p className="text-[11px] text-slate-500 mt-1">Essential ordering & WhatsApp gateway.</p>
                    </div>

                    {/* Pro Plan */}
                    <div
                      onClick={() => setSelectedPlan('pro')}
                      className={`p-3 rounded-xl border-2 cursor-pointer transition-all ${
                        selectedPlan === 'pro'
                          ? 'border-brand-primary bg-brand-primary/5 shadow-xs'
                          : 'border-slate-200 bg-white hover:border-slate-300'
                      }`}
                    >
                      <div className="flex items-center justify-between mb-1">
                        <span className="text-xs font-bold text-slate-900">Pro Plan</span>
                      </div>
                      <p className="text-xs font-bold text-brand-navy">Rs. 12,999 <span className="text-[10px] font-normal text-slate-500">/ mo</span></p>
                      <p className="text-[11px] text-slate-500 mt-1">Smart AI bot & analytics engine.</p>
                    </div>

                    {/* Business Plan */}
                    <div
                      onClick={() => setSelectedPlan('business')}
                      className={`p-3 rounded-xl border-2 cursor-pointer transition-all ${
                        selectedPlan === 'business'
                          ? 'border-brand-primary bg-brand-primary/5 shadow-xs'
                          : 'border-slate-200 bg-white hover:border-slate-300'
                      }`}
                    >
                      <div className="flex items-center justify-between mb-1">
                        <span className="text-xs font-bold text-slate-900">Business Plan</span>
                      </div>
                      <p className="text-xs font-bold text-brand-navy">Rs. 24,999 <span className="text-[10px] font-normal text-slate-500">/ mo</span></p>
                      <p className="text-[11px] text-slate-500 mt-1">Enterprise features & voice ordering.</p>
                    </div>
                  </div>
                </div>

                <div className="space-y-1 text-left">
                  <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate" htmlFor="password">
                    Create Password *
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

                  {/* ── Password Strength Meter ─────────────────────────── */}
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

            {/* ── STEP 2: RESTAURANT OPERATIONS SETUP ── */}
            {step === 2 && (
              <>
                <div className="p-3 bg-brand-bg/60 border border-brand-border/80 rounded-xl space-y-1 text-left">
                  <h3 className="text-xs font-bold text-brand-navy flex items-center gap-1.5">
                    <Utensils className="w-3.5 h-3.5 text-brand-primary" />
                    <span>Restaurant Setup Details</span>
                  </h3>
                  <p className="text-[11px] text-brand-muted">
                    Provide location & operational settings for automated WhatsApp ordering.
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
