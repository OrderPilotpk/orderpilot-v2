import { MenuItem, MenuCategory } from '../types';
import { mockMenuItems, mockCategories } from '../mocks/mockData';
import { apiClient } from './http';

interface ApiResponse<T> {
  data: T;
  message?: string;
}

let menuItemsStore = [...mockMenuItems];
let categoriesStore = [...mockCategories];

function formatMenuItem(i: any): MenuItem {
  return {
    id: i.id,
    name: i.name,
    categoryId: i.category_id || i.categoryId || 'cat_all',
    categoryName: i.category?.name || i.categoryName || 'General',
    price: Number(i.price),
    description: i.description || '',
    imageUrl: i.image_url || i.imageUrl,
    isAvailable: Boolean(i.is_available ?? i.isAvailable ?? true),
    aiDetails: i.aiDetails || {
      aliases: i.metadata?.aliases || [i.name],
      ingredients: i.metadata?.ingredients || [],
      spiceLevel: i.metadata?.spice_level || 'none',
      dietaryType: i.metadata?.dietary_type || 'halal',
      servingSize: i.metadata?.serving_size || '1 person',
      prepTimeMinutes: i.prep_time_minutes || 15,
      variants: (i.variants || []).map((v: any) => ({
        id: v.id,
        name: v.name,
        price: Number(v.price_override ?? v.price ?? i.price),
      })),
      addOns: (i.add_ons || i.addOns || []).map((a: any) => ({
        id: a.id,
        name: a.name,
        price: Number(a.price),
      })),
    },
  };
}

function formatCategory(c: any): MenuCategory {
  return {
    id: c.id,
    name: c.name,
    itemCount: c.items_count || c.items?.length || c.itemCount || 0,
    sortOrder: c.sort_order ?? c.sortOrder ?? 0,
  };
}

