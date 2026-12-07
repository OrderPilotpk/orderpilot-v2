import { apiClient } from './http';

interface ApiResponse<T> {
  data: T;
}

export const WEBSITE_FONTS = [
  { value: 'poppins', label: 'Poppins' },
  { value: 'dm-sans', label: 'DM Sans' },
  { value: 'inter', label: 'Inter' },
  { value: 'lora', label: 'Lora' },
  { value: 'playfair-display', label: 'Playfair Display' },
  { value: 'montserrat', label: 'Montserrat' },
] as const;

export type WebsiteFont = (typeof WEBSITE_FONTS)[number]['value'];

export const MAX_BANNERS = 5;
export const MAX_ANNOUNCEMENT = 120;

export interface WebsiteBanner {
  id: string;
  url: string;
}

/** What the owner edits. Banners carry their address so they can be shown before they are saved. */
export interface WebsiteDraft {
  accent: string;
  headingFont: WebsiteFont;
  bodyFont: WebsiteFont;
  banners: WebsiteBanner[];
  announcement: { enabled: boolean; text: string };
}

export interface WebsiteSettingsResponse {
  settings: WebsiteDraft;
  defaults: WebsiteDraft;
  /** The restaurant's public storefront address (null when it has no valid one yet). */
  storefrontUrl: string | null;
  /** What the storefront shows when there are no banners (the restaurant's existing cover, if it has one). */
  coverFallback?: string[];
}

export const websiteApi = {
  get: async (): Promise<WebsiteSettingsResponse> => {
    const res = await apiClient<ApiResponse<WebsiteSettingsResponse>>('/website-settings');
    return res.data;
  },

  save: async (draft: WebsiteDraft): Promise<WebsiteSettingsResponse> => {
    const res = await apiClient<ApiResponse<WebsiteSettingsResponse>>('/website-settings', {
      method: 'PUT',
      body: JSON.stringify({
        accent: draft.accent,
        headingFont: draft.headingFont,
        bodyFont: draft.bodyFont,
        banners: draft.banners.map((banner) => banner.id),
        announcement: draft.announcement,
      }),
    });
    return res.data;
  },

  uploadBanner: async (file: File): Promise<WebsiteBanner> => {
    const formData = new FormData();
    formData.append('banner', file);
    const res = await apiClient<ApiResponse<WebsiteBanner>>('/website-settings/banners', { method: 'POST', body: formData });
    return res.data;
  },

  deleteBanner: async (id: string): Promise<void> => {
    await apiClient<unknown>(`/website-settings/banners/${encodeURIComponent(id)}`, { method: 'DELETE' });
  },
};
