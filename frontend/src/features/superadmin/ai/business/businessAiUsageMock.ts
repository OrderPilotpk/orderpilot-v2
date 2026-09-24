import { aiUsageMock } from '../aiUsageMock';

export const businessAiApprovedModels = aiUsageMock.models.filter((model) => model.enabled);

export const businessAiUsageMock = {
  selectedModelId: 'gemini-3.8-flash',
  maskedBusinessKey: '••••••••••••••ABC1',
  configuredBy: 'Super Admin',
  lastVerified: 'Sep 24, 2026, 10:24 AM',
  financial: {
    managedPrepaid: {
      allocatedBudget: 'Rs 20,000',
      providerCost: 'Rs 9,000',
      managedApiServiceFee: 'Rs 900',
      billableAiTotal: 'Rs 9,900',
      consumed: 'Rs 9,900',
      remainingBalance: 'Rs 10,100',
      budgetUsed: '49.5%',
      lastBudgetAdded: 'Sep 1, 2026, 09:12 AM',
    },
    managedPostpaid: {
      providerCost: 'Rs 9,000',
      managedApiServiceFee: 'Rs 900',
      billableAiTotal: 'Rs 9,900',
      currentAccruedCharges: 'Rs 9,900',
      spendLimit: 'Rs 40,000',
      remainingSpendLimit: 'Rs 30,100',
      billingPeriod: 'Sep 1 – Sep 30, 2026',
      spendLimitUsed: '24.8%',
    },
    businessApi: {
      estimatedProviderUsageCost: 'Rs 9,000',
      managedApiServiceFee: 'Rs 0',
      orderPilotAiCharge: 'Rs 0',
      providerBilling: 'Paid directly by business to Google',
    },
  },
  usage: [
    ['Input Tokens', '892K'],
    ['Output Tokens', '421K'],
    ['Thinking / Audio', '18K'],
    ['Total Tokens', '1.31M'],
    ['AI Requests', '12,482'],
    ['Conversations', '1,843'],
  ] as const,
  providerCalls: [
    { time: 'Sep 24, 10:21 AM', channel: 'WhatsApp', requested: 'Gemini 3.8 Flash', actual: 'Gemini 3.8 Flash', input: '1,245', output: '892', total: '2,137', cost: 'Rs 21', status: 'Success' },
    { time: 'Sep 24, 09:58 AM', channel: 'Web', requested: 'Gemini 3.8 Flash', actual: 'Gemini 3.8 Flash', input: '892', output: '421', total: '1,313', cost: 'Rs 14', status: 'Success' },
    { time: 'Sep 24, 09:42 AM', channel: 'WhatsApp', requested: 'Gemini 3.7 Flash', actual: 'Gemini 3.7 Flash', input: '2,103', output: '1,531', total: '3,634', cost: 'Rs 36', status: 'Success' },
    { time: 'Sep 24, 09:18 AM', channel: 'Voice', requested: 'Gemini 3.8 Flash', actual: 'Gemini 3.8 Flash', input: '654', output: '298', total: '952', cost: 'Rs 10', status: 'Warning' },
    { time: 'Sep 24, 08:51 AM', channel: 'WhatsApp', requested: 'Gemini 3.1 Flash-Lite', actual: 'Gemini 3.1 Flash-Lite', input: '1,431', output: '1,022', total: '2,453', cost: 'Rs 25', status: 'Failed' },
  ] as const,
};
