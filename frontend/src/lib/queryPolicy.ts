export function getHttpStatus(error: unknown): number | undefined {
  return typeof error === 'object' && error !== null && 'status' in error
    ? Number((error as { status?: unknown }).status)
    : undefined;
}

export function shouldRetryQuery(failureCount: number, error: unknown): boolean {
  const status = getHttpStatus(error);
  if (status === 401 || status === 403 || status === 422) return false;
  return failureCount < 1;
}

export function retryDelay(attemptIndex: number): number {
  return Math.min(1000 * 2 ** attemptIndex, 30_000);
}

export function whatsappPollingInterval(
  status: string | undefined,
  queryStatus: string
): number | false {
  if (queryStatus === 'error' || !status) return false;
  if (status === 'connecting' || status === 'qr_ready' || status === 'reconnecting') return 3_000;
  if (status === 'connected') return 60_000;
  return false;
}
