/**
 * OrderPilot HTTP Client
 * Lightweight wrapper around native fetch with business/auth context.
 */

const API_BASE = (import.meta as any).env?.VITE_API_URL || '/api/v1';

export class ApiError extends Error {
  status: number;
  code?: string;
  details?: unknown;

  constructor(message: string, status: number, code?: string, details?: unknown) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.code = code;
    this.details = details;
  }
}

/**
 * Resolves trusted OrderPilot API origins based on environment configuration
 * and browser origin context without hardcoded hostnames.
 */
export function getTrustedApiOrigins(): string[] {
  const origins = new Set<string>();
  const apiBase = (import.meta as any).env?.VITE_API_URL || '';
  if (apiBase && (apiBase.startsWith('http://') || apiBase.startsWith('https://'))) {
    try {
      origins.add(new URL(apiBase).origin.toLowerCase());
    } catch {
      // ignore invalid URL
    }
  }

  if (typeof window !== 'undefined' && window.location?.origin && window.location.origin !== 'null') {
    origins.add(window.location.origin.toLowerCase());
  }

  return Array.from(origins);
}

/**
 * Validates whether a target URL belongs to a trusted OrderPilot API origin.
 * Relative URLs (starting with '/' but not '//') are always same-origin and trusted.
 */
export function isTrustedApiUrl(url?: string | null): boolean {
  if (!url || typeof url !== 'string') return false;

  const trimmed = url.trim();
  if (!trimmed) return false;

  // Protocol-relative URLs (e.g. '//evil.com' or '/\evil.com') are untrusted
  if (trimmed.startsWith('//') || trimmed.startsWith('/\\')) return false;

  // Root-relative paths are same-origin / trusted
  if (trimmed.startsWith('/')) return true;

  try {
    const parsed = new URL(trimmed);
    if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
      return false;
    }
    const trustedOrigins = getTrustedApiOrigins();
    return trustedOrigins.includes(parsed.origin.toLowerCase());
  } catch {
    return false;
  }
}

export async function apiClient<T>(
  endpoint: string,
  options: RequestInit = {}
): Promise<T> {
  const businessId = localStorage.getItem('orderpilot_business_id');

  const isFormData = options.body instanceof FormData;

  const headers: Record<string, string> = {
    ...(isFormData ? {} : { 'Content-Type': 'application/json' }),
    'Accept': 'application/json',
    // A header a plain HTML form cannot send: the API only honours the session cookie for state changes when it is present (CSRF defence).
    'X-Requested-With': 'XMLHttpRequest',
    ...(options.headers as Record<string, string> || {}),
  };

  if (businessId) {
    headers['X-Business-Id'] = businessId;
  }

  const url = endpoint.startsWith('http')
    ? endpoint
    : `${API_BASE}${endpoint.startsWith('/') ? endpoint : `/${endpoint}`}`;

  const response = await fetch(url, {
    credentials: 'include',
    ...options,
    headers,
  });

  if (!response.ok) {
    const errorData = await response.json().catch(() => ({ message: response.statusText }));
    
    // Support both API response envelope { error: { message, details } } and standard Laravel { message, errors }
    const errObj = errorData?.error || errorData;
    let message = errObj?.message || errorData?.message;

    const details = errObj?.details || errorData?.errors;
    if (details && typeof details === 'object') {
      const fieldKeys = Object.keys(details);
      if (fieldKeys.length > 0) {
        const firstErrorList = details[fieldKeys[0]];
        // Only a list of sentences is a field error; structured details (e.g. the blockers of a table close) keep the server's own message.
        if (Array.isArray(firstErrorList) && firstErrorList.length > 0 && typeof firstErrorList[0] === 'string') {
          message = firstErrorList[0];
        } else if (typeof firstErrorList === 'string') {
          message = firstErrorList;
        }
      }
    }

    if (!message || message === 'The given data was invalid.') {
      message = `Request failed (${response.status}). Please check your inputs and try again.`;
    }

    const isImpersonating = typeof window !== 'undefined' && localStorage.getItem('orderpilot_impersonating_from_admin') === 'true';
    const isAuthEndpoint = endpoint.includes('/auth/login') || endpoint.includes('/auth/signup');
    // TRIAL_EXPIRED is deliberately not terminal: a prepaid restaurant keeps its session after the trial ends, and a weekly
    // restaurant that is locked out gets an error screen (retry / sign out) instead of a silent logout.
    const TERMINAL_AUTH_CODES = [
      'BUSINESS_SUSPENDED',
      'REGISTRATION_PENDING',
      'REGISTRATION_REJECTED',
      'FORBIDDEN_WORKSPACE',
      'EMAIL_VERIFICATION_REQUIRED',
    ];

    const errCode = errObj?.code || errorData?.code || errorData?.error?.code;
    const isTerminalAuthError =
      response.status === 401 ||
      (response.status === 403 && TERMINAL_AUTH_CODES.includes(errCode));

    if (!isImpersonating && !isAuthEndpoint && isTerminalAuthError) {
      localStorage.removeItem('orderpilot_session_active');
      localStorage.removeItem('orderpilot_token');
      localStorage.removeItem('orderpilot_business_id');
      localStorage.removeItem('orderpilot_impersonating_from_admin');
      localStorage.removeItem('orderpilot_impersonated_business_name');
      if (typeof window !== 'undefined' && !window.location.pathname.startsWith('/login') && !window.location.pathname.startsWith('/admin')) {
        window.location.href = `/login?error=${encodeURIComponent(message || 'Your session or business access is invalid.')}`;
      }
    }

    throw new ApiError(message, response.status, errObj?.code, details);
  }

  return response.json();
}

