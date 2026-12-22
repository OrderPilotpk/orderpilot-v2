import { MenuItem, MenuCategory } from '../types';
import { apiClient } from './http';

interface ApiResponse<T> {
  data: T;
  message?: string;
}

let menuItemsStore: MenuItem[] = [];
let categoriesStore: MenuCategory[] = [];

export function parsedAddOns(rawAddOns: any[]): Array<{
  id: string;
  addon_item_id?: string;
  name: string;
  price: number;
  is_available: boolean;
  variations?: any[];
}> {
  if (!Array.isArray(rawAddOns)) return [];
  return rawAddOns
    .filter((a) => a && (a.name || a.addon_item_id || a.addonItemId || a.addon_item?.name || a.addonItem?.name))
    .map((a: any) => {
      const resolvedAddonItemId = a.addon_item_id ? String(a.addon_item_id) : a.addonItemId ? String(a.addonItemId) : undefined;
      const resolvedName = (a.name || a.addon_item?.name || a.addonItem?.name || '').trim();
      const resolvedPrice = Number(a.addon_item?.price ?? a.addonItem?.price ?? a.price ?? 0);
      return {
        id: String(a.id || `add_${Math.random()}`),
        addon_item_id: resolvedAddonItemId,
        name: resolvedName,
        price: resolvedPrice,
        is_available: a.is_available !== undefined ? Boolean(a.is_available) : true,
        variations: Array.isArray(a.variations) ? a.variations : Array.isArray(a.options) ? a.options : undefined,
      };
    })
    .filter((a) => a.name.length > 0 || Boolean(a.addon_item_id));
}

function formatMenuItem(i: any): MenuItem {
  const rawVariants = i.variants || i.aiDetails?.variants || [];
  const rawAddOns = i.add_ons || i.addOns || i.aiDetails?.addOns || [];

  const parsedVariants = rawVariants.map((v: any) => ({
    id: String(v.id || `var_${Math.random()}`),
    name: v.name || '',
    price: Number(v.price_override ?? v.price ?? i.price ?? 0),
  }));

  const parsedAddOnsList = parsedAddOns(rawAddOns);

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
    is_addon: Boolean(i.is_addon ?? i.isAddon ?? false),
    created_at: i.created_at || undefined,
    updated_at: i.updated_at || undefined,
    addOns: parsedAddOnsList,
    add_ons: parsedAddOnsList,
    aliases: i.aliases || i.aiDetails?.aliases || [],
    ingredients: i.ingredients || i.aiDetails?.ingredients || [],
    spice_level: i.spice_level !== undefined ? i.spice_level : (i.aiDetails?.spiceLevel || null),
    dietary_type: i.dietary_type !== undefined ? i.dietary_type : (i.aiDetails?.dietaryType || null),
    serving_size: i.serving_size !== undefined ? i.serving_size : (i.aiDetails?.servingSize || null),
    prep_time_minutes: i.prep_time_minutes !== undefined ? (i.prep_time_minutes !== null ? Number(i.prep_time_minutes) : null) : (i.aiDetails?.prepTimeMinutes ?? null),
    aiDetails: {
      aliases: i.aliases || i.aiDetails?.aliases || [],
      ingredients: i.ingredients || i.aiDetails?.ingredients || [],
      spiceLevel: i.spice_level || i.aiDetails?.spiceLevel || null,
      dietaryType: i.dietary_type || i.aiDetails?.dietaryType || null,
      servingSize: i.serving_size !== undefined && i.serving_size !== null ? i.serving_size : (i.aiDetails?.servingSize || ''),
      prepTimeMinutes: i.prep_time_minutes !== undefined && i.prep_time_minutes !== null && i.prep_time_minutes !== '' ? Number(i.prep_time_minutes) : (i.aiDetails?.prepTimeMinutes ?? null),
      variants: parsedVariants,
      addOns: parsedAddOnsList,
    },
  };
}

