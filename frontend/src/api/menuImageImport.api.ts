import { apiClient } from './http';

export type MenuImageImportStatus = 'queued' | 'reading' | 'done' | 'failed';

export interface MenuImageImportItem {
  id: string;
  category: string;
  name: string;
  description: string;
  price: number | null;
  variants: Array<{ name: string; price: number }>;
  confidence: 'high' | 'low';
  note: string;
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
}

export function isImportRunning(status: MenuImageImportStatus | undefined): boolean {
  return status === 'queued' || status === 'reading';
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
