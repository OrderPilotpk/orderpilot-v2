import { MenuItem, MenuCategory } from '../types';
import { mockMenuItems, mockCategories } from '../mocks/mockData';

let menuItemsStore = [...mockMenuItems];
let categoriesStore = [...mockCategories];

export const catalogApi = {
  getMenuItems: async (): Promise<MenuItem[]> => {
    await new Promise((r) => setTimeout(r, 60));
    return [...menuItemsStore];
  },

  getCategories: async (): Promise<MenuCategory[]> => {
    await new Promise((r) => setTimeout(r, 40));
    return [...categoriesStore];
  },

  createMenuItem: async (item: Omit<MenuItem, 'id'>): Promise<MenuItem> => {
    await new Promise((r) => setTimeout(r, 80));
    const created: MenuItem = {
      ...item,
      id: `item_${Date.now()}`,
    };
    menuItemsStore = [created, ...menuItemsStore];
    return created;
  },

  updateMenuItem: async (id: string, updates: Partial<MenuItem>): Promise<MenuItem> => {
    await new Promise((r) => setTimeout(r, 60));
    const index = menuItemsStore.findIndex((i) => i.id === id);
    if (index === -1) throw new Error('Item not found');
    const updated = { ...menuItemsStore[index], ...updates };
    menuItemsStore[index] = updated;
    return updated;
  },

  toggleAvailability: async (id: string): Promise<MenuItem> => {
    await new Promise((r) => setTimeout(r, 40));
    const index = menuItemsStore.findIndex((i) => i.id === id);
    if (index === -1) throw new Error('Item not found');
    const updated = {
      ...menuItemsStore[index],
      isAvailable: !menuItemsStore[index].isAvailable,
    };
    menuItemsStore[index] = updated;
    return updated;
  },

  deleteMenuItem: async (id: string): Promise<void> => {
    await new Promise((r) => setTimeout(r, 50));
    menuItemsStore = menuItemsStore.filter((i) => i.id !== id);
  },

  bulkImportItems: async (items: Omit<MenuItem, 'id'>[]): Promise<MenuItem[]> => {
    await new Promise((r) => setTimeout(r, 150));
    const newItems: MenuItem[] = items.map((item, idx) => ({
      ...item,
      id: `item_csv_${Date.now()}_${idx}`,
    }));
    menuItemsStore = [...newItems, ...menuItemsStore];
    return newItems;
  },
};
