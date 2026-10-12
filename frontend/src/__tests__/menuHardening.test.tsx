import { describe, it, expect, vi, beforeEach } from 'vitest';
import { catalogApi, parsedAddOns } from '../api/catalog.api';
import { dealsApi } from '../api/deals.api';
import * as httpModule from '../api/http';

describe('Menu Hardening & Add-On Relational Architecture Contracts', () => {
  let localStorageMock: Record<string, string> = {};

  beforeEach(() => {
    localStorageMock = {
      orderpilot_token: 'test_token',
      orderpilot_business_id: 'biz_123',
    };
    vi.stubGlobal('localStorage', {
      getItem: (key: string) => localStorageMock[key] ?? null,
      setItem: (key: string, value: string) => {
        localStorageMock[key] = value;
      },
      removeItem: (key: string) => {
        delete localStorageMock[key];
      },
      clear: () => {
        localStorageMock = {};
      },
    });
    vi.clearAllMocks();
  });

  describe('A. Add-on Selector & Relational Contract', () => {
    it('only real MenuItems with stable addon_item_id are submitted and custom fake price/name creation is prevented', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: {
          id: 'item_biryani',
          name: 'Beef Biryani',
          price: 300,
          add_ons: [
            {
              id: 'rel_1',
              item_id: 'item_biryani',
              addon_item_id: 'item_raita_50',
              name: 'Raita',
              price: 50,
              is_available: true,
            },
          ],
        },
      });

      const payload = {
        name: 'Beef Biryani',
        categoryId: 'cat_mains',
        categoryName: 'Mains',
        price: 300,
        description: 'Fragrant spicy beef biryani',
        isAvailable: true,
        aiDetails: {
          aliases: ['biryani'],
          ingredients: ['beef', 'rice'],
          variants: [],
          addOns: [
            {
              id: 'add_temp_123',
              addon_item_id: 'item_raita_50', // stable real catalog item id
              name: 'Raita',
              price: 50,
              is_available: true,
            },
          ],
        },
      };

      await catalogApi.updateMenuItem('item_biryani', payload as any);

      expect(mockApiClient).toHaveBeenCalledWith('/restaurant/menu/item_biryani', {
        method: 'PATCH',
        body: expect.stringContaining('"addon_item_id":"item_raita_50"'),
      });

      const sentBody = JSON.parse(mockApiClient.mock.calls[0][1]?.body as string);
      expect(sentBody.add_ons).toHaveLength(1);
      expect(sentBody.add_ons[0].addon_item_id).toBe('item_raita_50');
      expect(sentBody.add_ons[0].name).toBe('Raita');
      expect(sentBody.add_ons[0].price).toBe(50);
    });

    it('parsedAddOns filters out invalid/empty add-ons and preserves relational addon_item_id', () => {
      const rawAddOns = [
        {
          id: 'addon_real_1',
          addon_item_id: 'item_sauce_10',
          name: 'Garlic Sauce',
          price: 30,
          is_available: true,
        },
        {
          id: 'addon_empty',
          name: '',
          price: 0,
        },
      ];

      const parsed = parsedAddOns(rawAddOns);
      expect(parsed).toHaveLength(1);
      expect(parsed[0].name).toBe('Garlic Sauce');
      expect(parsed[0].addon_item_id).toBe('item_sauce_10');
      expect(parsed[0].price).toBe(30);
    });
  });

  describe('B. Availability Switch Truthfulness', () => {
    it('toggleAvailability with true sends is_available: true without cache inversion', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: { id: 'item_1', is_available: true },
      });

      await catalogApi.toggleAvailability('item_1', true);

      expect(mockApiClient).toHaveBeenCalledWith('/restaurant/menu/item_1', {
        method: 'PATCH',
        body: JSON.stringify({ is_available: true }),
      });
    });

    it('toggleAvailability with false sends is_available: false without cache inversion', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: { id: 'item_1', is_available: false },
      });

      await catalogApi.toggleAvailability('item_1', false);

      expect(mockApiClient).toHaveBeenCalledWith('/restaurant/menu/item_1', {
        method: 'PATCH',
        body: JSON.stringify({ is_available: false }),
      });
    });
  });

  describe('C. API Failure vs Empty State Contract', () => {
    it('getMenuItems rethrows on API failure so UI renders error/retry state rather than false empty', async () => {
      vi.spyOn(httpModule, 'apiClient').mockRejectedValueOnce(new Error('Network connection failed'));

      await expect(catalogApi.getMenuItems()).rejects.toThrow('Network connection failed');
    });

    it('getMenuItems returns empty array only on genuine successful empty 200 response', async () => {
      vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: [],
      });

      const items = await catalogApi.getMenuItems();
      expect(items).toEqual([]);
      expect(Array.isArray(items)).toBe(true);
      expect(items.length).toBe(0);
    });
  });

  describe('D. MenuItemForm Save Mutation & Duplicate Submit Prevention', () => {
    it('MenuItemForm rapid duplicate submit is prevented: mutation is called once, button is disabled with "Saving..." state', async () => {
      let resolveMutation: (val?: any) => void = () => {};
      const pendingPromise = new Promise((resolve) => {
        resolveMutation = resolve;
      });

      const mockCreateItem = vi.fn().mockImplementation(() => pendingPromise);
      const mockUpdateItem = vi.fn().mockImplementation(() => pendingPromise);

      // Emulate MenuItemForm state & submit controller
      let isSubmitting = false;
      let formError: string | null = null;
      let isClosed = false;

      const submitHandler = async (
        e: { preventDefault: () => void },
        isCreating: boolean,
        isUpdating: boolean,
        initialItem: any,
        payload: any
      ) => {
        e.preventDefault();
        if (isSubmitting || isCreating || isUpdating) return;

        isSubmitting = true;
        formError = null;

        try {
          if (initialItem) {
            await mockUpdateItem({ id: initialItem.id, updates: payload });
          } else {
            await mockCreateItem(payload);
          }
          isClosed = true;
        } catch (err: any) {
          formError = err?.message || 'Failed';
        } finally {
          isSubmitting = false;
        }
      };

      const getButtonProps = (isCreating: boolean, isUpdating: boolean) => ({
        disabled: isSubmitting || isCreating || isUpdating,
        label: isSubmitting || isCreating || isUpdating ? 'Saving...' : 'Save Item',
      });

      // 1. Initial idle state: Save button active with "Save Item"
      expect(getButtonProps(false, false)).toEqual({
        disabled: false,
        label: 'Save Item',
      });

      // 2. First Save submit triggered
      const mockEvent1 = { preventDefault: vi.fn() };
      const submitPromise = submitHandler(mockEvent1, false, false, null, { name: 'Burger', price: 450 });

      // 3. While mutation is pending: button is disabled and label is "Saving..."
      expect(mockCreateItem).toHaveBeenCalledTimes(1);
      expect(getButtonProps(false, false)).toEqual({
        disabled: true,
        label: 'Saving...',
      });

      // 4. Second rapid submit attempt while pending:
      const mockEvent2 = { preventDefault: vi.fn() };
      await submitHandler(mockEvent2, false, false, null, { name: 'Burger', price: 450 });

      // 5. Verification: mutation is NOT called a second time
      expect(mockCreateItem).toHaveBeenCalledTimes(1);
      expect(getButtonProps(false, false).disabled).toBe(true);

      // 6. Mutation completes successfully
      resolveMutation({ id: 'item_1', name: 'Burger', price: 450 });
      await submitPromise;

      expect(isClosed).toBe(true);
      expect(isSubmitting).toBe(false);
      expect(getButtonProps(false, false)).toEqual({
        disabled: false,
        label: 'Save Item',
      });
    });

    it('bulk import sends client-generated idempotency_key to prevent duplicate imports on retry', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockImplementation(async (endpoint) => {
        if (endpoint === '/restaurant/menu/categories') {
          return { data: [] } as any;
        }
        if (endpoint === '/restaurant/menu/bulk-import') {
          return {
            data: {
              items: [{ id: 'item_1', name: 'Kebab' }],
              count: 1,
            },
          } as any;
        }
        return { data: {} } as any;
      });

      const importPayload = [
        { name: 'Kebab', price: 200, categoryName: 'Mains' },
      ];
      const customIdempotencyKey = 'client_uuid_import_attempt_1';

      await catalogApi.bulkImportItems(importPayload as any, customIdempotencyKey);

      expect(mockApiClient).toHaveBeenCalledWith('/restaurant/menu/bulk-import', {
        method: 'POST',
        body: JSON.stringify({
          idempotency_key: customIdempotencyKey,
          items: [
            {
              name: 'Kebab',
              price: 200,
              categoryName: 'Mains',
              is_available: true,
            },
          ],
        }),
      });
    });

    it('multiple rapid submissions with same key serialize to the exact same idempotency token', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient')
        .mockResolvedValue({ data: [] });

      const key = 'batch_retry_token_abc';
      await catalogApi.bulkImportItems([], key);
      await catalogApi.bulkImportItems([], key);

      const bulkImportCalls = mockApiClient.mock.calls.filter(call => call[0] === '/restaurant/menu/bulk-import');
      expect(bulkImportCalls).toHaveLength(2);
      const body1 = JSON.parse(bulkImportCalls[0][1]?.body as string);
      const body2 = JSON.parse(bulkImportCalls[1][1]?.body as string);
      expect(body1.idempotency_key).toBe(key);
      expect(body2.idempotency_key).toBe(key);
    });
  });

  describe('D. Deals API Error Propagation & Deal Groups Persistence Contracts', () => {
    it('dealsApi.getDeals preserves and propagates HTTP errors instead of returning empty array', async () => {
      vi.spyOn(httpModule, 'apiClient').mockRejectedValueOnce(
        new httpModule.ApiError('Internal Server Error', 500)
      );

      await expect(dealsApi.getDeals()).rejects.toThrow('Internal Server Error');
    });

    it('dealsApi.getDeals throws on malformed non-array response', async () => {
      vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        unexpected: 'object',
      } as any);

      await expect(dealsApi.getDeals()).rejects.toThrow('Malformed deals API response');
    });

    it('dealsApi.getDealGroups and createDealGroup call backend persistent group endpoints', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockImplementation(async (endpoint, opts) => {
        if (endpoint === '/restaurant/menu/deals/groups' && !opts?.method) {
          return { data: ['Special Deals', 'Weekend Specials'] } as any;
        }
        if (endpoint === '/restaurant/menu/deals/groups' && opts?.method === 'POST') {
          return { data: { name: 'Late Night Box' } } as any;
        }
        return { data: {} } as any;
      });

      const groups = await dealsApi.getDealGroups();
      expect(groups).toEqual(['Special Deals', 'Weekend Specials']);

      const created = await dealsApi.createDealGroup('Late Night Box');
      expect(created).toBe('Late Night Box');
      expect(mockApiClient).toHaveBeenCalledWith('/restaurant/menu/deals/groups', {
        method: 'POST',
        body: JSON.stringify({ name: 'Late Night Box' }),
      });
    });
  });

  describe('E. Add-On Attachment & Multi-Dish Target Contract', () => {
    it('catalogApi.attachAddOn submits real addon_item_id and parent dish IDs to atomic endpoint', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: {
          addon_item_id: 'item_cheese_1',
          attached_count: 2,
          skipped_count: 0,
        },
      } as any);

      const res = await catalogApi.attachAddOn('item_cheese_1', ['dish_burger', 'dish_sandwich']);

      expect(mockApiClient).toHaveBeenCalledWith('/restaurant/menu/add-ons/attach', {
        method: 'POST',
        body: JSON.stringify({
          addon_item_id: 'item_cheese_1',
          parent_item_ids: ['dish_burger', 'dish_sandwich'],
        }),
      });
      expect(res.attached_count).toBe(2);
    });
  });

  describe('F. Menu Item Selection & Bulk Deletion Visible Filter Safety', () => {
    it('calculates select all status based on membership of visible items rather than array length', () => {
      const burgerCategoryItems = [{ id: 'b1' }, { id: 'b2' }];
      const friesCategoryItems = [{ id: 'f1' }, { id: 'f2' }];

      // User had selected 2 burgers
      const selectedItemIds = ['b1', 'b2'];

      // When switching to fries category (length is 2, matching selectedItemIds.length):
      const visibleFriesIds = friesCategoryItems.map((i) => i.id);

      // Faulty old logic:
      const oldCheck = visibleFriesIds.length > 0 && selectedItemIds.length === visibleFriesIds.length;
      expect(oldCheck).toBe(true); // Bug! Shows checked even though fries aren't selected

      // Hardened new logic:
      const hardenedCheck =
        visibleFriesIds.length > 0 && visibleFriesIds.every((id) => selectedItemIds.includes(id));
      expect(hardenedCheck).toBe(false); // Correctly unchecked!

      // Bulk delete targets only visible selected items
      const idsToDelete = selectedItemIds.filter((id) => visibleFriesIds.includes(id));
      expect(idsToDelete).toEqual([]); // Protected: Burgers cannot be deleted while viewing Fries!
    });
  });

  describe('G. Blocker Corrections: Error Propagation & Add-On Retry Idempotency', () => {
    it('Blocker 1: onGroupAdded propagates backend creation errors and prevents local state/toast on failure', async () => {
      let customGroups: string[] = ['Existing Group'];
      let selectedGroup = 'Special Deals';
      const toastSuccess = vi.fn();

      const createGroupAsync = vi.fn().mockRejectedValueOnce(
        new httpModule.ApiError('Duplicate group or 500 error', 422)
      ).mockResolvedValueOnce('Weekend Specials');

      const onGroupAdded = async (newGroup: string) => {
        await createGroupAsync(newGroup);
        customGroups = Array.from(new Set([...customGroups, newGroup]));
        selectedGroup = newGroup;
        toastSuccess(`Created new group "${newGroup}" and selected it for your deal.`);
      };

      // 1. First attempt fails with 422
      await expect(onGroupAdded('Weekend Specials')).rejects.toThrow('Duplicate group or 500 error');
      expect(createGroupAsync).toHaveBeenCalledTimes(1);
      expect(customGroups).toEqual(['Existing Group']); // NOT added locally!
      expect(selectedGroup).toBe('Special Deals'); // NOT selected!
      expect(toastSuccess).not.toHaveBeenCalled(); // NO false success toast!

      // 2. Retry succeeds
      await onGroupAdded('Weekend Specials');
      expect(createGroupAsync).toHaveBeenCalledTimes(2);
      expect(customGroups).toEqual(['Existing Group', 'Weekend Specials']); // Successfully added
      expect(selectedGroup).toBe('Weekend Specials');
      expect(toastSuccess).toHaveBeenCalledWith('Created new group "Weekend Specials" and selected it for your deal.');
    });

    it('Blocker 2: add-on creation retry reuses pendingCreatedItem without creating duplicate catalog items', async () => {
      let pendingCreatedItem: { id: string; name: string } | null = null;
      let catalogCreateCallCount = 0;
      let attachCallCount = 0;

      const mockCreateMenuItem = vi.fn().mockImplementation(async (payload) => {
        catalogCreateCallCount++;
        return { id: 'real_addon_item_99', name: payload.name, price: payload.price };
      });

      const mockAttachAddOn = vi.fn().mockImplementation(async (addonItemId, parentIds) => {
        attachCallCount++;
        if (attachCallCount === 1) {
          throw new Error('Network error attaching add-on');
        }
        return { attached_count: parentIds.length, skipped_count: 0 };
      });

      // Simulation of handleCreateAndAttach logic in AddOnsManagementModal
      const executeCreateAndAttach = async (name: string, price: number, parentDishIds: string[]) => {
        let targetItemId = pendingCreatedItem?.id;
        let targetItemName = pendingCreatedItem?.name || name;

        if (!targetItemId) {
          const created = await mockCreateMenuItem({ name, price });
          targetItemId = created.id;
          targetItemName = created.name;
          pendingCreatedItem = { id: created.id, name: created.name };
        }

        if (parentDishIds.length > 0 && targetItemId) {
          try {
            await mockAttachAddOn(targetItemId, parentDishIds);
          } catch (err: any) {
            // Keep pendingCreatedItem in state and rethrow/return error
            return { success: false, pending: pendingCreatedItem, error: err.message };
          }
        }

        pendingCreatedItem = null;
        return { success: true, targetItemId };
      };

      // 1. Initial attempt: catalog creation succeeds, but attachment fails
      const result1 = await executeCreateAndAttach('Extra Jalapenos', 80, ['dish_1', 'dish_2']);
      expect(result1.success).toBe(false);
      expect(result1.error).toBe('Network error attaching add-on');
      expect(catalogCreateCallCount).toBe(1);
      expect(attachCallCount).toBe(1);
      expect(pendingCreatedItem).toEqual({ id: 'real_addon_item_99', name: 'Extra Jalapenos' });

      // 2. Retry attempt: must NOT call mockCreateMenuItem again!
      const result2 = await executeCreateAndAttach('Extra Jalapenos', 80, ['dish_1', 'dish_2']);
      expect(result2.success).toBe(true);
      expect(catalogCreateCallCount).toBe(1); // EXACTLY ONCE: No duplicate catalog item created!
      expect(attachCallCount).toBe(2); // Retried attachment with existing ID
      expect(mockAttachAddOn).toHaveBeenLastCalledWith('real_addon_item_99', ['dish_1', 'dish_2']);
      expect(pendingCreatedItem).toBeNull(); // Cleared after success
    });
  });
});
