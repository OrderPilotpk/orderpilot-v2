import { MenuItem, MenuCategory } from '../types';
import { mockMenuItems, mockCategories } from '../mocks/mockData';
import { apiClient } from './http';

interface ApiResponse<T> {
  data: T;
  message?: string;
}

let menuItemsStore: MenuItem[] = [];
let categoriesStore: MenuCategory[] = [];

function formatMenuItem(i: any): MenuItem {
  const rawVariants = i.variants || i.aiDetails?.variants || [];
  const rawAddOns = i.add_ons || i.addOns || i.aiDetails?.addOns || [];

  const parsedVariants = rawVariants.map((v: any) => ({
    id: String(v.id || `var_${Math.random()}`),
    name: v.name || '',
    price: Number(v.price_override ?? v.price ?? i.price ?? 0),
  }));

  const parsedAddOns = rawAddOns.map((a: any) => ({
    id: String(a.id || `add_${Math.random()}`),
    name: a.name || '',
    price: Number(a.price ?? 0),
    variations: Array.isArray(a.variations) ? a.variations : Array.isArray(a.options) ? a.options : undefined,
  }));

  // Server image_url is authoritative: null or empty string means no image
  const resolvedImageUrl = i.image_url !== undefined
    ? (i.image_url && String(i.image_url).trim() ? String(i.image_url).trim() : undefined)
    : (i.imageUrl && String(i.imageUrl).trim() ? String(i.imageUrl).trim() : undefined);

  return {
    id: i.id,
    name: i.name,
    categoryId: i.category_id || i.categoryId || 'cat_all',
    categoryName: i.category?.name || i.categoryName || 'General',
    price: Number(i.price),
    description: i.description || '',
    imageUrl: resolvedImageUrl,
    isAvailable: Boolean(i.is_available ?? i.isAvailable ?? true),
    aliases: i.aliases || i.aiDetails?.aliases || [],
    ingredients: i.ingredients || i.aiDetails?.ingredients || [],
    spice_level: i.spice_level !== undefined ? i.spice_level : (i.aiDetails?.spiceLevel || null),
    dietary_type: i.dietary_type !== undefined ? i.dietary_type : (i.aiDetails?.dietaryType || null),
    serving_size: i.serving_size !== undefined ? i.serving_size : (i.aiDetails?.servingSize || null),
    prep_time_minutes: i.prep_time_minutes !== undefined ? (i.prep_time_minutes !== null ? Number(i.prep_time_minutes) : null) : (i.aiDetails?.prepTimeMinutes ?? null),
    aiDetails: {
      aliases: i.aliases || i.aiDetails?.aliases || [],
      ingredients: i.ingredients || i.aiDetails?.ingredients || [],
      spiceLevel: i.spice_level || i.aiDetails?.spiceLevel || 'mild',
      dietaryType: i.dietary_type || i.aiDetails?.dietaryType || 'halal',
      servingSize: i.serving_size !== undefined && i.serving_size !== null ? i.serving_size : (i.aiDetails?.servingSize || ''),
      prepTimeMinutes: i.prep_time_minutes !== undefined && i.prep_time_minutes !== null && i.prep_time_minutes !== '' ? Number(i.prep_time_minutes) : (i.aiDetails?.prepTimeMinutes ?? 15),
      variants: parsedVariants,
      addOns: parsedAddOns,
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
      if (Array.isArray(res.data)) {
        menuItemsStore = res.data.map(formatMenuItem);
        return menuItemsStore;
      }
      return [];
    } catch {
      await new Promise((r) => setTimeout(r, 40));
      return [];
    }
  },

  getCategories: async (): Promise<MenuCategory[]> => {
    try {
      const res = await apiClient<ApiResponse<any[]>>('/restaurant/menu/categories');
      if (Array.isArray(res.data)) {
        const formatted = res.data.map(formatCategory);
        if (formatted.length === 0) {
          categoriesStore = [{ id: 'cat_all', name: 'All Items', itemCount: 0, sortOrder: 0 }];
          return categoriesStore;
        }
        categoriesStore = [{ id: 'cat_all', name: 'All Items', itemCount: formatted.reduce((acc, curr) => acc + curr.itemCount, 0), sortOrder: 0 }, ...formatted];
        return categoriesStore;
      }
      return [{ id: 'cat_all', name: 'All Items', itemCount: 0, sortOrder: 0 }];
    } catch {
      await new Promise((r) => setTimeout(r, 40));
      return [{ id: 'cat_all', name: 'All Items', itemCount: 0, sortOrder: 0 }];
    }
  },

  createCategory: async (category: { name: string; description?: string }): Promise<MenuCategory> => {
    const trimmedName = category.name.trim();
    // 1. Check local categoriesStore first (case-insensitive)
    const existingInMemory = categoriesStore.find(
      (c) => c.id !== 'cat_all' && c.name.trim().toLowerCase() === trimmedName.toLowerCase()
    );
    if (existingInMemory) {
      return existingInMemory;
    }

    try {
      const res = await apiClient<ApiResponse<any>>('/restaurant/menu/categories', {
        method: 'POST',
        body: JSON.stringify({
          name: trimmedName,
          description: category.description,
        }),
      });
      const created = formatCategory(res.data);
      const exists = categoriesStore.some((c) => c.id === created.id);
      if (!exists) {
        categoriesStore = [...categoriesStore, created];
      }
      return created;
    } catch (err: any) {
      // 2. If API failed (e.g. category name already exists in DB), re-fetch categories from server
      await catalogApi.getCategories();
      const existingInDb = categoriesStore.find(
        (c) => c.id !== 'cat_all' && c.name.trim().toLowerCase() === trimmedName.toLowerCase()
      );
      if (existingInDb) {
        return existingInDb;
      }

      if (err?.message && !err.message.includes('already exists')) throw err;
      await new Promise((r) => setTimeout(r, 60));
      const created: MenuCategory = {
        id: `cat_${Date.now()}`,
        name: trimmedName,
        itemCount: 0,
        sortOrder: categoriesStore.length,
      };
      categoriesStore = [...categoriesStore, created];
      return created;
    }
  },

  updateCategory: async (id: string, updates: { name?: string; description?: string }): Promise<MenuCategory> => {
    try {
      const res = await apiClient<ApiResponse<any>>(`/restaurant/menu/categories/${id}`, {
        method: 'PATCH',
        body: JSON.stringify(updates),
      });
      const updated = formatCategory(res.data);
      const index = categoriesStore.findIndex((c) => c.id === id);
      if (index !== -1) categoriesStore[index] = { ...categoriesStore[index], ...updated };
      return updated;
    } catch (err: any) {
      if (err?.message) throw err;
      await new Promise((r) => setTimeout(r, 60));
      const index = categoriesStore.findIndex((c) => c.id === id);
      if (index === -1) throw new Error('Category not found');
      categoriesStore[index] = { ...categoriesStore[index], ...updates };
      return categoriesStore[index];
    }
  },

  deleteCategory: async (id: string): Promise<void> => {
    try {
      await apiClient<ApiResponse<any>>(`/restaurant/menu/categories/${id}`, {
        method: 'DELETE',
      });
      categoriesStore = categoriesStore.filter((c) => c.id !== id);
    } catch {
      await new Promise((r) => setTimeout(r, 50));
      categoriesStore = categoriesStore.filter((c) => c.id !== id);
    }
  },

  bulkDeleteCategories: async (ids: string[]): Promise<void> => {
    if (!ids || ids.length === 0) return;
    try {
      await apiClient<ApiResponse<any>>('/restaurant/menu/categories/bulk-delete', {
        method: 'POST',
        body: JSON.stringify({ ids }),
      });
      categoriesStore = categoriesStore.filter((c) => !ids.includes(c.id));
    } catch {
      for (const id of ids) {
        try {
          await catalogApi.deleteCategory(id);
        } catch {
          // ignore
        }
      }
    }
  },

  createMenuItem: async (item: Omit<MenuItem, 'id'>): Promise<MenuItem> => {
    try {
      let catId = item.categoryId;
      const isUuid = /^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/.test(catId || '');
      
      if (!catId || catId === 'cat_all' || !isUuid) {
        const catName = item.categoryName || 'General';
        let existingCat = categoriesStore.find(
          (c) => c.id !== 'cat_all' && c.name.toLowerCase() === catName.toLowerCase()
        );
        if (!existingCat) {
          try {
            existingCat = await catalogApi.createCategory({ name: catName });
          } catch {
            existingCat = categoriesStore.find((c) => c.id !== 'cat_all');
          }
        }
        if (existingCat) {
          catId = existingCat.id;
        }
      }

      const res = await apiClient<ApiResponse<any>>('/restaurant/menu', {
        method: 'POST',
        body: JSON.stringify({
          category_id: catId,
          name: item.name,
          description: item.description,
          price: item.price,
          image_url: item.imageUrl && item.imageUrl.trim() ? item.imageUrl.trim() : null,
          is_available: item.isAvailable,
          aliases: item.aiDetails?.aliases || item.aliases || [],
          ingredients: item.aiDetails?.ingredients || item.ingredients || [],
          spice_level: item.aiDetails?.spiceLevel || item.spice_level || null,
          dietary_type: item.aiDetails?.dietaryType || item.dietary_type || null,
          serving_size: item.aiDetails?.servingSize || item.serving_size || null,
          prep_time_minutes: item.aiDetails?.prepTimeMinutes !== undefined && item.aiDetails?.prepTimeMinutes !== null
            ? Number(item.aiDetails.prepTimeMinutes)
            : (item.prep_time_minutes !== undefined && item.prep_time_minutes !== null ? Number(item.prep_time_minutes) : null),
          variants: (item.aiDetails?.variants || []).map((v, idx) => ({
            name: v.name,
            price_override: v.price,
            sort_order: idx,
          })),
          add_ons: (item.aiDetails?.addOns || []).map((a) => ({
            name: a.name,
            price: a.price,
            is_available: true,
          })),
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
      if (updates.imageUrl !== undefined) {
        payload.image_url = updates.imageUrl && updates.imageUrl.trim() ? updates.imageUrl.trim() : null;
      }
      if (updates.isAvailable !== undefined) payload.is_available = updates.isAvailable;
      if (updates.categoryId !== undefined && updates.categoryId !== 'cat_all') payload.category_id = updates.categoryId;

      // Authoritative synchronization of AI details
      if (updates.aiDetails !== undefined) {
        if (updates.aiDetails.aliases !== undefined) payload.aliases = updates.aiDetails.aliases;
        if (updates.aiDetails.ingredients !== undefined) payload.ingredients = updates.aiDetails.ingredients;
        if (updates.aiDetails.spiceLevel !== undefined) payload.spice_level = updates.aiDetails.spiceLevel;
        if (updates.aiDetails.dietaryType !== undefined) payload.dietary_type = updates.aiDetails.dietaryType;
        if (updates.aiDetails.servingSize !== undefined) payload.serving_size = updates.aiDetails.servingSize || null;
        if (updates.aiDetails.prepTimeMinutes !== undefined) {
          payload.prep_time_minutes = updates.aiDetails.prepTimeMinutes !== null
            ? Number(updates.aiDetails.prepTimeMinutes)
            : null;
        }
      }
      if (updates.aliases !== undefined) payload.aliases = updates.aliases;
      if (updates.ingredients !== undefined) payload.ingredients = updates.ingredients;
      if (updates.spice_level !== undefined) payload.spice_level = updates.spice_level;
      if (updates.dietary_type !== undefined) payload.dietary_type = updates.dietary_type;
      if (updates.serving_size !== undefined) payload.serving_size = updates.serving_size;
      if (updates.prep_time_minutes !== undefined) {
        payload.prep_time_minutes = updates.prep_time_minutes !== null ? Number(updates.prep_time_minutes) : null;
      }

      // Authoritative synchronization of variants
      if (updates.aiDetails?.variants !== undefined) {
        payload.variants = updates.aiDetails.variants.map((v, idx) => ({
          id: v.id && !v.id.startsWith('var_') ? v.id : undefined,
          name: v.name,
          price_override: v.price,
          sort_order: idx,
        }));
      }

      // Authoritative synchronization of add-ons
      if (updates.aiDetails?.addOns !== undefined) {
        payload.add_ons = updates.aiDetails.addOns.map((a) => ({
          id: a.id && !a.id.startsWith('add_') ? a.id : undefined,
          name: a.name,
          price: a.price,
          is_available: true,
        }));
      }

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

  bulkDeleteMenuItems: async (ids: string[]): Promise<void> => {
    if (!ids || ids.length === 0) return;
    try {
      await apiClient<ApiResponse<any>>('/restaurant/menu/items/bulk-delete', {
        method: 'POST',
        body: JSON.stringify({ ids }),
      });
      menuItemsStore = menuItemsStore.filter((i) => !ids.includes(i.id));
    } catch {
      for (const id of ids) {
        try {
          await catalogApi.deleteMenuItem(id);
        } catch {
          // ignore
        }
      }
    }
  },

  bulkImportItems: async (items: Omit<MenuItem, 'id'>[]): Promise<MenuItem[]> => {
    // 1. Fetch current categories from database
    await catalogApi.getCategories();

    // 2. Build local map for unique category names
    const categoryMap = new Map<string, string>();
    for (const cat of categoriesStore) {
      if (cat.id !== 'cat_all') {
        categoryMap.set(cat.name.trim().toLowerCase(), cat.id);
      }
    }

    // 3. Resolve / create each unique category ONCE
    const uniqueCatNames = Array.from(
      new Set(items.map((i) => (i.categoryName || 'General').trim()).filter(Boolean))
    );

    for (const catName of uniqueCatNames) {
      const key = catName.toLowerCase();
      if (!categoryMap.has(key)) {
        try {
          const createdCat = await catalogApi.createCategory({ name: catName });
          categoryMap.set(key, createdCat.id);
        } catch {
          await catalogApi.getCategories();
          const match = categoriesStore.find(
            (c) => c.id !== 'cat_all' && c.name.trim().toLowerCase() === key
          );
          if (match) {
            categoryMap.set(key, match.id);
          }
        }
      }
    }

    // 4. Import all items with resolved category ID
    const createdList: MenuItem[] = [];
    for (const item of items) {
      const catName = (item.categoryName || 'General').trim();
      const resolvedCatId = categoryMap.get(catName.toLowerCase()) || item.categoryId || '';

      const created = await catalogApi.createMenuItem({
        ...item,
        categoryName: catName,
        categoryId: resolvedCatId,
      });
      createdList.push(created);
    }

    // 5. Final sync of categories store
    await catalogApi.getCategories();

    return createdList;
  },

  deleteAddOnByName: async (name: string): Promise<void> => {
    try {
      await apiClient('/restaurant/menu/add-ons/delete-by-name', {
        method: 'POST',
        body: JSON.stringify({ name }),
      });
    } catch (err) {
      console.error('Failed to delete add-on by name on backend:', err);
    }
  },
};
