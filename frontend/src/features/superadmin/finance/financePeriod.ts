export function getFinancePeriodRange(
  period: string,
  customStart = '',
  customEnd = ''
): { period_start: string; period_end: string; label: string } {
  if (period === 'custom' && customStart && customEnd) {
    const start = new Date(`${customStart}T00:00:00Z`);
    const endDate = new Date(`${customEnd}T00:00:00Z`);
    endDate.setUTCDate(endDate.getUTCDate() + 1);
    return {
      period_start: start.toISOString(),
      period_end: endDate.toISOString(),
      label: `${customStart} to ${customEnd}`,
    };
  }
  const now = new Date();
  const monthOffset = period === 'previous' ? -1 : 0;
  const start = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() + monthOffset, 1));
  const end = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() + monthOffset + 1, 1));
  const monthName = start.toLocaleString('en-US', { month: 'long', year: 'numeric', timeZone: 'UTC' });
  return {
    period_start: start.toISOString(),
    period_end: end.toISOString(),
    label: period === 'previous' ? `Previous Month (${monthName})` : `Current Month (${monthName})`,
  };
}
