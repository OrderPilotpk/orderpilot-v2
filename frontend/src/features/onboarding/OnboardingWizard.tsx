import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { ArrowLeft, Loader2 } from 'lucide-react';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { useWorkspaceStore } from '../../store/workspace.store';
import { workspaceApi } from '../../api/workspace.api';
import { AuthField, AuthNotice, AuthShell } from '../auth/AuthShell';

// Business type is fixed as 'restaurant' until other verticals are ready.
const BUSINESS_TYPE = 'restaurant' as const;

type Step = 1 | 2;

const STEP_TITLES: Record<Step, string> = {
  1: 'Your restaurant details',
  2: 'Check and finish',
};

/**
 * First run after sign-up: two real steps. Step 1 collects what is saved (name, city, area, WhatsApp number); step 2 shows
 * it back before saving. Delivery, pick-up, dine-in, hours and preparation time are set later in Settings, so they are not
 * asked here (earlier versions asked for them and never saved them).
 */
export function OnboardingWizard() {
  const navigate = useNavigate();
  const { currentWorkspace, currentUser, setWorkspace, setVertical } = useWorkspaceStore();

  const [step, setStep] = useState<Step>(1);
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
  const [fieldErrors, setFieldErrors] = useState<Partial<Record<'businessName' | 'city' | 'area' | 'phone', string>>>({});
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [errorMessage, setErrorMessage] = useState<string | null>(null);

  const validateDetails = () => {
    const next: typeof fieldErrors = {};
    if (!businessName.trim()) next.businessName = 'Add your restaurant name.';
    if (!city.trim()) next.city = 'Add your city.';
    if (!area.trim()) next.area = 'Add your area or neighbourhood.';
    if (!phone.trim()) next.phone = 'Add the WhatsApp number customers order on.';
    setFieldErrors(next);
    const first = Object.keys(next)[0];
    if (first) document.getElementById(`onboarding-${first}`)?.focus();
    return !first;
  };

  const handleFinish = async () => {
    setIsSubmitting(true);
    setErrorMessage(null);

    const formattedPhone = phone ? `+92 ${phone}` : '';

    try {
      const updated = await workspaceApi.updateWorkspace({
        name: businessName,
        city,
        area,
        phone: formattedPhone,
        whatsappPhone: formattedPhone,
        vertical: BUSINESS_TYPE,
      });

      setVertical(BUSINESS_TYPE);
      setWorkspace({ ...updated });

      navigate('/dashboard');
    } catch (err: any) {
      setErrorMessage(err.message || 'We could not save your details. Check your connection and try again.');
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
    <AuthShell
      title={STEP_TITLES[step]}
      description={(
        <span>
          <span className="font-medium text-ink" data-testid="onboarding-progress">Step {step} of 2</span>
          {step === 1 ? '. Your assistant uses these to answer customers.' : '. Saving takes you to your dashboard.'}
        </span>
      )}
      width="wide"
    >
      {step === 1 && (
        <form
          className="space-y-5"
          noValidate
          onSubmit={(e) => {
            e.preventDefault();
            if (validateDetails()) setStep(2);
          }}
        >
          <AuthField id="onboarding-businessName" label="Restaurant name" required error={fieldErrors.businessName}>
            {(describedBy, invalid) => (
              <Input id="onboarding-businessName" value={businessName} onChange={(e) => setBusinessName(e.target.value)} placeholder="Burger House Hyderabad" aria-describedby={describedBy} aria-invalid={invalid || undefined} />
            )}
          </AuthField>
          <div className="grid grid-cols-1 gap-5 sm:grid-cols-2">
            <AuthField id="onboarding-city" label="City" required error={fieldErrors.city}>
              {(describedBy, invalid) => (
                <Input id="onboarding-city" value={city} onChange={(e) => setCity(e.target.value)} placeholder="Hyderabad" autoComplete="address-level2" aria-describedby={describedBy} aria-invalid={invalid || undefined} />
              )}
            </AuthField>
            <AuthField id="onboarding-area" label="Area" required error={fieldErrors.area}>
              {(describedBy, invalid) => (
                <Input id="onboarding-area" value={area} onChange={(e) => setArea(e.target.value)} placeholder="Latifabad Unit 7" aria-describedby={describedBy} aria-invalid={invalid || undefined} />
              )}
            </AuthField>
          </div>
          <AuthField id="onboarding-phone" label="WhatsApp number" required help="The number customers message to order." error={fieldErrors.phone}>
            {(describedBy, invalid) => (
              <div className="relative flex items-center">
                <span className="pointer-events-none absolute left-3.5 text-base text-ink-muted" aria-hidden="true">+92</span>
                <Input id="onboarding-phone" type="tel" inputMode="tel" value={phone} onChange={(e) => setPhone(e.target.value)} className="pl-14" placeholder="300 1234567" aria-describedby={describedBy} aria-invalid={invalid || undefined} />
              </div>
            )}
          </AuthField>
          <div className="flex flex-col-reverse gap-3 pt-1 sm:flex-row sm:justify-between">
            <Button type="button" variant="outline" onClick={handleBackToSignup} className="h-11 gap-2">
              <ArrowLeft className="h-4 w-4" aria-hidden="true" />
              Back to sign-up
            </Button>
            <Button type="submit" className="h-11 px-6">Continue</Button>
          </div>
        </form>
      )}

      {step === 2 && (
        <div className="space-y-5">
          <dl className="divide-y divide-line rounded-lg border border-line text-base" data-testid="onboarding-review">
            {[
              ['Restaurant', businessName],
              ['Location', [area, city].filter(Boolean).join(', ')],
              ['WhatsApp number', `+92 ${phone}`],
            ].map(([label, value]) => (
              <div key={label} className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-0.5 px-4 py-3">
                <dt className="text-ink-muted">{label}</dt>
                <dd className="font-medium text-ink">{value}</dd>
              </div>
            ))}
          </dl>
          <p className="text-sm text-ink-muted">
            Opening hours, delivery areas and fees, pick-up and dine-in are set in Settings once you are in.
          </p>
          {errorMessage && <AuthNotice tone="danger" testId="onboarding-error">{errorMessage}</AuthNotice>}
          <div className="flex flex-col-reverse gap-3 sm:flex-row sm:justify-between">
            <Button type="button" variant="outline" onClick={() => setStep(1)} disabled={isSubmitting} className="h-11 gap-2">
              <ArrowLeft className="h-4 w-4" aria-hidden="true" />
              Edit details
            </Button>
            <Button onClick={handleFinish} disabled={isSubmitting} className="h-11 gap-2 px-6">
              {isSubmitting && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />}
              {isSubmitting ? 'Saving…' : 'Save and open dashboard'}
            </Button>
          </div>
        </div>
      )}
    </AuthShell>
  );
}
