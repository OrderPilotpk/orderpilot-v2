import { LoaderCircleIcon, UtensilsCrossedIcon } from "lucide-react"

import { Button } from "@/components/ui/button"
import {
  Card,
  CardContent,
  CardDescription,
  CardHeader,
  CardTitle,
} from "@/components/ui/card"
import { cn } from "@/lib/utils"

const DEFAULT_BACKGROUND_IMAGE =
  "https://images.unsplash.com/photo-1517248135467-4c7edcad34c4?auto=format&fit=crop&w=1600&q=80"

type LoginMethod = "google" | "facebook" | "guest"

type CustomerWebLoginPageProps = {
  restaurantName?: string
  restaurantLogoUrl?: string | null
  backgroundImageUrl?: string
  loadingMethod?: LoginMethod | null
  privacyPolicyHref?: string
  termsOfServiceHref?: string
  supportHref?: string
  onGoogleLogin?: () => void
  onFacebookLogin?: () => void
  onContinueAsGuest?: () => void
  className?: string
}

function GoogleIcon() {
  return (
    <svg aria-hidden="true" className="size-5" viewBox="0 0 24 24">
      <path
        d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09Z"
        fill="#4285F4"
      />
      <path
        d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23Z"
        fill="#34A853"
      />
      <path
        d="M5.84 14.09A6.4 6.4 0 0 1 5.49 12c0-.73.13-1.43.35-2.09V7.07H2.18A10.99 10.99 0 0 0 1 12c0 1.78.43 3.45 1.18 4.93l3.66-2.84Z"
        fill="#FBBC05"
      />
      <path
        d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.07l3.66 2.84c.87-2.6 3.3-4.53 6.16-4.53Z"
        fill="#EA4335"
      />
    </svg>
  )
}

function FacebookIcon() {
  return (
    <svg aria-hidden="true" className="size-5 fill-current" viewBox="0 0 24 24">
      <path d="M24 12.073c0-6.627-5.373-12-12-12s-12 5.373-12 12c0 5.99 4.388 10.954 10.125 11.854v-8.385H7.078v-3.47h3.047V9.43c0-3.007 1.792-4.669 4.533-4.669 1.312 0 2.686.235 2.686.235v2.953H15.83c-1.491 0-1.956.925-1.956 1.874v2.25h3.328l-.532 3.47h-2.796v8.385C19.612 23.027 24 18.062 24 12.073Z" />
    </svg>
  )
}

function LoadingIcon() {
  return <LoaderCircleIcon aria-hidden="true" className="size-5 animate-spin" />
}

