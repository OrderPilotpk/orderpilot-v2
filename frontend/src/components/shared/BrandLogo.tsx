import { cn } from '../../lib/utils';

/**
 * The OrderPilot logo. The light one (dark text) is shown on the normal light theme; the dark-mode one (white text) takes its place
 * when the page is in dark mode, i.e. when an ancestor (normally <html>) has the `dark` class (Tailwind's class strategy). It does
 * NOT follow the phone's own dark setting by itself: on a light page a white-text logo would be invisible.
 */
export function BrandLogo({ className }: { className?: string }) {
  return (
    <>
      <img src="/brand/logo.png" alt="OrderPilot" className={cn('object-contain dark:hidden', className)} data-brand-logo="light" />
      <img src="/brand/logo-dark.png" alt="" aria-hidden="true" className={cn('hidden object-contain dark:block', className)} data-brand-logo="dark" />
    </>
  );
}
