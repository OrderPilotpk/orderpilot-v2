import { formatMoney } from '../../../settings/api/aiUsageApi';

export function displayMoney(value: Parameters<typeof formatMoney>[0]) {
  return formatMoney(value).replace(/\bPKR\b/g, 'Rs');
}

export function labelize(value: string | null | undefined) {
  if (!value) return 'Not configured';
  return value.replace(/_/g, ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());
}

const pricingLabels: Record<string, string> = {
  input_text_per_million: 'Input text',
  input_audio_per_million: 'Input audio',
  output_per_million: 'Output',
  cached_input_per_million: 'Cached input',
  input_per_million: 'Input',
};

export function pricingRows(pricing: Record<string, string | number | null>) {
  return Object.entries(pricing)
    .filter(([, value]) => value !== null && value !== '')
    .map(([key, value]) => ({ label: pricingLabels[key] || labelize(key), value: String(value) }));
}
