import { Navigate, useSearchParams } from 'react-router-dom';

const ISO_DATE_REGEX = /^\d{4}-\d{2}-\d{2}$/;

function isValidIsoDate(str: string): boolean {
  if (!ISO_DATE_REGEX.test(str)) return false;
  const d = new Date(`${str}T00:00:00Z`);
  if (isNaN(d.getTime())) return false;
  return d.toISOString().slice(0, 10) === str;
}

export function buildCommercialBillingRedirectTarget(search: string | URLSearchParams): string {
  const params = typeof search === 'string' ? new URLSearchParams(search) : search;
  const period = params.get('period');

  if (period === 'current') {
    return '/admin/finance?section=overview&period=current';
  }

  if (period === 'previous') {
    return '/admin/finance?section=overview&period=previous';
  }

  if (period === 'custom') {
    const start = params.get('start');
    const end = params.get('end');
    if (start && end && isValidIsoDate(start) && isValidIsoDate(end) && start < end) {
      return `/admin/finance?section=overview&period=custom&start=${encodeURIComponent(start)}&end=${encodeURIComponent(end)}`;
    }
  }

  return '/admin/finance?section=overview';
}

export function CommercialBillingLegacyRedirect() {
  const [searchParams] = useSearchParams();
  const target = buildCommercialBillingRedirectTarget(searchParams);
  return <Navigate to={target} replace />;
}