/** Authenticated binary fetch for private, streamed API resources. */
export async function apiBlob(endpoint: string, options: RequestInit = {}): Promise<Blob> {
  const businessId = localStorage.getItem('orderpilot_business_id');
  const token = localStorage.getItem('orderpilot_token');

  const trimmedEndpoint = (endpoint || '').trim();
  // Protocol-relative URLs are untrusted external network paths
  if (trimmedEndpoint.startsWith('//') || trimmedEndpoint.startsWith('/\\')) {
    throw new ApiError('Untrusted API origin: authenticated binary request rejected.', 400, 'UNTRUSTED_ORIGIN');
  }

  let cleanEndpoint = trimmedEndpoint;
  if (!cleanEndpoint.startsWith('http') && API_BASE.endsWith('/api/v1') && cleanEndpoint.startsWith('/api/v1/')) {
    cleanEndpoint = cleanEndpoint.substring('/api/v1'.length);
  }

  const url = cleanEndpoint.startsWith('http')
    ? cleanEndpoint
    : `${API_BASE}${cleanEndpoint.startsWith('/') ? cleanEndpoint : `/${cleanEndpoint}`}`;

  // Defense-in-depth: Never forward authentication credentials to untrusted external origins
  if (!isTrustedApiUrl(url)) {
    throw new ApiError('Untrusted API origin: authenticated binary request rejected.', 400, 'UNTRUSTED_ORIGIN');
  }

  const headers: Record<string, string> = {
    Accept: '*/*',
    'X-Requested-With': 'XMLHttpRequest',
    ...(businessId ? { 'X-Business-Id': businessId } : {}),
    ...(token && !((options.headers as Record<string, string>)?.Authorization) ? { Authorization: `Bearer ${token}` } : {}),
    ...(options.headers as Record<string, string> || {}),
  };

  const response = await fetch(url, { credentials: 'include', ...options, headers });
  if (!response.ok) {
    const errorData = await response.json().catch(() => ({ message: response.statusText }));
    const errObj = errorData?.error || errorData;
    const message = errObj?.message || errorData?.message || `Request failed (${response.status}). Please try again.`;
    const errCode = errObj?.code || errorData?.code || errorData?.error?.code;
    const terminalCodes = ['BUSINESS_SUSPENDED', 'REGISTRATION_PENDING', 'REGISTRATION_REJECTED', 'FORBIDDEN_WORKSPACE'];
    const isImpersonating = typeof window !== 'undefined' && localStorage.getItem('orderpilot_impersonating_from_admin') === 'true';
    const isAuthEndpoint = endpoint.includes('/auth/login') || endpoint.includes('/auth/signup');
    if (!isImpersonating && !isAuthEndpoint && (response.status === 401 || (response.status === 403 && terminalCodes.includes(errCode)))) {
      localStorage.removeItem('orderpilot_session_active');
      localStorage.removeItem('orderpilot_token');
      localStorage.removeItem('orderpilot_business_id');
      localStorage.removeItem('orderpilot_impersonating_from_admin');
      localStorage.removeItem('orderpilot_impersonated_business_name');
      if (typeof window !== 'undefined' && !window.location.pathname.startsWith('/login') && !window.location.pathname.startsWith('/admin')) {
        window.location.href = `/login?error=${encodeURIComponent(message)}`;
      }
    }
    throw new ApiError(message, response.status, errCode, errObj?.details || errorData?.errors);
  }
  return response.blob();
}
