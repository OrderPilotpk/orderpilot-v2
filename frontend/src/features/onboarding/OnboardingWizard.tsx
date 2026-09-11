import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import {
  UtensilsCrossed,
  Scissors,
  ShoppingBag,
  Stethoscope,
  Briefcase,
  Layers,
  CheckCircle2,
  ArrowRight,
  ArrowLeft,
  Building2,
  Sparkles,
} from 'lucide-react';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Card } from '../../components/ui/card';
import { useWorkspaceStore } from '../../store/workspace.store';
import { BusinessVertical } from '../../types';
import { cn } from '../../lib/utils';

interface VerticalOption {
  id: BusinessVertical;
  title: string;
  description: string;
  icon: any;
  popular?: boolean;
}

const verticalOptions: VerticalOption[] = [
  {
    id: 'restaurant',
    title: 'Restaurant & Cafe',
    description: 'Food & drinks, table bookings, takeaways and doorstep delivery',
    icon: UtensilsCrossed,
    popular: true,
  },
  {
    id: 'salon',
    title: 'Barber & Salon',
    description: 'Haircuts, grooming, spa appointments and stylist schedules',
    icon: Scissors,
  },
  {
    id: 'ecommerce',
    title: 'Ecommerce & Retail',
    description: 'Products, clothing, accessories with order shipping tracking',
    icon: ShoppingBag,
  },
  {
    id: 'clinic',
    title: 'Medical Clinic',
    description: 'Doctor appointments, patient slots and consultation inquiries',
    icon: Stethoscope,
  },
  {
    id: 'agency',
    title: 'Agency & Services',
    description: 'Client project inquiries, quotes, and service consultations',
    icon: Briefcase,
  },
  {
    id: 'other',
    title: 'Other Business',
    description: 'Custom inquiry management and WhatsApp client communication',
    icon: Layers,
  },
];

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

