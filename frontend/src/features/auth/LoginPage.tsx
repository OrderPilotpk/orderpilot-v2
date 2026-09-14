import { useState } from 'react';
import { Link, useNavigate, useLocation } from 'react-router-dom';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { AlertCircle, Loader2, Eye, EyeOff, Sparkles } from 'lucide-react';
import { loginSchema, LoginFormData } from '../../lib/validations';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Card } from '../../components/ui/card';
import { authApi } from '../../api/auth.api';
import { useWorkspaceStore } from '../../store/workspace.store';

export function LoginPage() {
  const navigate = useNavigate();
  const location = useLocation();
  const [apiError, setApiError] = useState<string | null>(null);
  const [showPassword, setShowPassword] = useState(false);
  const { setUser, setWorkspace } = useWorkspaceStore();

  const {
    register,
    handleSubmit,
    setValue,
    formState: { errors, isSubmitting },
  } = useForm<LoginFormData>({
    resolver: zodResolver(loginSchema),
    defaultValues: {
      email: '',
      password: '',
      rememberMe: true,
    },
  });

  const fillDemoAccount = () => {
    setValue('email', 'owner@karachispice.com');
    setValue('password', 'Password123!');
  };

  const onSubmit = async (data: LoginFormData) => {
    setApiError(null);
    try {
      const result = await authApi.login(data.email.trim(), data.password);
      setUser(result.user);
      if (result.business) {
        setWorkspace({
          id: result.business.id,
          name: result.business.name,
          vertical: result.business.type,
          currency: result.business.currency,
        });
      }
      const from = (location.state as any)?.from || '/dashboard';
      navigate(from, { replace: true });
    } catch (err: any) {
      setApiError(err.message || 'Login failed. Please check your credentials.');
    }
  };

  return (
    <div className="min-h-screen bg-grid-pattern flex items-center justify-center p-4 sm:p-6 text-brand-slate">
      <main className="w-full max-w-[440px] flex flex-col items-center">
        <Card className="w-full p-7 sm:p-9 relative overflow-hidden border-brand-border shadow-modal rounded-2xl">
          <div className="absolute top-0 left-0 right-0 h-1 bg-gradient-to-r from-emerald-500 via-brand-primary to-teal-500" />

          {/* Header */}
          <header className="flex flex-col items-center text-center mb-7">
            <Link to="/" className="inline-block mb-4 hover:opacity-90 transition-opacity">
              <img
                src="/brand/logo.png"
                alt="OrderPilot"
                className="h-12 w-auto object-contain"
              />
            </Link>
            <h1 className="text-xl sm:text-2xl font-bold tracking-tight text-brand-navy mb-1.5">
              Welcome back to OrderPilot
            </h1>
            <p className="text-sm text-brand-muted">
              Log in to your account to continue
            </p>
          </header>

          {apiError && (
            <div className="p-3 mb-4 rounded-xl bg-red-50 border border-red-200 text-xs text-red-700 font-medium flex items-center gap-2">
              <AlertCircle className="w-4 h-4 text-red-600 shrink-0" />
              <span>{apiError}</span>
            </div>
          )}

          {/* Demo Account Helper */}
          <div className="mb-5 p-3.5 bg-brand-surface rounded-xl border border-brand-border flex items-center justify-between text-xs">
            <div>
              <p className="font-semibold text-brand-navy flex items-center gap-1.5">
                <span className="inline-block w-2 h-2 rounded-full bg-emerald-500 animate-pulse" />
                Demo Credentials
              </p>
              <p className="text-brand-muted font-mono mt-0.5">owner@karachispice.com</p>
            </div>
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={fillDemoAccount}
              className="text-xs h-8 px-3 font-semibold border-brand-primary/30 text-brand-primary hover:bg-brand-primary/10 transition-all flex items-center gap-1.5"
            >
              <Sparkles className="w-3.5 h-3.5 text-brand-primary" />
              <span>Fill Demo</span>
            </Button>
          </div>

          {/* Form */}
          <form onSubmit={handleSubmit(onSubmit)} className="space-y-4">
            <div className="space-y-1.5 text-left">
              <label
                className="block text-xs font-semibold uppercase tracking-wider text-brand-slate"
                htmlFor="email"
              >
                Business Email
              </label>
              <Input
                id="email"
                type="email"
                placeholder="you@business.pk"
                {...register('email')}
              />
              {errors.email && (
                <p className="text-xs text-status-danger">{errors.email.message}</p>
              )}
            </div>

            <div className="space-y-1.5 text-left">
              <div className="flex items-center justify-between">
                <label
                  className="block text-xs font-semibold uppercase tracking-wider text-brand-slate"
                  htmlFor="password"
                >
                  Password
                </label>
                <Link
                  to="/forgot-password"
                  className="text-xs font-medium text-brand-primary hover:text-brand-primary-hover hover:underline"
                >
                  Forgot password?
                </Link>
              </div>
              <div className="relative flex items-center">
                <Input
                  id="password"
                  type={showPassword ? 'text' : 'password'}
                  placeholder="••••••••••••"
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
              {errors.password && (
                <p className="text-xs text-status-danger">{errors.password.message}</p>
              )}
            </div>

            <div className="flex items-center justify-between pt-1">
              <label className="flex items-center text-xs text-brand-muted cursor-pointer select-none">
                <input
                  type="checkbox"
                  {...register('rememberMe')}
                  className="h-4 w-4 rounded border-brand-border text-brand-primary focus:ring-brand-primary/20 mr-2"
                />
                Remember me
              </label>
            </div>

            <div className="pt-2">
              <Button
                type="submit"
                variant="navy"
                disabled={isSubmitting}
                className="w-full h-11 text-sm font-semibold flex items-center justify-center gap-2"
              >
                {isSubmitting && <Loader2 className="w-4 h-4 animate-spin" />}
                <span>{isSubmitting ? 'Signing in...' : 'Log in to Workspace'}</span>
              </Button>
            </div>
          </form>

          {/* Footer Navigation */}
          <div className="mt-6 pt-5 border-t border-brand-border text-center">
            <p className="text-xs text-brand-muted">
              Don't have an OrderPilot account?{' '}
              <Link
                to="/signup"
                className="font-semibold text-brand-primary hover:underline ml-1"
              >
                Create an account
              </Link>
            </p>
          </div>
        </Card>

        {/* Hyderabad Footnote */}
        <p className="mt-6 text-xs text-brand-muted/80 text-center">
          OrderPilot Pakistan • Designed for businesses in Hyderabad & Sindh
        </p>
      </main>
    </div>
  );
}