export const catalogApi = {
  getMenuItems: async (): Promise<MenuItem[]> => {
    try {
      const res = await apiClient<ApiResponse<any[]>>('/restaurant/menu/items');
      if (Array.isArray(res.data) && res.data.length > 0) {
        menuItemsStore = res.data.map(formatMenuItem);
        return menuItemsStore;
      }
      return [...menuItemsStore];
    } catch {
      await new Promise((r) => setTimeout(r, 40));
      return [...menuItemsStore];
    }
  },

  getCategories: async (): Promise<MenuCategory[]> => {
    try {
      const res = await apiClient<ApiResponse<any[]>>('/restaurant/menu/categories');
      if (Array.isArray(res.data) && res.data.length > 0) {
        const formatted = res.data.map(formatCategory);
        categoriesStore = [{ id: 'cat_all', name: 'All Items', itemCount: formatted.reduce((acc, curr) => acc + curr.itemCount, 0), sortOrder: 0 }, ...formatted];
        return categoriesStore;
      }
      return [...categoriesStore];
    } catch {
      await new Promise((r) => setTimeout(r, 40));
      return [...categoriesStore];
    }
  },

  createCategory: async (category: { name: string; description?: string }): Promise<MenuCategory> => {
    try {
      const res = await apiClient<ApiResponse<any>>('/restaurant/menu/categories', {
        method: 'POST',
        body: JSON.stringify({
          name: category.name,
          description: category.description,
        }),
      });
      const created = formatCategory(res.data);
      categoriesStore = [...categoriesStore, created];
      return created;
    } catch {
      await new Promise((r) => setTimeout(r, 60));
      const created: MenuCategory = {
        id: `cat_${Date.now()}`,
        name: category.name,
        itemCount: 0,
        sortOrder: categoriesStore.length,
      };
      categoriesStore = [...categoriesStore, created];
      return created;
    }
  },

  createMenuItem: async (item: Omit<MenuItem, 'id'>): Promise<MenuItem> => {
    try {
      let catId = item.categoryId;
      if (!catId || catId === 'cat_all') {
        const firstRealCat = categoriesStore.find((c) => c.id !== 'cat_all');
        if (firstRealCat) {
          catId = firstRealCat.id;
        }
      }

      const res = await apiClient<ApiResponse<any>>('/restaurant/menu', {
        method: 'POST',
        body: JSON.stringify({
          category_id: catId,
          name: item.name,
          description: item.description,
          price: item.price,
          image_url: item.imageUrl,
          is_available: item.isAvailable,
          variants: item.aiDetails?.variants?.map((v) => ({ name: v.name, price_override: v.price })),
          add_ons: item.aiDetails?.addOns?.map((a) => ({ name: a.name, price: a.price, is_available: true })),
        }),
      });
      const created = formatMenuItem(res.data);
      menuItemsStore = [created, ...menuItemsStore];
      return created;
    } catch {
      await new Promise((r) => setTimeout(r, 80));
      const created: MenuItem = {
        ...item,
        id: `item_${Date.now()}`,
      };
      menuItemsStore = [created, ...menuItemsStore];
      return created;
    }
  },

  updateMenuItem: async (id: string, updates: Partial<MenuItem>): Promise<MenuItem> => {
    try {
      const payload: Record<string, any> = {};
      if (updates.name !== undefined) payload.name = updates.name;
      if (updates.description !== undefined) payload.description = updates.description;
      if (updates.price !== undefined) payload.price = updates.price;
      if (updates.imageUrl !== undefined) payload.image_url = updates.imageUrl;
      if (updates.isAvailable !== undefined) payload.is_available = updates.isAvailable;
      if (updates.categoryId !== undefined && updates.categoryId !== 'cat_all') payload.category_id = updates.categoryId;

      const res = await apiClient<ApiResponse<any>>(`/restaurant/menu/${id}`, {
        method: 'PATCH',
        body: JSON.stringify(payload),
      });
      const updated = formatMenuItem(res.data);
      const index = menuItemsStore.findIndex((i) => i.id === id);
      if (index !== -1) menuItemsStore[index] = updated;
      return updated;
    } catch {
      await new Promise((r) => setTimeout(r, 60));
      const index = menuItemsStore.findIndex((i) => i.id === id);
      if (index === -1) throw new Error('Item not found');
      const updated = { ...menuItemsStore[index], ...updates };
      menuItemsStore[index] = updated;
      return updated;
    }
  },

  toggleAvailability: async (id: string): Promise<MenuItem> => {
    const current = menuItemsStore.find((i) => i.id === id);
    const newStatus = current ? !current.isAvailable : true;
    try {
      const res = await apiClient<ApiResponse<any>>(`/restaurant/menu/${id}`, {
        method: 'PATCH',
        body: JSON.stringify({ is_available: newStatus }),
      });
      const updated = formatMenuItem(res.data);
      const index = menuItemsStore.findIndex((i) => i.id === id);
      if (index !== -1) menuItemsStore[index] = updated;
      return updated;
    } catch {
      await new Promise((r) => setTimeout(r, 40));
      const index = menuItemsStore.findIndex((i) => i.id === id);
      if (index === -1) throw new Error('Item not found');
      const updated = {
        ...menuItemsStore[index],
        isAvailable: !menuItemsStore[index].isAvailable,
      };
      menuItemsStore[index] = updated;
      return updated;
    }
  },

  deleteMenuItem: async (id: string): Promise<void> => {
    try {
      await apiClient<ApiResponse<any>>(`/restaurant/menu/${id}`, {
        method: 'DELETE',
      });
      menuItemsStore = menuItemsStore.filter((i) => i.id !== id);
    } catch {
      await new Promise((r) => setTimeout(r, 50));
      menuItemsStore = menuItemsStore.filter((i) => i.id !== id);
    }
  },

  bulkImportItems: async (items: Omit<MenuItem, 'id'>[]): Promise<MenuItem[]> => {
    const createdList: MenuItem[] = [];
    for (const item of items) {
      const created = await catalogApi.createMenuItem(item);
      createdList.push(created);
    }
    return createdList;
  },
};
