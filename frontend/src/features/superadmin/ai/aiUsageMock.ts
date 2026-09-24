export type AiProviderMode = 'Managed' | 'Business API';
export type AiBillingType = 'Prepaid' | 'Postpaid';
export type AiBusinessStatus = 'Healthy' | 'Alert' | 'Paused' | 'Over Limit' | 'API Error';

export interface AiBusinessUsage {
  id: string;
  name: string;
  type: string;
  mode: AiProviderMode;
  model: string;
  billingType: AiBillingType;
  requests: number;
  tokens: number;
  cost: number;
  budget: number;
  lastUsed: string;
  status: AiBusinessStatus;
}

export interface AiModel {
  id: string;
  name: string;
  slug: string;
  tier: string;
  status: string;
  enabled: boolean;
  isDefault: boolean;
  version: string;
  effectiveFrom: string;
  inputPrice: string;
  outputPrice: string;
  audioPrice: string;
  notes: string;
}

export interface AiStatement {
  id: string;
  business: string;
  type: string;
  billingType: AiBillingType;
  usage: string;
  currentCost: string;
  providerCost: string;
  serviceFee: string;
  billableTotal: string;
  budget: string;
  balance: string;
  statementStatus: string;
  paymentStatus: string;
  action: string;
}

export const aiUsageMock = {
  summary: {
    totalCost: 'Rs 342,180',
    totalTokens: '1.31M',
    activeBusinesses: '24',
    requests: '42,891',
    failedRequests: '1,243',
    responseTime: '1.8s',
  },
  dailyUsage: [38, 46, 58, 51, 68, 62, 77, 70, 88, 81, 92, 76, 84, 98, 86, 104, 95, 112, 101, 118, 108, 126, 119, 134, 128, 141, 147, 155, 181, 215] as number[],
  alerts: [
    { title: 'Budget nearing limit', description: '3 businesses are above 80% of their budget.', count: '3 businesses', tone: 'warning' as const },
    { title: 'Failed requests spike', description: 'Failure rate increased to 6.2% this week.', count: '6 businesses', tone: 'danger' as const },
    { title: 'Token usage anomaly', description: 'Unusual token usage detected in 2 businesses.', count: '2 businesses', tone: 'warning' as const },
    { title: 'Invalid Business API key', description: '1 business has an invalid or inactive key.', count: '1 business', tone: 'neutral' as const },
    { title: 'High response time', description: '4 businesses are above the response-time target.', count: '4 businesses', tone: 'warning' as const },
  ],
  businesses: [
    { id: 'urban-bites', name: 'Urban Bites Hyderabad', type: 'Restaurant', mode: 'Managed', model: 'Gemini 3.1 Flash-Lite', billingType: 'Prepaid', requests: 12482, tokens: 421000, cost: 9842, budget: 15000, lastUsed: '2 minutes ago', status: 'Healthy' },
    { id: 'burger-hub', name: 'Burger Hub', type: 'Restaurant', mode: 'Business API', model: 'Gemini 3.1 Flash-Lite', billingType: 'Postpaid', requests: 8921, tokens: 312000, cost: 6218, budget: 10000, lastUsed: '1 hour ago', status: 'Healthy' },
    { id: 'smile-dental', name: 'Smile Dental', type: 'Healthcare', mode: 'Managed', model: 'Gemini 2.0 Flash', billingType: 'Postpaid', requests: 6432, tokens: 201000, cost: 4120, budget: 5000, lastUsed: '3 hours ago', status: 'Alert' },
    { id: 'glow-salon', name: 'Glow Salon', type: 'Beauty & Wellness', mode: 'Business API', model: 'Gemini 3.1 Flash-Lite', billingType: 'Prepaid', requests: 5781, tokens: 189000, cost: 2831, budget: 5000, lastUsed: '5 hours ago', status: 'Healthy' },
    { id: 'quick-mart', name: 'Quick Mart', type: 'Retail', mode: 'Managed', model: 'Gemini 2.0 Flash', billingType: 'Postpaid', requests: 5231, tokens: 162000, cost: 2618, budget: 2500, lastUsed: '6 hours ago', status: 'Over Limit' },
    { id: 'bake-house', name: 'The Bake House', type: 'Bakery', mode: 'Business API', model: 'Gemini 3.1 Flash-Lite', billingType: 'Prepaid', requests: 4044, tokens: 118000, cost: 1892, budget: 3000, lastUsed: '12 hours ago', status: 'Healthy' },
  ] satisfies AiBusinessUsage[],
  models: [
    { id: 'gemini-3.8-flash', name: 'Gemini 3.8 Flash', slug: 'gemini-3.8-flash', tier: 'Premium', status: 'Active', enabled: true, isDefault: false, version: 'v1.0', effectiveFrom: 'Mar 15, 2024', inputPrice: '$0.10', outputPrice: '$0.40', audioPrice: '$1.20', notes: 'Premium model for higher reasoning quality and complex business workflows.' },
    { id: 'gemini-3.7-flash', name: 'Gemini 3.7 Flash', slug: 'gemini-3.7-flash', tier: 'Standard', status: 'Active', enabled: true, isDefault: false, version: 'v1.0', effectiveFrom: 'Mar 1, 2024', inputPrice: '$0.08', outputPrice: '$0.30', audioPrice: '$1.00', notes: 'Balanced model for general-purpose customer conversations.' },
    { id: 'gemini-3.1-flash-lite', name: 'Gemini 3.1 Flash-Lite', slug: 'gemini-3.1-flash-lite', tier: 'Economy', status: 'Active', enabled: true, isDefault: true, version: 'v1.0', effectiveFrom: 'Mar 1, 2024', inputPrice: '$0.075', outputPrice: '$0.30', audioPrice: '$0.80', notes: 'Economy model optimized for everyday ordering and support use cases.' },
  ] as AiModel[],
  statements: [
    { id: 'urban-bites', business: 'Urban Bites Hyderabad', type: 'Restaurant', billingType: 'Postpaid', usage: '421K tokens', currentCost: 'Rs 9,842', providerCost: 'Rs 9,842', serviceFee: 'Rs 984', billableTotal: 'Rs 10,826', budget: 'Rs 15,000', balance: 'Rs 9,842 due', statementStatus: 'Generated', paymentStatus: 'Unpaid', action: 'Send Invoice' },
    { id: 'burger-hub', business: 'Burger Hub', type: 'Restaurant', billingType: 'Prepaid', usage: '312K tokens', currentCost: 'Rs 6,218', providerCost: 'Rs 6,218', serviceFee: 'Rs 0', billableTotal: 'Rs 6,218', budget: 'Rs 10,000', balance: 'Rs 3,782 remaining', statementStatus: 'Generated', paymentStatus: 'Paid', action: 'View Statement' },
    { id: 'smile-dental', business: 'Smile Dental', type: 'Healthcare', billingType: 'Postpaid', usage: '201K tokens', currentCost: 'Rs 4,120', providerCost: 'Rs 4,120', serviceFee: 'Rs 412', billableTotal: 'Rs 4,532', budget: 'Rs 5,000', balance: 'Rs 4,120 due', statementStatus: 'Generated', paymentStatus: 'Unpaid', action: 'Send Invoice' },
    { id: 'glow-salon', business: 'Glow Salon', type: 'Beauty & Wellness', billingType: 'Prepaid', usage: '189K tokens', currentCost: 'Rs 2,831', providerCost: 'Rs 2,831', serviceFee: 'Rs 0', billableTotal: 'Rs 2,831', budget: 'Rs 5,000', balance: 'Rs 2,169 remaining', statementStatus: 'Pending', paymentStatus: 'N/A', action: 'Generate' },
    { id: 'quick-mart', business: 'Quick Mart', type: 'Retail', billingType: 'Postpaid', usage: '162K tokens', currentCost: 'Rs 2,618', providerCost: 'Rs 2,618', serviceFee: 'Rs 262', billableTotal: 'Rs 2,880', budget: 'Rs 2,500', balance: 'Rs 2,618 due', statementStatus: 'Generated', paymentStatus: 'Overdue', action: 'Send Reminder' },
    { id: 'bake-house', business: 'The Bake House', type: 'Bakery', billingType: 'Prepaid', usage: '118K tokens', currentCost: 'Rs 1,892', providerCost: 'Rs 1,892', serviceFee: 'Rs 0', billableTotal: 'Rs 1,892', budget: 'Rs 3,000', balance: 'Rs 1,108 remaining', statementStatus: 'Generated', paymentStatus: 'Paid', action: 'View Statement' },
  ] as AiStatement[],
};

export type ChartMetric = 'cost' | 'requests' | 'tokens';