export function OnboardingWizard() {
  const navigate = useNavigate();
  const { setWorkspace, setVertical } = useWorkspaceStore();

  const [step, setStep] = useState<1 | 2 | 3 | 4>(1);
  const [selectedType, setSelectedType] = useState<BusinessVertical>('restaurant');
  const [businessName, setBusinessName] = useState('Burger House Hyd');
  const [city, setCity] = useState('Hyderabad');
  const [area, setArea] = useState('Latifabad Unit 7');
  const [phone, setPhone] = useState('300 1234567');

  // Restaurant Specifics
  const [cuisine, setCuisine] = useState('Burgers & Fast Food');
  const [prepTime, setPrepTime] = useState(20);
  const [delivery, setDelivery] = useState(true);
  const [takeaway, setTakeaway] = useState(true);
  const [dineIn, setDineIn] = useState(true);
  const [loadSampleMenu, setLoadSampleMenu] = useState(true);

  const handleFinish = () => {
    setVertical(selectedType);
    setWorkspace({
      name: businessName,
      city,
      area,
      phone: `+92 ${phone}`,
      whatsappPhone: `+92 ${phone}`,
      prepTimeMinutes: prepTime,
      whatsappConnected: true,
    });
    navigate('/dashboard');
  };

  return (
    <div className="min-h-screen bg-brand-bg text-brand-slate py-8 px-4 sm:px-6">
      <div className="max-w-2xl mx-auto">
        {/* Brand Header & Stepper */}
        <div className="text-center mb-8">
          <img
            src="/brand/logo.png"
            alt="OrderPilot"
            className="h-10 w-auto object-contain mx-auto mb-3"
          />
          <h1 className="text-2xl font-bold tracking-tight text-brand-navy">
            Setup your OrderPilot Workspace
          </h1>
          <p className="text-sm text-brand-muted mt-1">
            Step {step} of 4: {step === 1 && 'Select Business Type'}
            {step === 2 && 'Business Details'}
            {step === 3 && 'Operational Setup'}
            {step === 4 && 'Workspace Confirmation'}
          </p>

          {/* Stepper Progress Dots */}
          <div className="flex items-center justify-center gap-2 mt-4">
            {[1, 2, 3, 4].map((s) => (
              <div
                key={s}
                className={cn(
                  'h-2 rounded-full transition-all duration-200',
                  s === step
                    ? 'w-8 bg-brand-primary'
                    : s < step
                    ? 'w-2 bg-brand-primary/60'
                    : 'w-2 bg-slate-200'
                )}
              />
            ))}
          </div>
        </div>

        {/* STEP 1: BUSINESS TYPE */}
        {step === 1 && (
          <Card className="p-6 sm:p-8">
            <div className="mb-6">
              <h2 className="text-lg font-bold text-brand-navy">
                What type of business are you operating?
              </h2>
              <p className="text-xs text-brand-muted mt-1">
                OrderPilot adapts navigation, fields, and WhatsApp AI behaviors based on your choice.
              </p>
            </div>

            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
              {verticalOptions.map((opt) => {
                const Icon = opt.icon;
                const isSelected = selectedType === opt.id;
                return (
                  <button
                    key={opt.id}
                    type="button"
                    onClick={() => setSelectedType(opt.id)}
                    className={cn(
                      'p-4 rounded-xl border text-left transition-all relative flex flex-col justify-between group',
                      isSelected
                        ? 'border-brand-primary bg-brand-primary-light/40 shadow-sm ring-2 ring-brand-primary/20'
                        : 'border-brand-border bg-white hover:border-brand-border-dark hover:bg-slate-50/50'
                    )}
                  >
                    {opt.popular && (
                      <span className="absolute top-3 right-3 text-[10px] font-bold uppercase tracking-wider px-2 py-0.5 rounded-full bg-brand-primary text-white">
                        Popular
                      </span>
                    )}
                    <div className="flex items-center gap-3 mb-2">
                      <div
                        className={cn(
                          'p-2.5 rounded-lg shrink-0',
                          isSelected
                            ? 'bg-brand-primary text-white'
                            : 'bg-brand-bg text-brand-muted group-hover:text-brand-navy'
                        )}
                      >
                        <Icon className="w-5 h-5" />
                      </div>
                      <h3 className="font-semibold text-brand-navy text-sm">
                        {opt.title}
                      </h3>
                    </div>
                    <p className="text-xs text-brand-muted leading-relaxed">
                      {opt.description}
                    </p>
                  </button>
                );
              })}
            </div>

            <div className="mt-8 flex justify-end">
              <Button
                variant="navy"
                onClick={() => setStep(2)}
                className="gap-2 px-6"
              >
                <span>Continue</span>
                <ArrowRight className="w-4 h-4" />
              </Button>
            </div>
          </Card>
        )}

        {/* STEP 2: BUSINESS INFORMATION */}
        {step === 2 && (
          <Card className="p-6 sm:p-8">
            <div className="mb-6">
              <h2 className="text-lg font-bold text-brand-navy">
                Enter your business contact details
              </h2>
              <p className="text-xs text-brand-muted mt-1">
                This information helps the AI answer customer questions regarding your location and hours.
              </p>
            </div>

            <div className="space-y-4">
              <div className="space-y-1.5">
                <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate">
                  Business / Brand Name
                </label>
                <Input
                  value={businessName}
                  onChange={(e) => setBusinessName(e.target.value)}
                  placeholder="e.g. Burger House Hyd"
                  required
                />
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div className="space-y-1.5">
                  <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate">
                    City
                  </label>
                  <Input
                    value={city}
                    onChange={(e) => setCity(e.target.value)}
                    placeholder="Hyderabad"
                    required
                  />
                </div>

                <div className="space-y-1.5">
                  <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate">
                    Area / Neighborhood
                  </label>
                  <select
                    value={area}
                    onChange={(e) => setArea(e.target.value)}
                    className="flex h-10 w-full rounded-lg border border-brand-border bg-white px-3 py-2 text-sm text-brand-slate focus:border-brand-primary focus:ring-2 focus:ring-brand-primary/15 outline-none"
                  >
                    {hyderabadAreas.map((a) => (
                      <option key={a} value={a}>
                        {a}
                      </option>
                    ))}
                  </select>
                </div>
              </div>

              <div className="space-y-1.5">
                <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate">
                  WhatsApp Business Number
                </label>
                <div className="relative flex items-center">
                  <span className="absolute left-3.5 text-sm font-semibold text-brand-muted pointer-events-none">
                    +92
                  </span>
                  <Input
                    type="tel"
                    value={phone}
                    onChange={(e) => setPhone(e.target.value)}
                    className="pl-13"
                    placeholder="300 1234567"
                    required
                  />
                </div>
                <p className="text-[11px] text-brand-muted">
                  The primary WhatsApp line your AI assistant will respond on.
                </p>
              </div>
            </div>

            <div className="mt-8 flex justify-between">
              <Button variant="outline" onClick={() => setStep(1)} className="gap-2">
                <ArrowLeft className="w-4 h-4" />
                <span>Back</span>
              </Button>
              <Button variant="navy" onClick={() => setStep(3)} className="gap-2 px-6">
                <span>Next Step</span>
                <ArrowRight className="w-4 h-4" />
              </Button>
            </div>
          </Card>
        )}

        {/* STEP 3: CATEGORY-SPECIFIC OPERATIONAL SETUP */}
        {step === 3 && (
          <Card className="p-6 sm:p-8">
            <div className="mb-6">
              <h2 className="text-lg font-bold text-brand-navy">
                {selectedType === 'restaurant'
                  ? 'Restaurant Operations Setup'
                  : `${selectedType.toUpperCase()} Operations Setup`}
              </h2>
              <p className="text-xs text-brand-muted mt-1">
                Configure your order fulfillment settings and sample inventory.
              </p>
            </div>

            <div className="space-y-5">
              <div className="space-y-1.5">
                <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate">
                  Cuisine / Category Focus
                </label>
                <Input
                  value={cuisine}
                  onChange={(e) => setCuisine(e.target.value)}
                  placeholder="e.g. Burgers, Steaks & Fast Food"
                />
              </div>

              <div className="space-y-1.5">
                <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate">
                  Average Preparation Time (Minutes)
                </label>
                <div className="flex items-center gap-3">
                  {[15, 20, 30, 45].map((mins) => (
                    <button
                      key={mins}
                      type="button"
                      onClick={() => setPrepTime(mins)}
                      className={cn(
                        'px-4 py-2 rounded-lg border text-sm font-semibold transition-colors',
                        prepTime === mins
                          ? 'bg-brand-primary text-white border-brand-primary'
                          : 'bg-white border-brand-border text-brand-slate hover:bg-brand-bg'
                      )}
                    >
                      {mins} mins
                    </button>
                  ))}
                </div>
              </div>

              <div className="pt-2">
                <label className="block text-xs font-semibold uppercase tracking-wider text-brand-slate mb-2">
                  Enabled Service Channels
                </label>
                <div className="grid grid-cols-3 gap-3">
                  <label className="flex items-center gap-2 p-3 rounded-xl border border-brand-border bg-white cursor-pointer select-none">
                    <input
                      type="checkbox"
                      checked={delivery}
                      onChange={(e) => setDelivery(e.target.checked)}
                      className="rounded border-brand-border text-brand-primary focus:ring-brand-primary/20"
                    />
                    <span className="text-xs font-semibold text-brand-slate">Delivery</span>
                  </label>
                  <label className="flex items-center gap-2 p-3 rounded-xl border border-brand-border bg-white cursor-pointer select-none">
                    <input
                      type="checkbox"
                      checked={takeaway}
                      onChange={(e) => setTakeaway(e.target.checked)}
                      className="rounded border-brand-border text-brand-primary focus:ring-brand-primary/20"
                    />
                    <span className="text-xs font-semibold text-brand-slate">Takeaway</span>
                  </label>
                  <label className="flex items-center gap-2 p-3 rounded-xl border border-brand-border bg-white cursor-pointer select-none">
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

              {/* Sample Data Toggle */}
              <div className="p-4 rounded-xl bg-brand-primary-light/40 border border-brand-primary/20 flex items-center justify-between mt-4">
                <div className="flex items-center gap-3">
                  <Sparkles className="w-5 h-5 text-brand-primary shrink-0" />
                  <div>
                    <h4 className="text-xs font-bold text-brand-navy">
                      Load Hyderabad Fast Food Sample Menu
                    </h4>
                    <p className="text-[11px] text-brand-muted">
                      Pre-populates smash burgers, loaded fries & drinks with full AI structured fields.
                    </p>
                  </div>
                </div>
                <input
                  type="checkbox"
                  checked={loadSampleMenu}
                  onChange={(e) => setLoadSampleMenu(e.target.checked)}
                  className="h-4 w-4 rounded border-brand-border text-brand-primary focus:ring-brand-primary/20"
                />
              </div>
            </div>

            <div className="mt-8 flex justify-between">
              <Button variant="outline" onClick={() => setStep(2)} className="gap-2">
                <ArrowLeft className="w-4 h-4" />
                <span>Back</span>
              </Button>
              <Button variant="navy" onClick={() => setStep(4)} className="gap-2 px-6">
                <span>Finalize Workspace</span>
                <ArrowRight className="w-4 h-4" />
              </Button>
            </div>
          </Card>
        )}

        {/* STEP 4: WORKSPACE READY */}
        {step === 4 && (
          <Card className="p-8 sm:p-10 text-center">
            <div className="w-16 h-16 rounded-full bg-status-success-bg text-status-success flex items-center justify-center mx-auto mb-5">
              <CheckCircle2 className="w-9 h-9" />
            </div>

            <h2 className="text-2xl font-bold text-brand-navy tracking-tight mb-2">
              Your OrderPilot Workspace is Ready!
            </h2>
            <p className="text-sm text-brand-muted max-w-md mx-auto mb-6">
              We have initialized your operating environment for <span className="font-semibold text-brand-slate">{businessName}</span> in <span className="font-semibold text-brand-slate">{area}, {city}</span>.
            </p>

            {/* Config Summary Card */}
            <div className="p-4 rounded-xl border border-brand-border bg-brand-bg/50 max-w-md mx-auto text-left mb-8 space-y-2.5">
              <div className="flex items-center justify-between text-xs">
                <span className="text-brand-muted">Vertical Mode:</span>
                <span className="font-semibold text-brand-navy capitalize">{selectedType} Operations</span>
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

            <Button
              variant="default"
              size="lg"
              onClick={handleFinish}
              className="w-full max-w-md h-12 text-base font-bold shadow-md hover:shadow-lg"
            >
              Launch OrderPilot Workspace
            </Button>
          </Card>
        )}
      </div>
    </div>
  );
}