function formatCategory(c: any): MenuCategory {
  return {
    id: c.id,
    name: c.name,
    description: c.description || '',
    itemCount: c.items_count || c.items?.length || c.itemCount || 0,
    sortOrder: c.sort_order ?? c.sortOrder ?? 0,
  };
}

/**
 * A forgiving identity for a category name, so one category written two ways is one category: ignores case, spacing, punctuation and a
 * plural ending ("Pizza", "Pizzas", " PIZZA " and "Pizza!" are the same; "Burgers" and "Burger" too). Used only to find an existing
 * category; the first spelling is the one kept.
 */
export function categoryKey(name: string): string {
  const words = name
    .normalize('NFKC')
    .toLowerCase()
    .replace(/[^\p{L}\p{N}]+/gu, ' ')
    .trim()
    .split(' ')
    .filter(Boolean)
    .map((w) => {
      if (w.length > 3 && /^[a-z]+$/.test(w)) {
        if (w.endsWith('ies')) return `${w.slice(0, -3)}y`;
        if (/(?:ses|xes|ches|shes)$/.test(w)) return w.slice(0, -2);
        if (w.endsWith('s') && !w.endsWith('ss')) return w.slice(0, -1);
      }
      return w;
    });
  return words.join(' ');
}

export const catalogApi = {
  getMenuItems: async (): Promise<MenuItem[]> => {
    const res = await apiClient<ApiResponse<any[]>>('/restaurant/menu/items');
    if (Array.isArray(res.data)) {
      menuItemsStore = res.data.map(formatMenuItem);
      return menuItemsStore;
    }
    return [];
  },

  getCategories: async (): Promise<MenuCategory[]> => {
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
  },

  updateCategory: async (id: string, updates: { name?: string; description?: string }): Promise<MenuCategory> => {
    const res = await apiClient<ApiResponse<any>>(`/restaurant/menu/categories/${id}`, {
      method: 'PATCH',
      body: JSON.stringify(updates),
    });
    const updated = formatCategory(res.data);
    const index = categoriesStore.findIndex((c) => c.id === id);
    if (index !== -1) categoriesStore[index] = { ...categoriesStore[index], ...updated };
    return updated;
  },

  deleteCategory: async (id: string): Promise<void> => {
    await apiClient<ApiResponse<any>>(`/restaurant/menu/categories/${id}`, {
      method: 'DELETE',
    });
    categoriesStore = categoriesStore.filter((c) => c.id !== id);
  },

  bulkDeleteCategories: async (ids: string[]): Promise<void> => {
    if (!ids || ids.length === 0) return;
    await apiClient<ApiResponse<any>>('/restaurant/menu/categories/bulk-delete', {
      method: 'POST',
      body: JSON.stringify({ ids }),
    });
    categoriesStore = categoriesStore.filter((c) => !ids.includes(c.id));
  },

  createMenuItem: async (item: Omit<MenuItem, 'id'>): Promise<MenuItem> => {
    let catId = item.categoryId;
    const isUuid = /^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/.test(catId || '');
    
    if (!catId || catId === 'cat_all' || !isUuid) {
      const catName = item.categoryName || 'General';
      let existingCat = categoriesStore.find(
        (c) => c.id !== 'cat_all' && c.name.toLowerCase() === catName.toLowerCase()
      );
      if (!existingCat) {
        existingCat = await catalogApi.createCategory({ name: catName });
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
        is_available: item.isAvailable,
        is_addon: Boolean(item.is_addon ?? (item as any).isAddon ?? false),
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
        add_ons: (item.addOns || item.add_ons || item.aiDetails?.addOns || []).map((a: any) => ({
          addon_item_id: a.addon_item_id || a.addonItemId || (a.id && !String(a.id).startsWith('add_') ? a.id : undefined),
          name: a.name,
          price: a.price,
          is_available: true,
        })),
      }),
    });
    const created = formatMenuItem(res.data);
    menuItemsStore = [created, ...menuItemsStore];
    return created;
  },

  /** Uploads the dish picture (already shrunk by prepareMenuImage); returns the address every screen uses. */
  uploadMenuItemImage: async (id: string, file: File): Promise<string | null> => {
    const body = new FormData();
    body.append('image', file);
    const res = await apiClient<ApiResponse<{ image_url: string | null }>>(`/restaurant/menu/${id}/image`, { method: 'POST', body });
    return res.data?.image_url ?? null;
  },

  deleteMenuItemImage: async (id: string): Promise<string | null> => {
    const res = await apiClient<ApiResponse<{ image_url: string | null }>>(`/restaurant/menu/${id}/image`, { method: 'DELETE' });
    return res.data?.image_url ?? null;
  },

  updateMenuItem: async (id: string, updates: Partial<MenuItem>): Promise<MenuItem> => {
    const payload: Record<string, any> = {};
    if (updates.name !== undefined) payload.name = updates.name;
    if (updates.description !== undefined) payload.description = updates.description;
    if (updates.price !== undefined) payload.price = updates.price;
    if (updates.isAvailable !== undefined) payload.is_available = updates.isAvailable;
    if (updates.is_addon !== undefined) payload.is_addon = updates.is_addon;
    if ((updates as any).isAddon !== undefined) payload.is_addon = (updates as any).isAddon;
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

    if (updates.updated_at !== undefined) payload.updated_at = updates.updated_at;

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
    const rawIncomingAddOns = updates.addOns || updates.add_ons || updates.aiDetails?.addOns;
    if (rawIncomingAddOns !== undefined) {
      payload.add_ons = rawIncomingAddOns.map((a: any) => ({
        id: a.id && !String(a.id).startsWith('add_') ? a.id : undefined,
        addon_item_id: a.addon_item_id || a.addonItemId || (a.id && !String(a.id).startsWith('add_') ? a.id : undefined),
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
  },

  toggleAvailability: async (id: string, desiredState?: boolean): Promise<MenuItem> => {
    const current = menuItemsStore.find((i) => i.id === id);
    const newStatus = desiredState !== undefined ? desiredState : (current ? !current.isAvailable : true);
    const res = await apiClient<ApiResponse<any>>(`/restaurant/menu/${id}`, {
      method: 'PATCH',
      body: JSON.stringify({ is_available: newStatus }),
    });
    const updated = formatMenuItem(res.data);
    const index = menuItemsStore.findIndex((i) => i.id === id);
    if (index !== -1) menuItemsStore[index] = updated;
    return updated;
  },

  deleteMenuItem: async (id: string): Promise<void> => {
    await apiClient<ApiResponse<any>>(`/restaurant/menu/${id}`, {
      method: 'DELETE',
    });
    menuItemsStore = menuItemsStore.filter((i) => i.id !== id);
  },

  bulkDeleteMenuItems: async (ids: string[]): Promise<void> => {
    if (!ids || ids.length === 0) return;
    await apiClient<ApiResponse<any>>('/restaurant/menu/items/bulk-delete', {
      method: 'POST',
      body: JSON.stringify({ ids }),
    });
    menuItemsStore = menuItemsStore.filter((i) => !ids.includes(i.id));
  },

  bulkImportItems: async (items: Omit<MenuItem, 'id'>[], customIdempotencyKey?: string): Promise<MenuItem[]> => {
    // 1. Fetch current categories from database
    await catalogApi.getCategories();

    // 2. Build local map of the categories that already exist, by a forgiving key (case, spacing, punctuation, plural: "Pizza" = "Pizzas")
    const categoryMap = new Map<string, string>();
    for (const cat of categoriesStore) {
      if (cat.id !== 'cat_all') {
        categoryMap.set(categoryKey(cat.name), cat.id);
      }
    }

    // 3. Resolve / create each unique category ONCE. Spellings of one category inside this import ("Pizza", "Pizzas") share the first one.
    const uniqueCatNames: string[] = [];
    const seenKeys = new Set<string>();
    for (const raw of items.map((i) => (i.categoryName || 'General').trim()).filter(Boolean)) {
      const k = categoryKey(raw);
      if (!seenKeys.has(k)) {
        seenKeys.add(k);
        uniqueCatNames.push(raw);
      }
    }

    const createdCategoryIds: string[] = [];
    for (const catName of uniqueCatNames) {
      const key = categoryKey(catName);
      if (!categoryMap.has(key)) {
        try {
          const createdCat = await catalogApi.createCategory({ name: catName });
          categoryMap.set(key, createdCat.id);
          createdCategoryIds.push(createdCat.id);
        } catch {
          await catalogApi.getCategories();
          const match = categoriesStore.find(
            (c) => c.id !== 'cat_all' && categoryKey(c.name) === key
          );
          if (match) {
            categoryMap.set(key, match.id);
          }
        }
      }
    }

    // 4. Import all items atomically in one transactional request
    const preparedItems = items.map((item) => {
      const catName = (item.categoryName || 'General').trim();
      const resolvedCatId = categoryMap.get(categoryKey(catName)) || item.categoryId || '';
      return {
        name: item.name,
        description: item.description,
        price: item.price,
        category_id: resolvedCatId || undefined,
        categoryName: catName,
        is_available: item.isAvailable ?? true,
        is_addon: (item as any).is_addon,
        variants: (item as any).variants || item.aiDetails?.variants,
        add_ons: (item as any).add_ons || item.aiDetails?.addOns,
        aliases: (item as any).aliases || item.aiDetails?.aliases,
        ingredients: (item as any).ingredients || item.aiDetails?.ingredients,
        spice_level: (item as any).spice_level ?? (item as any).spiceLevel ?? item.aiDetails?.spiceLevel,
        dietary_type: (item as any).dietary_type ?? (item as any).dietaryType ?? item.aiDetails?.dietaryType,
        serving_size: (item as any).serving_size ?? (item as any).servingSize ?? item.aiDetails?.servingSize,
        prep_time_minutes: (item as any).prep_time_minutes ?? (item as any).prepTimeMinutes ?? item.aiDetails?.prepTimeMinutes,
      };
    });

    const idempotencyKey = customIdempotencyKey || `import_${Date.now()}_${Math.random().toString(36).substring(2, 9)}`;
    const res = await apiClient<{ data: { items: any[] } }>('/restaurant/menu/bulk-import', {
      method: 'POST',
      body: JSON.stringify({
        idempotency_key: idempotencyKey,
        items: preparedItems,
      }),
    });

    const rawCreated = res?.data?.items || [];
    const formatted: MenuItem[] = rawCreated.map((it: any) => formatMenuItem(it));
    // A category this import created but no created item ended up in (the server skips items whose name already exists) would stay
    // behind empty: remove it. The server refuses to delete a category that holds items, so this can never remove real data.
    const usedCategoryIds = new Set(formatted.map((i) => i.categoryId));
    for (const id of createdCategoryIds.filter((c) => !usedCategoryIds.has(c))) {
      try { await catalogApi.deleteCategory(id); } catch { /* it holds items after all, or is already gone: leave it */ }
    }
    menuItemsStore = [...menuItemsStore, ...formatted];
    await catalogApi.getCategories();
    return formatted;
  },

  detachAddOn: async (addonId: string, parentItemId?: string): Promise<void> => {
    await apiClient('/restaurant/menu/add-ons/detach', {
      method: 'POST',
      body: JSON.stringify({ addon_id: addonId, parent_item_id: parentItemId }),
    });
  },

  attachAddOn: async (addonItemId: string, parentItemIds: string[]): Promise<any> => {
    const res = await apiClient<ApiResponse<any>>('/restaurant/menu/add-ons/attach', {
      method: 'POST',
      body: JSON.stringify({
        addon_item_id: addonItemId,
        parent_item_ids: parentItemIds,
      }),
    });
    return res?.data ?? res;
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
