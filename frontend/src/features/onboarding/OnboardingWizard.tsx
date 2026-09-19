import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import {
  CheckCircle2,
  ArrowRight,
  ArrowLeft,
} from 'lucide-react';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Card } from '../../components/ui/card';
import { useWorkspaceStore } from '../../store/workspace.store';
import { workspaceApi } from '../../api/workspace.api';
import { cn } from '../../lib/utils';

// Business type is fixed as 'restaurant' until other verticals are ready.
const BUSINESS_TYPE = 'restaurant' as const;

const hyderabadAreas = [
  'Latifabad Unit 7',
  'Latifabad Unit 8',
  'Latifabad (Units 1-6, 9-12)',
  'Qasimabad Phase 1 & 2',
  'Autobahn Road',
  'Saddar & Cantt',
  'Citizen Colony',
  'Wadhu Wah Road',
];

const STEP_LABELS: Record<1 | 2 | 3, string> = {
  1: 'Business Details',
  2: 'Operational Setup',
  3: 'Workspace Confirmation',
};

export function OnboardingWizard() {
  const navigate = useNavigate();
  const { currentWorkspace, currentUser, setWorkspace, setVertical } = useWorkspaceStore();

  const [step, setStep] = useState<1 | 2 | 3>(1);
  const [businessName, setBusinessName] = useState(
    currentWorkspace.name || (currentUser.name ? `${currentUser.name}'s Business` : '')
  );
  const [city, setCity] = useState(currentWorkspace.city || '');
  const [area, setArea] = useState(currentWorkspace.area || '');
  const [phone, setPhone] = useState(
    currentWorkspace.phone
      ? currentWorkspace.phone.replace(/^\+92\s?/, '')
      : currentUser.phone
      ? currentUser.phone.replace(/^\+92\s?/, '')
      : ''
  );

  // Restaurant Specifics
  const [cuisine, setCuisine] = useState('');
  const [prepTime, setPrepTime] = useState(20);
  const [delivery, setDelivery] = useState(true);
  const [takeaway, setTakeaway] = useState(true);
  const [dineIn, setDineIn] = useState(true);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [errorMessage, setErrorMessage] = useState<string | null>(null);

  const handleFinish = async () => {
    setIsSubmitting(true);
    setErrorMessage(null);

    const formattedPhone = phone ? `+92 ${phone}` : '';

    try {
      // Persist to backend first (P0-4)
      const updated = await workspaceApi.updateWorkspace({
        name: businessName,
        city,
        area,
        phone: formattedPhone,
        whatsappPhone: formattedPhone,
        vertical: BUSINESS_TYPE,
      });

      // Hydrate state from backend response (P0-4, P0-5)
      setVertical(BUSINESS_TYPE);
      setWorkspace({
        ...updated,
        prepTimeMinutes: prepTime,
      });

      navigate('/dashboard');
    } catch (err: any) {
      setErrorMessage(err.message || 'Failed to persist workspace onboarding. Please try again.');
    } finally {
      setIsSubmitting(false);
    }
  };

  const handleBackToSignup = () => {
    setWorkspace({
      name: businessName,
      city,
      area,
      phone: phone ? `+92 ${phone}` : '',
      whatsappPhone: phone ? `+92 ${phone}` : '',
    });
    navigate('/signup');
  };

  return (
    <div className="min-h-screen bg-brand-bg text-brand-slate py-8 px-4 sm:px-6">
      <div className="max-w-2xl mx-auto">

        {/* Brand Header & Stepper */}
        <div className="text-center mb-8">
          <img src="/brand/logo.png" alt="OrderPilot" className="h-10 w-auto object-contain mx-auto mb-3" />
          <h1 className="text-2xl font-bold tracking-tight text-brand-navy">Setup your OrderPilot Workspace</h1>
          <p className="text-sm text-brand-muted mt-1">Step {step} of 3: {STEP_LABELS[step]}</p>
          <div className="flex items-center justify-center gap-2 mt-4">
            {([1, 2, 3] as const).map((s) => (
              <div key={s} className={cn('h-2 rounded-full transition-all duration-200', s === step ? 'w-8 bg-brand-primary' : s < step ? 'w-2 bg-brand-primary/60' : 'w-2 bg-slate-200')} />
            ))}
          </div>
        </div>

        {/* STEP 1: BUSINESS INFORMATION */}
        {step === 1 && (
          <Card className="p-6 sm:p-8">
            <div className="mb-6">
              <h2 className="text-lg font-bold text-brand-navy">Enter your business contact details</h2>
              <p className="text-xs text-brand-muted mt-1">This information helps the AI answer customer questions regarding your location and hours.</p>
            </div>
            <div className="space-y-4">
              <div className="space-y-1.5">
                <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate">Business / Brand Name</label>
                <Input value={businessName} onChange={(e) => setBusinessName(e.target.value)} placeholder="e.g. Burger House Hyd" required />
              </div>
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div className="space-y-1.5">
                  <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate">City</label>
                  <Input value={city} onChange={(e) => setCity(e.target.value)} placeholder="Hyderabad" required />
                </div>
                <div className="space-y-1.5">
                  <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate">Area / Neighborhood</label>
                  <Input value={area} onChange={(e) => setArea(e.target.value)} placeholder="e.g. Latifabad Unit 7" required />
                </div>
              </div>
              <div className="space-y-1.5">
                <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate">WhatsApp Business Number</label>
                <div className="relative flex items-center">
                  <span className="absolute left-3.5 text-sm font-semibold text-brand-muted pointer-events-none">+92</span>
                  <Input type="tel" value={phone} onChange={(e) => setPhone(e.target.value)} className="pl-14" placeholder="300 1234567" required />
                </div>
                <p className="text-[11px] text-brand-muted">The primary WhatsApp line your AI assistant will respond on.</p>
              </div>
            </div>
            <div className="mt-8 flex justify-between">
              <Button variant="outline" onClick={handleBackToSignup} className="gap-2">
                <ArrowLeft className="w-4 h-4" /><span>Back to Signup</span>
              </Button>
              <Button variant="navy" onClick={() => setStep(2)} className="gap-2 px-6">
                <span>Next Step</span><ArrowRight className="w-4 h-4" />
              </Button>
            </div>
          </Card>
        )}

        {/* STEP 2: OPERATIONAL SETUP */}
        {step === 2 && (
          <Card className="p-6 sm:p-8">
            <div className="mb-6">
              <h2 className="text-lg font-bold text-brand-navy">Restaurant Operations Setup</h2>
              <p className="text-xs text-brand-muted mt-1">Configure your order fulfillment settings and sample inventory.</p>
            </div>
            <div className="space-y-5">
              <div className="space-y-1.5">
                <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate">Cuisine / Category Focus</label>
                <Input value={cuisine} onChange={(e) => setCuisine(e.target.value)} placeholder="e.g. Burgers, Steaks & Fast Food" />
              </div>
              <div className="space-y-1.5">
                <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate">Average Preparation Time (Minutes)</label>
                <div className="flex items-center gap-3">
                  {[15, 20, 30, 45].map((mins) => (
                    <button key={mins} type="button" onClick={() => setPrepTime(mins)} className={cn('px-4 py-2 rounded-lg border text-sm font-semibold transition-colors', prepTime === mins ? 'bg-brand-primary text-white border-brand-primary' : 'bg-white border-brand-border text-brand-slate hover:bg-brand-bg')}>
                      {mins} mins
                    </button>
                  ))}
                </div>
              </div>
              <div className="pt-2">
                <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate mb-2">Enabled Service Channels</label>
                <div className="grid grid-cols-3 gap-3">
                  <label className="flex items-center gap-2 p-3 rounded-xl border border-brand-border bg-white cursor-pointer select-none">
                    <input type="checkbox" checked={delivery} onChange={(e) => setDelivery(e.target.checked)} className="rounded border-brand-border text-brand-primary focus:ring-brand-primary/20" />
                    <span className="text-xs font-semibold text-brand-slate">Delivery</span>
                  </label>
                  <label className="flex items-center gap-2 p-3 rounded-xl border border-brand-border bg-white cursor-pointer select-none">
                    <input type="checkbox" checked={takeaway} onChange={(e) => setTakeaway(e.target.checked)} className="rounded border-brand-border text-brand-primary focus:ring-brand-primary/20" />
                    <span className="text-xs font-semibold text-brand-slate">Takeaway</span>
                  </label>
                  <label className="flex items-center gap-2 p-3 rounded-xl border border-brand-border bg-white cursor-pointer select-none">
                    <input type="checkbox" checked={dineIn} onChange={(e) => setDineIn(e.target.checked)} className="rounded border-brand-border text-brand-primary focus:ring-brand-primary/20" />
                    <span className="text-xs font-semibold text-brand-slate">Dine-in</span>
                  </label>
                </div>
              </div>
            </div>
            <div className="mt-8 flex justify-between">
              <Button variant="outline" onClick={() => setStep(1)} className="gap-2">
                <ArrowLeft className="w-4 h-4" /><span>Back</span>
              </Button>
              <Button variant="navy" onClick={() => setStep(3)} className="gap-2 px-6">
                <span>Finalize Workspace</span><ArrowRight className="w-4 h-4" />
              </Button>
            </div>
          </Card>
        )}

        {/* STEP 3: WORKSPACE READY */}
        {step === 3 && (
          <Card className="p-8 sm:p-10 text-center">
            <div className="w-16 h-16 rounded-full bg-status-success-bg text-status-success flex items-center justify-center mx-auto mb-5">
              <CheckCircle2 className="w-9 h-9" />
            </div>
            <h2 className="text-2xl font-bold text-brand-navy tracking-tight mb-2">Your OrderPilot Workspace is Ready!</h2>
            <p className="text-sm text-brand-muted max-w-md mx-auto mb-6">
              We have initialized your operating environment for{' '}
              <span className="font-semibold text-brand-slate">{businessName}</span> in{' '}
              <span className="font-semibold text-brand-slate">{area}, {city}</span>.
            </p>
            <div className="p-4 rounded-xl border border-brand-border bg-brand-bg/50 max-w-md mx-auto text-left mb-8 space-y-2.5">
              <div className="flex items-center justify-between text-xs">
                <span className="text-brand-muted">Business Type:</span>
                <span className="font-semibold text-brand-navy">Restaurant & Cafe</span>
              </div>
              <div className="flex items-center justify-between text-xs">
                <span className="text-brand-muted">Location:</span>
                <span className="font-semibold text-brand-navy">{area}, {city}</span>
              </div>
              <div className="flex items-center justify-between text-xs">
                <span className="text-brand-muted">WhatsApp Line:</span>
                <span className="font-semibold text-brand-navy">+92 {phone}</span>
              </div>
              <div className="flex items-center justify-between text-xs">
                <span className="text-brand-muted">AI Status:</span>
                <span className="font-semibold text-brand-primary flex items-center gap-1">
                  <span className="w-2 h-2 rounded-full bg-brand-primary" />
                  Ready to assist
                </span>
              </div>
            </div>
            {errorMessage && (
              <div className="mb-4 p-3 rounded-lg bg-red-50 text-red-700 text-xs font-medium border border-red-200">
                {errorMessage}
              </div>
            )}
            <div className="flex flex-col gap-3 max-w-md mx-auto">
              <Button variant="default" size="lg" onClick={handleFinish} disabled={isSubmitting} className="w-full h-12 text-base font-bold shadow-md hover:shadow-lg">
                {isSubmitting ? 'Saving Workspace...' : 'Launch OrderPilot Workspace'}
              </Button>
              <Button variant="outline" onClick={() => setStep(2)} disabled={isSubmitting} className="w-full gap-2">
                <ArrowLeft className="w-4 h-4" /><span>Back</span>
              </Button>
            </div>
          </Card>
        )}

      </div>
    </div>
  );
}
