import { describe, it, expect, beforeEach, vi } from 'vitest';
import { workspaceApi } from '../api/workspace.api';
import { apiClient } from '../api/http';

vi.mock('../api/http', () => ({
  apiClient: vi.fn(),
}));

describe('Settings Independent Save & Optional Minimum Order Contracts', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('1. Business Profile save sends only Profile-owned fields and omit payments/AI', async () => {
    (apiClient as any).mockResolvedValueOnce({
      data: {
        id: 'biz_1',
        name: 'Updated Name',
        phone: '+923001234567',
        whatsapp_phone: '+923001234567',
        email: 'test@example.com',
        address: 'Main St',
        city: 'Hyderabad',
        area: 'Latifabad',
        description: 'Bio',
        delivery_fee: 150,
        min_order: null,
      },
    });

    const result = await workspaceApi.updateWorkspace({
      name: 'Updated Name',
      phone: '+923001234567',
      whatsappPhone: '+923001234567',
      email: 'test@example.com',
      address: 'Main St',
      city: 'Hyderabad',
      area: 'Latifabad',
      description: 'Bio',
      deliveryFee: 150,
      minOrder: null,
    });

    expect(apiClient).toHaveBeenCalledWith('/workspace', {
      method: 'PATCH',
      body: JSON.stringify({
        name: 'Updated Name',
        phone: '+923001234567',
        whatsapp_phone: '+923001234567',
        email: 'test@example.com',
        description: 'Bio',
        address: 'Main St',
        city: 'Hyderabad',
        area: 'Latifabad',
        delivery_fee: 150,
        min_order: null,
      }),
    });

    expect(result.name).toBe('Updated Name');
    expect(result.minOrder).toBeNull();
  });

  it('2. Payments save sends only payment_settings and works when min_order is null', async () => {
    (apiClient as any).mockResolvedValueOnce({
      data: {
        id: 'biz_1',
        min_order: null,
        payment_settings: {
          cod_enabled: true,
          jazzcash: { enabled: true, account_title: 'Title', account_number: '123' },
          easypaisa: { enabled: false, account_title: '', account_number: '' },
          bank_transfer: { enabled: false, bank_name: '', account_title: '', account_number: '', iban: '' },
          receipt_required: false,
          instructions: 'Pay cash',
        },
      },
    });

    const paymentSettings = {
      cod_enabled: true,
      jazzcash: { enabled: true, account_title: 'Title', account_number: '123' },
      easypaisa: { enabled: false, account_title: '', account_number: '' },
      bank_transfer: { enabled: false, bank_name: '', account_title: '', account_number: '', iban: '' },
      receipt_required: false,
      instructions: 'Pay cash',
    };

    const result = await workspaceApi.updateWorkspace({ paymentSettings });

    expect(apiClient).toHaveBeenCalledWith('/workspace', {
      method: 'PATCH',
      body: JSON.stringify({
        payment_settings: paymentSettings,
      }),
    });

    expect(result.paymentSettings?.cod_enabled).toBe(true);
  });

  it('3. AI Preferences save sends only AI-owned fields', async () => {
    (apiClient as any).mockResolvedValueOnce({
      data: {
        id: 'biz_1',
        ai_reply_style: 'friendly',
        ai_response_length: 'short',
        ai_languages: { english: true, urdu: false, romanUrdu: true, sindhi: true },
        ai_active: true,
        allow_human_takeover: true,
        fallback_message: 'Please wait',
      },
    });

    const result = await workspaceApi.updateWorkspace({
      aiReplyStyle: 'friendly',
      aiResponseLength: 'short',
      aiLanguages: { english: true, urdu: false, romanUrdu: true, sindhi: true },
      aiActive: true,
      allowHumanTakeover: true,
      fallbackMessage: 'Please wait',
    });

    expect(apiClient).toHaveBeenCalledWith('/workspace', {
      method: 'PATCH',
      body: JSON.stringify({
        ai_reply_style: 'friendly',
        ai_response_length: 'short',
        ai_languages: { english: true, urdu: false, romanUrdu: true, sindhi: true },
        ai_active: true,
        allow_human_takeover: true,
        fallback_message: 'Please wait',
      }),
    });

    expect(result.aiReplyStyle).toBe('friendly');
  });

  it('4. Delivery Zone with blank minimum order sends min_order: null without converting to zero', async () => {
    (apiClient as any).mockResolvedValueOnce({
      data: {
        id: 'biz_1',
        delivery_zones: [
          { id: 'zone_1', name: 'Qasimabad', keywords: ['qasimabad'], fee: 100, min_order: null },
          { id: 'zone_2', name: 'Latifabad', keywords: ['latifabad'], fee: 0, min_order: 0 },
        ],
      },
    });

    const zones = [
      { id: 'zone_1', name: 'Qasimabad', keywords: ['qasimabad'], fee: 100, min_order: null },
      { id: 'zone_2', name: 'Latifabad', keywords: ['latifabad'], fee: 0, min_order: 0 },
    ];

    const result = await workspaceApi.updateWorkspace({ deliveryZones: zones });

    expect(apiClient).toHaveBeenCalledWith('/workspace', {
      method: 'PATCH',
      body: JSON.stringify({
        delivery_zones: zones,
      }),
    });

    expect(result.deliveryZones?.[0].min_order).toBeNull();
    expect(result.deliveryZones?.[1].min_order).toBe(0);
    expect(result.deliveryZones?.[1].fee).toBe(0);
  });
});
