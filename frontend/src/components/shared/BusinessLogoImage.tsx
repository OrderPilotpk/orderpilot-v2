import { useState, type ReactNode } from 'react';

interface BusinessLogoImageProps {
  src?: string | null;
  alt: string;
  className?: string;
  /** Shown when there is no logo, or the logo fails to load (never a broken-image icon with the name as text). */
  fallback: ReactNode;
}

export function BusinessLogoImage({ src, alt, className, fallback }: BusinessLogoImageProps) {
  // Remember which address failed, so a newly uploaded logo gets a fresh try.
  const [failedSrc, setFailedSrc] = useState<string | null>(null);

  if (!src || failedSrc === src) return <>{fallback}</>;

  return <img src={src} alt={alt} className={className} onError={() => setFailedSrc(src)} />;
}
