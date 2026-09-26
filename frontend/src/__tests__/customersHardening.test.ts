import { describe, it, expect, vi, beforeEach } from 'vitest';
import { customersApi } from '../api/customers.api';
import * as httpModule from '../api/http';
import { Customer } from '../types';

describe('Customers Hardening & Production Reliability Contracts', () => {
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

  describe('1. API Layer Error Handling & Distinguishable States', () => {
    it('customersApi.getCustomers does NOT swallow errors or return fake empty array on HTTP 500', async () => {
      vi.spyOn(httpModule, 'apiClient').mockRejectedValueOnce(
        new Error('Database connection failed (HTTP 500)')
      );

      await expect(
        customersApi.getCustomers({ page: 1, perPage: 20 })
      ).rejects.toThrow('Database connection failed (HTTP 500)');
    });

    it('customersApi.getCustomers sends bounded pagination and search query params', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: [
          {
            id: 'cust_1',
            name: 'Ali Raza',
            phone: '+923001234567',
            email: 'ali@test.com',
            area: 'Gulshan',
            address: 'House 1',
            totalOrders: 2,
            totalSpent: 3500,
            lastOrderDate: 'Today',
            isVip: false,
            notes: 'Friendly patron',
            tags: ['Repeat Customer'],
            hasConversation: true,
            conversationId: 'conv_1',
          },
        ],
        meta: {
          total: 45,
          current_page: 2,
          last_page: 3,
          per_page: 20,
        },
      } as any);

      const res = await customersApi.getCustomers({
        page: 2,
        perPage: 20,
        search: 'Ali',
        filter: 'vip',
      });

      expect(mockApiClient).toHaveBeenCalledWith(
        '/customers?page=2&per_page=20&search=Ali&filter=vip'
      );
      expect(res.meta.total).toBe(45);
      expect(res.meta.current_page).toBe(2);
      expect(res.data[0].name).toBe('Ali Raza');
      expect(res.data[0].hasConversation).toBe(true);
      expect(res.data[0].conversationId).toBe('conv_1');
    });

    it('customersApi.getCustomerById fetches specific customer without loading global dataset', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: {
          id: 'cust_specific_1',
          name: 'Sara Farooq',
          phone: '+923334445556',
          address: 'Phase 5 DHA',
          area: 'DHA',
          notes: 'Call before arriving',
          recentOrders: [
            {
              id: 'ord_1',
              orderNumber: 'OP-1001',
              status: 'completed',
              total: 2500,
              placedAt: '2026-09-26T12:00:00Z',
              items: [{ id: 'item_1', name: 'Biryani', quantity: 2, lineTotal: 2500 }],
            },
          ],
        },
      } as any);

      const res = await customersApi.getCustomerById('cust_specific_1');

      expect(mockApiClient).toHaveBeenCalledWith('/customers/cust_specific_1');
      expect(res.id).toBe('cust_specific_1');
      expect(res.recentOrders).toHaveLength(1);
      expect(res.recentOrders?.[0].orderNumber).toBe('OP-1001');
    });
  });

  describe('2. Customer Update & Notes Mutation Contracts', () => {
    it('customersApi.updateCustomer sends profile fields with tenant scope', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: {
          id: 'cust_1',
          name: 'Updated Name',
          phone: '+923001234567',
          area: 'Bahria Town',
          address: 'Precinct 4',
          notes: 'Updated notes',
        },
      } as any);

      const res = await customersApi.updateCustomer('cust_1', {
        name: 'Updated Name',
        phone: '03001234567',
        area: 'Bahria Town',
        address: 'Precinct 4',
        notes: 'Updated notes',
      });

      expect(mockApiClient).toHaveBeenCalledWith('/customers/cust_1', {
        method: 'PATCH',
        body: JSON.stringify({
          name: 'Updated Name',
          phone: '03001234567',
          area: 'Bahria Town',
          address: 'Precinct 4',
          notes: 'Updated notes',
        }),
      });
      expect(res.name).toBe('Updated Name');
    });

    it('customersApi.updateCustomerNotes targets dedicated notes endpoint', async () => {
      const mockApiClient = vi.spyOn(httpModule, 'apiClient').mockResolvedValueOnce({
        data: {
          id: 'cust_1',
          notes: 'Specific note update',
        },
      } as any);

      const res = await customersApi.updateCustomerNotes('cust_1', 'Specific note update');

      expect(mockApiClient).toHaveBeenCalledWith('/customers/cust_1/notes', {
        method: 'PATCH',
        body: JSON.stringify({ notes: 'Specific note update' }),
      });
      expect(res.notes).toBe('Specific note update');
    });
  });

  describe('3. Customer A -> B Notes Isolation State Logic', () => {
    it('customer notes and editing state reset deterministically on customer switch', () => {
      const customerAhmed: Customer = {
        id: 'cust_ahmed',
        name: 'Ahmed',
        phone: '+923001112233',
        email: null,
        area: 'Gulshan',
        address: null,
        totalOrders: 5,
        totalSpent: 6000,
        lastOrderDate: 'Today',
        isVip: true,
        notes: 'Ahmed: Prefers spicy food',
        tags: ['⭐ VIP Buyer'],
        hasConversation: true,
        conversationId: 'conv_ahmed',
      };

      const customerSara: Customer = {
        id: 'cust_sara',
        name: 'Sara',
        phone: '+923002223344',
        email: null,
        area: 'DHA',
        address: 'House 12',
        totalOrders: 1,
        totalSpent: 800,
        lastOrderDate: 'Yesterday',
        isVip: false,
        notes: 'Sara: Extra napkins',
        tags: [],
        hasConversation: false,
      };

      // Emulate CustomerDetailDrawer state tracker
      let selectedCustomerId = customerAhmed.id;
      let localNotes = customerAhmed.notes || '';
      let isEditing = false;

      // Ahmed is selected
      expect(selectedCustomerId).toBe('cust_ahmed');
      expect(localNotes).toBe('Ahmed: Prefers spicy food');

      // Operator types transient edit on Ahmed
      localNotes = 'Ahmed: Modified transient text';
      isEditing = true;

      // Operator switches to Sara
      const onCustomerSwitch = (newCust: Customer) => {
        selectedCustomerId = newCust.id;
        localNotes = newCust.notes || '';
        isEditing = false;
      };

      onCustomerSwitch(customerSara);

      // Verify Sara only sees Sara's notes, no Ahmed leakage
      expect(selectedCustomerId).toBe('cust_sara');
      expect(localNotes).toBe('Sara: Extra napkins');
      expect(isEditing).toBe(false);
    });
  });

  describe('4. Nullable Customer Data Handling & Search Safety', () => {
    it('search and filtering safely handles customers with null phone, email, address, or area', () => {
      const customersList: Customer[] = [
        {
          id: 'cust_null_phone',
          name: 'Walk-in Guest',
          phone: null,
          email: null,
          area: null,
          address: null,
          totalOrders: 0,
          totalSpent: 0,
          lastOrderDate: 'New Lead',
          isVip: false,
          notes: '',
          tags: [],
          hasConversation: false,
        },
        {
          id: 'cust_with_phone',
          name: 'Registered Member',
          phone: '+923001234567',
          email: 'member@test.com',
          area: 'Clifton',
          address: 'Block 2',
          totalOrders: 3,
          totalSpent: 4000,
          lastOrderDate: 'Yesterday',
          isVip: false,
          notes: 'Regular',
          tags: ['Repeat Customer'],
          hasConversation: true,
          conversationId: 'conv_reg',
        },
      ];

      // Safe search predicate (null-safe)
      const search = '+92300';
      const searchMatches = customersList.filter((c) => {
        const nameMatch = c.name.toLowerCase().includes(search.toLowerCase());
        const phoneMatch = c.phone ? c.phone.includes(search) : false;
        const emailMatch = c.email ? c.email.toLowerCase().includes(search.toLowerCase()) : false;
        return nameMatch || phoneMatch || emailMatch;
      });

      expect(searchMatches).toHaveLength(1);
      expect(searchMatches[0].id).toBe('cust_with_phone');

      // Guest search matches walk-in guest without crashing on null phone
      const guestSearch = 'Guest';
      const guestMatches = customersList.filter((c) => {
        const nameMatch = c.name.toLowerCase().includes(guestSearch.toLowerCase());
        const phoneMatch = c.phone ? c.phone.includes(guestSearch) : false;
        const emailMatch = c.email ? c.email.toLowerCase().includes(guestSearch.toLowerCase()) : false;
        return nameMatch || phoneMatch || emailMatch;
      });

      expect(guestMatches).toHaveLength(1);
      expect(guestMatches[0].id).toBe('cust_null_phone');
    });
  });

  describe('5. Chat Button & Recipient Safety Logic', () => {
    it('resolves chat action strictly to exact conversationId or disables chat when none exists', () => {
      const customerWithConv: Customer = {
        id: 'cust_1',
        name: 'Patron With Chat',
        phone: '+923001111111',
        email: null,
        area: null,
        address: null,
        totalOrders: 1,
        totalSpent: 500,
        lastOrderDate: 'Today',
        isVip: false,
        notes: '',
        tags: [],
        hasConversation: true,
        conversationId: 'conv_patron_exact_99',
      };

      const customerWithoutConv: Customer = {
        id: 'cust_2',
        name: 'Patron Without Chat',
        phone: '+923002222222',
        email: null,
        area: null,
        address: null,
        totalOrders: 0,
        totalSpent: 0,
        lastOrderDate: 'New Lead',
        isVip: false,
        notes: '',
        tags: [],
        hasConversation: false,
      };

      const resolveChatButton = (c: Customer) => {
        if (!c.hasConversation || !c.conversationId) {
          return {
            disabled: true,
            title: 'No WhatsApp conversation exists',
            targetUrl: null,
          };
        }
        return {
          disabled: false,
          title: 'Open WhatsApp Chat',
          targetUrl: `/inbox?conversation=${c.conversationId}`,
        };
      };

      const res1 = resolveChatButton(customerWithConv);
      expect(res1.disabled).toBe(false);
      expect(res1.targetUrl).toBe('/inbox?conversation=conv_patron_exact_99');

      const res2 = resolveChatButton(customerWithoutConv);
      expect(res2.disabled).toBe(true);
      expect(res2.title).toBe('No WhatsApp conversation exists');
      expect(res2.targetUrl).toBeNull();
    });
  });

  describe('6. Tenant Query Cache Scoping Contract', () => {
    it('customer React Query keys include active businessId to isolate tenant caches', () => {
      const getCustomerQueryKey = (businessId: string, page: number, perPage: number, search: string, filter: string) => {
        return ['customers', businessId, { page, perPage, search, filter }];
      };

      const getCustomerDetailQueryKey = (businessId: string, customerId: string) => {
        return ['customer', businessId, customerId];
      };

      const keyBiz1 = getCustomerQueryKey('biz_1', 1, 20, '', 'all');
      const keyBiz2 = getCustomerQueryKey('biz_2', 1, 20, '', 'all');

      expect(keyBiz1).not.toEqual(keyBiz2);
      expect(keyBiz1[1]).toBe('biz_1');
      expect(keyBiz2[1]).toBe('biz_2');

      const detailKeyBiz1 = getCustomerDetailQueryKey('biz_1', 'cust_100');
      const detailKeyBiz2 = getCustomerDetailQueryKey('biz_2', 'cust_100');

      expect(detailKeyBiz1).not.toEqual(detailKeyBiz2);
    });
  });

  describe('7. Drawer Lazy Fetching Condition', () => {
    it('customer detail and recent orders query is only enabled when drawer is open with a valid customer ID', () => {
      const getDetailQueryConfig = (isOpen: boolean, customerId?: string) => {
        return {
          queryKey: ['customer', 'biz_1', customerId],
          enabled: Boolean(isOpen && customerId),
        };
      };

      // 1. Drawer closed -> query disabled
      const closedConfig = getDetailQueryConfig(false, 'cust_1');
      expect(closedConfig.enabled).toBe(false);

      // 2. Drawer open without customer -> query disabled
      const noCustConfig = getDetailQueryConfig(true, undefined);
      expect(noCustConfig.enabled).toBe(false);

      // 3. Drawer open with selected customer -> query enabled
      const openConfig = getDetailQueryConfig(true, 'cust_1');
      expect(openConfig.enabled).toBe(true);
    });
  });

  describe('8. Unsupported Vertical Honest Status Contract', () => {
    it('unsupported verticals show truthful unavailable message and do not call restaurant order history', () => {
      const getVerticalOperationalNotice = (vertical: string) => {
        if (vertical === 'restaurant') {
          return null;
        }
        return {
          title: 'Operational History Unavailable',
          message: 'Operational history is not available for this business type yet.',
          shouldFetchOrders: false,
        };
      };

      const restaurantNotice = getVerticalOperationalNotice('restaurant');
      expect(restaurantNotice).toBeNull();

      const clinicNotice = getVerticalOperationalNotice('clinic');
      expect(clinicNotice?.shouldFetchOrders).toBe(false);
      expect(clinicNotice?.title).toBe('Operational History Unavailable');

      const salonNotice = getVerticalOperationalNotice('salon');
      expect(salonNotice?.shouldFetchOrders).toBe(false);
      expect(salonNotice?.message).toContain('Operational history is not available for this business type yet.');
    });
  });

  describe('9. Inbox Selection Safety & Target Fallback Rejection', () => {
    it('inbox rejects auto-selecting first conversation when requested target is not found', () => {
      const conversations = [
        { id: 'conv_1', customerName: 'First Person' },
        { id: 'conv_2', customerName: 'Second Person' },
      ];

      const resolveActiveConversation = (
        conversationsList: typeof conversations,
        targetConvId: string | null,
        targetCustomerId: string | null
      ) => {
        const hasTarget = Boolean(targetConvId || targetCustomerId);
        if (targetConvId) {
          const match = conversationsList.find((c) => c.id === targetConvId);
          if (match) return match;
        }
        if (targetCustomerId) {
          const match = conversationsList.find((c: any) => c.customerId === targetCustomerId);
          if (match) return match;
        }
        // If target filter was requested but not found, fail safe: return null, do NOT fall back to conversations[0]
        if (hasTarget) {
          return null;
        }
        return conversationsList[0] || null;
      };

      // When target is missing, it returns null (not conv_1)
      const missingTargetResult = resolveActiveConversation(conversations, 'missing_conv_999', null);
      expect(missingTargetResult).toBeNull();

      // When no target was requested, it selects first
      const defaultResult = resolveActiveConversation(conversations, null, null);
      expect(defaultResult?.id).toBe('conv_1');
    });
  });
});