export function CustomerWebLoginPage({
  restaurantName = "Restaurant",
  restaurantLogoUrl,
  backgroundImageUrl = DEFAULT_BACKGROUND_IMAGE,
  loadingMethod = null,
  privacyPolicyHref = "/privacy-policy",
  termsOfServiceHref = "/terms-of-service",
  supportHref = "/support",
  onGoogleLogin,
  onFacebookLogin,
  onContinueAsGuest,
  className,
}: CustomerWebLoginPageProps) {
  const isLoading = loadingMethod !== null

  return (
    <div
      className={cn(
        "relative isolate flex min-h-svh flex-col overflow-hidden bg-slate-950 font-sans text-slate-950",
        className,
      )}
    >
      <div aria-hidden="true" className="absolute inset-0 -z-20">
        <img alt="" className="size-full object-cover" src={backgroundImageUrl} />
      </div>
      <div aria-hidden="true" className="absolute inset-0 -z-10 bg-black/50" />

      <main className="flex flex-1 items-center justify-center px-4 py-8 sm:px-6 sm:py-12">
        <Card className="relative w-full max-w-md gap-0 overflow-hidden rounded-2xl border border-white/25 bg-white/92 py-0 shadow-2xl backdrop-blur-md supports-[backdrop-filter]:bg-white/88">
          <div aria-hidden="true" className="h-1.5 w-full bg-[#196E19]" />

          <CardHeader className="flex flex-col items-center gap-0 px-6 pb-0 pt-8 text-center sm:px-8 sm:pt-10">
            <div className="mb-4 flex size-16 items-center justify-center overflow-hidden rounded-full bg-[#bfeec6] text-[#196E19] ring-1 ring-[#196E19]/10">
              {restaurantLogoUrl ? (
                <img
                  alt={`${restaurantName} logo`}
                  className="size-full object-cover"
                  src={restaurantLogoUrl}
                />
              ) : (
                <UtensilsCrossedIcon aria-hidden="true" className="size-8" />
              )}
            </div>

            <CardTitle className="text-2xl font-semibold tracking-tight text-[#141e17] sm:text-[30px] sm:leading-[38px]">
              Welcome to {restaurantName}
            </CardTitle>
            <CardDescription className="mt-2 max-w-sm text-base leading-6 text-[#40493c]">
              Log in to track your orders and earn rewards.
            </CardDescription>
          </CardHeader>

          <CardContent className="space-y-4 px-6 pb-8 pt-8 sm:px-8 sm:pb-10">
            <Button
              className="h-12 w-full rounded-lg border-[#707a6b] bg-white text-sm font-semibold text-[#141e17] shadow-none hover:border-[#196E19]/50 hover:bg-[#ebf7eb] hover:text-[#141e17] active:scale-[0.99]"
              disabled={isLoading}
              onClick={onGoogleLogin}
              type="button"
              variant="outline"
            >
              {loadingMethod === "google" ? <LoadingIcon /> : <GoogleIcon />}
              {loadingMethod === "google"
                ? "Connecting to Google..."
                : "Continue with Google"}
            </Button>

            <Button
              className="h-12 w-full rounded-lg bg-[#1877F2] text-sm font-semibold text-white shadow-sm hover:bg-[#166fe5] active:scale-[0.99]"
              disabled={isLoading}
              onClick={onFacebookLogin}
              type="button"
            >
              {loadingMethod === "facebook" ? <LoadingIcon /> : <FacebookIcon />}
              {loadingMethod === "facebook"
                ? "Connecting to Facebook..."
                : "Continue with Facebook"}
            </Button>

            <p className="px-2 text-center text-sm italic leading-5 text-[#40493c]/80">
              Social login takes just seconds. No passwords to remember and
              instant access to your favorites.
            </p>

            <div aria-hidden="true" className="flex items-center gap-4 py-2">
              <span className="h-px flex-1 bg-[#bfcab8]" />
              <span className="text-xs font-medium uppercase tracking-[0.18em] text-[#707a6b]">
                or
              </span>
              <span className="h-px flex-1 bg-[#bfcab8]" />
            </div>

            <Button
              className="h-12 w-full rounded-lg border-[#196E19]/25 bg-[#ebf7eb] text-sm font-semibold text-[#196E19] shadow-none hover:border-[#196E19] hover:bg-[#bfeec6]/60 active:scale-[0.99]"
              disabled={isLoading}
              onClick={onContinueAsGuest}
              type="button"
              variant="outline"
            >
              {loadingMethod === "guest" && <LoadingIcon />}
              {loadingMethod === "guest" ? "Opening menu..." : "Continue as Guest"}
            </Button>
          </CardContent>
        </Card>
      </main>

      <footer className="flex flex-wrap items-center justify-center gap-x-8 gap-y-3 px-4 pb-[max(1rem,env(safe-area-inset-bottom))] text-center">
        <a
          className="text-xs font-medium text-white/80 transition-colors hover:text-white focus-visible:rounded-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white/80"
          href={privacyPolicyHref}
        >
          Privacy Policy
        </a>
        <a
          className="text-xs font-medium text-white/80 transition-colors hover:text-white focus-visible:rounded-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white/80"
          href={termsOfServiceHref}
        >
          Terms of Service
        </a>
        <a
          className="text-xs font-medium text-white/80 transition-colors hover:text-white focus-visible:rounded-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white/80"
          href={supportHref}
        >
          Support
        </a>
      </footer>
    </div>
  )
}

export type { CustomerWebLoginPageProps, LoginMethod }
