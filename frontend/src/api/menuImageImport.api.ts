import { apiClient } from './http';

export type MenuImageImportStatus = 'queued' | 'reading' | 'enriching' | 'done' | 'failed';

/**
 * A suggested add-on. The AI only names it; a price is present only when it is an item already on the menu (its real price).
 * `row` names an item of this same import; anything else is a bare suggestion the owner must price.
 */
export interface MenuImageImportAddOn {
  name: string;
  item_id?: string;
  price?: number;
  row?: string;
  side?: boolean;
}

/** AI-suggested "details for the assistant" (phase 2). `description` is only filled when the menu had none. */
export interface MenuImageImportDetails {
  description: string;
  aliases: string[];
  ingredients: string[];
  spice_level: string | null;
  dietary_type: string | null;
  serving_size: string | null;
  prep_time_minutes: number | null;
  add_ons: MenuImageImportAddOn[];
}

export interface MenuImageImportItem {
  id: string;
  category: string;
  name: string;
  description: string;
  price: number | null;
  variants: Array<{ name: string; price: number }>;
  confidence: 'high' | 'low';
  note: string;
  details?: MenuImageImportDetails | null;
}

export interface MenuImageImportRun {
  id: string;
  status: MenuImageImportStatus;
  items: MenuImageImportItem[];
  items_count: number;
  categories_count: number;
  image_count: number;
  error_code: string | null;
  message: string | null;
  /** Phase 2 progress: items given to the AI for details, and how many have them so far. */
  enrich_total?: number;
  enriched_count?: number;
  enrich_error_code?: string | null;
  enrich_message?: string | null;
}

export function isImportRunning(status: MenuImageImportStatus | undefined): boolean {
  return status === 'queued' || status === 'reading' || status === 'enriching';
}

export const menuImageImportApi = {
  start: async (files: File[]): Promise<{ run: MenuImageImportRun; reused: boolean }> => {
    const body = new FormData();
    files.forEach((file) => body.append('images[]', file));
    const res = await apiClient<{ data: MenuImageImportRun; meta?: { reused?: boolean } }>('/restaurant/menu-image-imports', { method: 'POST', body });
    return { run: res.data, reused: Boolean(res.meta?.reused) };
  },

  get: async (id: string): Promise<MenuImageImportRun> => {
    const res = await apiClient<{ data: MenuImageImportRun }>(`/restaurant/menu-image-imports/${encodeURIComponent(id)}`);
    return res.data;
  },
};
