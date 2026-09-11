import { Link, useNavigate } from 'react-router-dom';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { signupSchema, SignupFormData } from '../../lib/validations';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Card } from '../../components/ui/card';

export function SignupPage() {
  const navigate = useNavigate();

  const {
    register,
    handleSubmit,
    formState: { errors, isSubmitting },
  } = useForm<SignupFormData>({
    resolver: zodResolver(signupSchema),
    defaultValues: {
      name: 'Ali Raza',
      email: 'ali@burgerhousehyd.pk',
      phone: '300 1234567',
      password: 'password123',
      agreeTerms: true,
    },
  });

  const onSubmit = (_data: SignupFormData) => {
    navigate('/onboarding');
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
              Start your OrderPilot trial
            </h1>
            <p className="text-sm text-brand-muted">
              Automate orders & WhatsApp communications in minutes
            </p>
          </header>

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
                  className="pl-13"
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
              <Input
                id="password"
                type="password"
                placeholder="At least 8 characters"
                {...register('password')}
              />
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
                className="w-full h-11 text-sm font-semibold"
              >
                Continue to Onboarding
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
