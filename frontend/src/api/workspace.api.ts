import { Workspace, BusinessSettings } from '../types';
import { apiClient } from './http';
import { mockSettings } from '../mocks/mockData';

interface ApiResponse<T> {
  data: T;
  message?: string;
}

export const workspaceApi = {
  getWorkspace: async (): Promise<Workspace> => {
    try {
      const res = await apiClient<ApiResponse<any>>('/workspace');
      const d = res.data;
      return {
        id: d.id,
        name: d.name,
        slug: d.slug,
        vertical: d.vertical || d.business_type || 'restaurant',
        city: d.city || 'Hyderabad',
        area: d.area || 'Latifabad',
        address: d.address || 'Latifabad Unit 7, Hyderabad',
        phone: d.phone || '',
        whatsappPhone: d.whatsapp_phone || d.phone || '',
        email: d.email || 'contact@orderpilot.pk',
        description: d.description || '',
        openingTime: d.opening_time || '10:00',
        closingTime: d.closing_time || '22:00',
        hours: d.hours || [],
        whatsappConnected: d.whatsapp_status === 'connected',
        currency: d.currency || 'PKR',
        timezone: d.timezone || 'Asia/Karachi',
        deliveryFee: d.delivery_fee ?? 150,
        minOrder: d.min_order ?? 500,
        logoUrl: d.logo_url || null,
        paymentMethods: d.payment_methods || ['cod', 'jazzcash', 'easypaisa'],
        paymentSettings: d.payment_settings || {
          cod_enabled: true,
          jazzcash: { enabled: false, account_title: '', account_number: '' },
          easypaisa: { enabled: false, account_title: '', account_number: '' },
          bank_transfer: { enabled: false, bank_name: '', account_title: '', account_number: '', iban: '' },
          receipt_required: false,
          instructions: '',
        },
        aiInstructions: d.ai_instructions || '',
        deliveryZones: d.delivery_zones || [],
        aiReplyStyle: d.ai_reply_style || 'friendly',
        aiResponseLength: d.ai_response_length || 'balanced',
        aiLanguages: d.ai_languages || { english: true, urdu: false, romanUrdu: true },
        aiActive: d.ai_active ?? true,
        allowHumanTakeover: d.allow_human_takeover ?? true,
        fallbackMessage: d.fallback_message || 'Hamara staff member abhi aapse rabta karega. Please thora sa wait farmayein.',
        features: d.features || { broadcast: false },
      };
    } catch {
      return {
        id: 'ws_burger_house',
        name: 'The Karachi Spice Grill',
        slug: 'karachi-spice-grill',
        vertical: 'restaurant',
        city: 'Hyderabad',
        area: 'Latifabad',
        address: 'Latifabad Unit 7, Hyderabad',
        phone: '',
        whatsappPhone: '',
        email: 'contact@orderpilot.pk',
        description: '',
        openingTime: '10:00',
        closingTime: '22:00',
        whatsappConnected: false,
        currency: 'PKR',
        timezone: 'Asia/Karachi',
        deliveryFee: 150,
        minOrder: 500,
        logoUrl: null,
        paymentSettings: {
          cod_enabled: true,
          jazzcash: { enabled: false, account_title: '', account_number: '' },
          easypaisa: { enabled: false, account_title: '', account_number: '' },
          bank_transfer: { enabled: false, bank_name: '', account_title: '', account_number: '', iban: '' },
          receipt_required: false,
          instructions: '',
        },
        aiReplyStyle: 'friendly',
        aiResponseLength: 'balanced',
        aiLanguages: { english: true, urdu: false, romanUrdu: true },
        aiActive: true,
        allowHumanTakeover: true,
        fallbackMessage: 'Hamara staff member abhi aapse rabta karega. Please thora sa wait farmayein.',
      };
    }
  },

  updateWorkspace: async (updates: Partial<Workspace>): Promise<Workspace> => {
    const payload: Record<string, any> = {};
    if (updates.name !== undefined) payload.name = updates.name;
    if (updates.phone !== undefined) payload.phone = updates.phone;
    if (updates.whatsappPhone !== undefined) payload.whatsapp_phone = updates.whatsappPhone;
    if (updates.email !== undefined) payload.email = updates.email;
    if (updates.description !== undefined) payload.description = updates.description;
    if (updates.openingTime !== undefined) payload.opening_time = updates.openingTime;
    if (updates.closingTime !== undefined) payload.closing_time = updates.closingTime;
    if (updates.address !== undefined) payload.address = updates.address;
    if (updates.city !== undefined) payload.city = updates.city;
    if (updates.area !== undefined) payload.area = updates.area;
    if (updates.deliveryFee !== undefined) payload.delivery_fee = updates.deliveryFee;
    if (updates.minOrder !== undefined) payload.min_order = updates.minOrder;
    if (updates.logoUrl !== undefined) payload.logo_url = updates.logoUrl;
    if (updates.paymentMethods !== undefined) payload.payment_methods = updates.paymentMethods;
    if (updates.paymentSettings !== undefined) payload.payment_settings = updates.paymentSettings;
    if (updates.aiInstructions !== undefined) payload.ai_instructions = updates.aiInstructions;
    if (updates.deliveryZones !== undefined) payload.delivery_zones = updates.deliveryZones;
    if (updates.aiReplyStyle !== undefined) payload.ai_reply_style = updates.aiReplyStyle;
    if (updates.aiResponseLength !== undefined) payload.ai_response_length = updates.aiResponseLength;
    if (updates.aiLanguages !== undefined) payload.ai_languages = updates.aiLanguages;
    if (updates.aiActive !== undefined) payload.ai_active = updates.aiActive;
    if (updates.allowHumanTakeover !== undefined) payload.allow_human_takeover = updates.allowHumanTakeover;
    if (updates.fallbackMessage !== undefined) payload.fallback_message = updates.fallbackMessage;

    const res = await apiClient<ApiResponse<any>>('/workspace', {
      method: 'PATCH',
      body: JSON.stringify(payload),
    });

    const d = res.data;
    return {
      id: d.id,
      name: d.name,
      slug: d.slug,
      vertical: d.vertical || d.business_type || 'restaurant',
      city: d.city || 'Hyderabad',
      area: d.area || 'Latifabad',
      address: d.address || 'Latifabad Unit 7, Hyderabad',
      phone: d.phone || '',
      whatsappPhone: d.whatsapp_phone || d.phone || '',
      email: d.email || 'contact@orderpilot.pk',
      description: d.description || '',
      openingTime: d.opening_time || '10:00',
      closingTime: d.closing_time || '22:00',
      whatsappConnected: d.whatsapp_status === 'connected',
      currency: d.currency || 'PKR',
      timezone: d.timezone || 'Asia/Karachi',
      deliveryFee: d.delivery_fee ?? 150,
      minOrder: d.min_order ?? 500,
      logoUrl: d.logo_url || null,
      paymentMethods: d.payment_methods || ['cod', 'jazzcash', 'easypaisa'],
      paymentSettings: d.payment_settings || {
        cod_enabled: true,
        jazzcash: { enabled: false, account_title: '', account_number: '' },
        easypaisa: { enabled: false, account_title: '', account_number: '' },
        bank_transfer: { enabled: false, bank_name: '', account_title: '', account_number: '', iban: '' },
        receipt_required: false,
        instructions: '',
      },
      aiInstructions: d.ai_instructions || '',
      deliveryZones: d.delivery_zones || [],
      aiReplyStyle: d.ai_reply_style || 'friendly',
      aiResponseLength: d.ai_response_length || 'balanced',
      aiLanguages: d.ai_languages || { english: true, urdu: false, romanUrdu: true },
      aiActive: d.ai_active ?? true,
      allowHumanTakeover: d.allow_human_takeover ?? true,
      fallbackMessage: d.fallback_message || 'Hamara staff member abhi aapse rabta karega. Please thora sa wait farmayein.',
    };
  },

  uploadLogo: async (file: File): Promise<{ logoUrl: string; workspace: Workspace }> => {
    const formData = new FormData();
    formData.append('logo', file);

    const res = await apiClient<ApiResponse<{ logo_url: string; workspace: any }>>('/workspace/logo', {
      method: 'POST',
      body: formData,
    });

    const d = res.data.workspace || res.data;
    const logoUrl = res.data.logo_url || d.logo_url || null;

    const formattedWorkspace: Workspace = {
      id: d.id,
      name: d.name,
      slug: d.slug,
      vertical: d.vertical || d.business_type || 'restaurant',
      city: d.city || 'Hyderabad',
      area: d.area || 'Latifabad',
      address: d.address || 'Latifabad Unit 7, Hyderabad',
      phone: d.phone || '',
      whatsappPhone: d.whatsapp_phone || d.phone || '',
      email: d.email || 'contact@orderpilot.pk',
      description: d.description || '',
      openingTime: d.opening_time || '10:00',
      closingTime: d.closing_time || '22:00',
      whatsappConnected: d.whatsapp_status === 'connected',
      currency: d.currency || 'PKR',
      timezone: d.timezone || 'Asia/Karachi',
      deliveryFee: d.delivery_fee ?? 150,
      minOrder: d.min_order ?? 500,
      logoUrl: logoUrl,
      paymentMethods: d.payment_methods || ['cod', 'jazzcash', 'easypaisa'],
      paymentSettings: d.payment_settings || {
        cod_enabled: true,
        jazzcash: { enabled: false, account_title: '', account_number: '' },
        easypaisa: { enabled: false, account_title: '', account_number: '' },
        bank_transfer: { enabled: false, bank_name: '', account_title: '', account_number: '', iban: '' },
        receipt_required: false,
        instructions: '',
      },
      aiInstructions: d.ai_instructions || '',
      deliveryZones: d.delivery_zones || [],
      aiReplyStyle: d.ai_reply_style || 'friendly',
      aiResponseLength: d.ai_response_length || 'balanced',
      aiLanguages: d.ai_languages || { english: true, urdu: false, romanUrdu: true },
      aiActive: d.ai_active ?? true,
      allowHumanTakeover: d.allow_human_takeover ?? true,
      fallbackMessage: d.fallback_message || 'Hamara staff member abhi aapse rabta karega. Please thora sa wait farmayein.',
    };

    return {
      logoUrl,
      workspace: formattedWorkspace,
    };
  },

  // Backward-compatibility aliases for legacy Settings page
  getSettings: async (): Promise<BusinessSettings> => {
    return { ...mockSettings };
  },

  updateSettings: async (updates: Partial<BusinessSettings>): Promise<BusinessSettings> => {
    return { ...mockSettings, ...updates };
  },

  getTableOrderingSettings: async (): Promise<any> => {
    const res = await apiClient<ApiResponse<any>>('/table-ordering/settings');
    return res.data;
  },

  updateTableOrderingSettings: async (payload: {
    enabled: boolean;
    tables: string[];
    require_customer_name?: boolean;
    require_customer_phone?: boolean;
    auto_confirm?: boolean;
  }): Promise<any> => {
    const res = await apiClient<ApiResponse<any>>('/table-ordering/settings', {
      method: 'PUT',
      body: JSON.stringify(payload),
    });
    return res.data;
  },
};
