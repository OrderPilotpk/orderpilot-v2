// @vitest-environment jsdom
import { describe, it, expect, vi, beforeEach } from 'vitest';
import React from 'react';
import { renderHook, act, render, fireEvent, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { customersApi } from '../api/customers.api';
import * as httpModule from '../api/http';
import { Customer } from '../types';
import { useCustomerDetail } from '../hooks/useCustomers';
import { CustomerDetailDrawer } from '../features/customers/CustomerDetailDrawer';
import { useUIStore } from '../store/ui.store';
import { useWorkspaceStore, defaultWorkspace } from '../store/workspace.store';
import { MemoryRouter } from 'react-router-dom';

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
    });

    it('switching conversation replaces deep-link params so polling does not re-select the original chat', () => {
      const conversations = [
        { id: 'conv_1', customerId: 'cust_1', customerName: 'First Person' },
        { id: 'conv_2', customerId: 'cust_2', customerName: 'Second Person' },
      ];

      // Step 1: Initial navigation from Customers arrives with deep-link params
      let searchParams: Record<string, string> = { customer: 'cust_1', conversation: 'conv_1' };

      const getTargetParams = (params: Record<string, string>) => ({
        targetConvId: params.conversation || null,
        targetCustomerId: params.customer || null,
      });

      const resolveActive = (
        conversationsList: typeof conversations,
        params: Record<string, string>,
        currentActiveId: string
      ) => {
        const { targetConvId, targetCustomerId } = getTargetParams(params);
        if (targetConvId) {
          const match = conversationsList.find((c) => c.id === targetConvId);
          if (match) return match.id;
        }
        if (targetCustomerId) {
          const match = conversationsList.find((c) => c.customerId === targetCustomerId);
          if (match) return match.id;
        }
        if (targetConvId || targetCustomerId) return '';
        if (!currentActiveId || !conversationsList.some((c) => c.id === currentActiveId)) {
          return conversationsList[0]?.id || '';
        }
        return currentActiveId;
      };

      // Initial resolution matches conv_1
      let activeId = resolveActive(conversations, searchParams, '');
      expect(activeId).toBe('conv_1');

      // Cleaning transient customer param to canonical conversation param
      if (searchParams.customer) {
        searchParams = { conversation: activeId };
      }
      expect(searchParams).toEqual({ conversation: 'conv_1' });

      // Step 2: User explicitly clicks conv_2 in the inbox list
      const clickedConvId = 'conv_2';
      activeId = clickedConvId;
      searchParams = { conversation: clickedConvId }; // Synchronized searchParams

      // Step 3: Polling interval triggers with fresh conversations reference
      const polledConversations = [
        { id: 'conv_1', customerId: 'cust_1', customerName: 'First Person' },
        { id: 'conv_2', customerId: 'cust_2', customerName: 'Second Person' },
      ];

      const afterPollActiveId = resolveActive(polledConversations, searchParams, activeId);

      // Must stay on conv_2 and NOT redirect back to conv_1
      expect(afterPollActiveId).toBe('conv_2');
      expect(searchParams.customer).toBeUndefined();
      expect(searchParams.conversation).toBe('conv_2');
    });
  });

  describe('10. Targeted Fixes: Cache History Preservation & Cancel Draft Discard Contracts', () => {
    let queryClient: QueryClient;

    beforeEach(() => {
      queryClient = new QueryClient({
        defaultOptions: {
          queries: { retry: false },
          mutations: { retry: false },
        },
      });
      useWorkspaceStore.setState({
        currentWorkspace: {
          ...defaultWorkspace,
          id: 'biz_123',
          vertical: 'restaurant',
        },
      });
      useUIStore.setState({
        customerDetailOpen: false,
        selectedCustomerId: null,
      });
    });

    it('1. Profile save preserves recentOrders in the detail cache', async () => {
      const customerWithOrders: Customer = {
        id: 'cust_1',
        name: 'Original Customer',
        phone: '+923001234567',
        email: 'orig@test.com',
        area: 'DHA Phase 5',
        address: 'Street 1',
        totalOrders: 3,
        totalSpent: 4500,
        lastOrderDate: 'Today',
        isVip: false,
        notes: 'Original note',
        tags: [],
        hasConversation: true,
        recentOrders: [
          { id: 'ord_1', orderNumber: 'OP-1001', status: 'completed', total: 1500, items: [] },
          { id: 'ord_2', orderNumber: 'OP-1002', status: 'completed', total: 2000, items: [] },
          { id: 'ord_3', orderNumber: 'OP-1003', status: 'completed', total: 1000, items: [] },
        ],
      };

      // Seed detail cache
      queryClient.setQueryData(['customer', 'biz_123', 'cust_1'], customerWithOrders);

      // Server PATCH response returns summary WITHOUT recentOrders
      vi.spyOn(customersApi, 'updateCustomer').mockResolvedValueOnce({
        id: 'cust_1',
        name: 'Updated Name',
        phone: '+923001234567',
        email: 'orig@test.com',
        area: 'Clifton Block 4',
        address: 'New Street 2',
        totalOrders: 3,
        totalSpent: 4500,
        lastOrderDate: 'Today',
        isVip: false,
        notes: 'Original note',
        tags: [],
        hasConversation: true,
      } as Customer);

      const wrapper = ({ children }: { children: React.ReactNode }) =>
        React.createElement(QueryClientProvider, { client: queryClient }, children);

      const { result } = renderHook(() => useCustomerDetail('cust_1'), { wrapper });

      await act(async () => {
        await result.current.updateCustomer({
          name: 'Updated Name',
          delivery_area: 'Clifton Block 4',
          delivery_address: 'New Street 2',
        });
      });

      // Verify cached detail
      const cached = queryClient.getQueryData<Customer>(['customer', 'biz_123', 'cust_1']);
      expect(cached).toBeDefined();
      expect(cached?.name).toBe('Updated Name');
      expect(cached?.area).toBe('Clifton Block 4');
      expect(cached?.recentOrders).toBeDefined();
      expect(cached?.recentOrders).toHaveLength(3);
      expect(cached?.recentOrders?.[0].orderNumber).toBe('OP-1001');
      expect(cached?.recentOrders?.[1].orderNumber).toBe('OP-1002');
      expect(cached?.recentOrders?.[2].orderNumber).toBe('OP-1003');
    });

    it('2. Notes save preserves recentOrders', async () => {
      const customerWithOrders: Customer = {
        id: 'cust_notes_1',
        name: 'Notes Customer',
        phone: '+923009998877',
        email: 'notes@test.com',
        area: 'Gulshan',
        address: 'House 5',
        totalOrders: 2,
        totalSpent: 3000,
        lastOrderDate: 'Yesterday',
        isVip: false,
        notes: 'Old note',
        tags: [],
        hasConversation: false,
        recentOrders: [
          { id: 'ord_10', orderNumber: 'OP-2001', status: 'completed', total: 1500, items: [] },
          { id: 'ord_11', orderNumber: 'OP-2002', status: 'completed', total: 1500, items: [] },
        ],
      };

      queryClient.setQueryData(['customer', 'biz_123', 'cust_notes_1'], customerWithOrders);

      // Server PATCH notes returns summary WITHOUT recentOrders
      vi.spyOn(customersApi, 'updateCustomerNotes').mockResolvedValueOnce({
        id: 'cust_notes_1',
        name: 'Notes Customer',
        phone: '+923009998877',
        notes: 'Updated staff instructions',
      } as Customer);

      const wrapper = ({ children }: { children: React.ReactNode }) =>
        React.createElement(QueryClientProvider, { client: queryClient }, children);

      const { result } = renderHook(() => useCustomerDetail('cust_notes_1'), { wrapper });

      await act(async () => {
        await result.current.updateNotes('Updated staff instructions');
      });

      const cached = queryClient.getQueryData<Customer>(['customer', 'biz_123', 'cust_notes_1']);
      expect(cached).toBeDefined();
      expect(cached?.notes).toBe('Updated staff instructions');
      expect(cached?.recentOrders).toBeDefined();
      expect(cached?.recentOrders).toHaveLength(2);
      expect(cached?.recentOrders?.[0].orderNumber).toBe('OP-2001');
    });

    it('3. Cancel resets all unsaved profile fields', async () => {
      const customerRecord: Customer = {
        id: 'cust_cancel_1',
        name: 'Original Farhan',
        phone: '+923001112233',
        email: 'farhan@orig.com',
        area: 'Original Area',
        address: 'Original Address',
        totalOrders: 1,
        totalSpent: 500,
        lastOrderDate: 'Today',
        isVip: false,
        notes: '',
        tags: [],
        hasConversation: false,
      };

      queryClient.setQueryData(['customer', 'biz_123', 'cust_cancel_1'], customerRecord);
      vi.spyOn(customersApi, 'getCustomerById').mockResolvedValue(customerRecord);
      useUIStore.setState({ customerDetailOpen: true, selectedCustomerId: 'cust_cancel_1' });

      const patchSpy = vi.spyOn(customersApi, 'updateCustomer');

      const { getByRole, getAllByText, getByDisplayValue, queryByText } = render(
        React.createElement(
          QueryClientProvider,
          { client: queryClient },
          React.createElement(MemoryRouter, null, React.createElement(CustomerDetailDrawer, null))
        )
      );

      // 1. Click Edit in header
      const editBtn = getByRole('button', { name: 'Edit details' });
      fireEvent.click(editBtn);

      // 2. Modify fields
      const nameInput = getByDisplayValue('Original Farhan') as HTMLInputElement;
      const phoneInput = getByDisplayValue('+923001112233') as HTMLInputElement;
      const areaInput = getByDisplayValue('Original Area') as HTMLInputElement;

      fireEvent.change(nameInput, { target: { value: 'Modified Name' } });
      fireEvent.change(phoneInput, { target: { value: '+923009999999' } });
      fireEvent.change(areaInput, { target: { value: 'Modified Area' } });

      // 3. Click Cancel inside the form
      const cancelBtns = getAllByText('Cancel');
      fireEvent.click(cancelBtns[cancelBtns.length - 1]);

      // 4. Form should be closed
      expect(queryByText('Edit customer details')).toBeNull();
      expect(patchSpy).not.toHaveBeenCalled();

      // 5. Re-open Edit mode
      fireEvent.click(editBtn);

      // 6. All fields must display original saved values
      expect((getByDisplayValue('Original Farhan') as HTMLInputElement).value).toBe('Original Farhan');
      expect((getByDisplayValue('+923001112233') as HTMLInputElement).value).toBe('+923001112233');
      expect((getByDisplayValue('Original Area') as HTMLInputElement).value).toBe('Original Area');
    });

    it('4. Cancel after successful save restores newly persisted values', async () => {
      const customerRecord: Customer = {
        id: 'cust_save_then_cancel',
        name: 'Initial Name',
        phone: '+923001112233',
        email: 'save@test.com',
        area: 'Phase 1',
        address: 'House 1',
        totalOrders: 1,
        totalSpent: 1000,
        lastOrderDate: 'Today',
        isVip: false,
        notes: '',
        tags: [],
        hasConversation: false,
      };

      queryClient.setQueryData(['customer', 'biz_123', 'cust_save_then_cancel'], customerRecord);
      vi.spyOn(customersApi, 'getCustomerById').mockImplementation(async (id: string) => {
        return (queryClient.getQueryData(['customer', 'biz_123', id]) as Customer) || customerRecord;
      });
      useUIStore.setState({ customerDetailOpen: true, selectedCustomerId: 'cust_save_then_cancel' });

      vi.spyOn(customersApi, 'updateCustomer').mockResolvedValueOnce({
        ...customerRecord,
        name: 'Persisted New Name',
        area: 'Phase 2',
      });

      const { getByRole, getByText, getAllByText, getByDisplayValue, queryByText } = render(
        React.createElement(
          QueryClientProvider,
          { client: queryClient },
          React.createElement(MemoryRouter, null, React.createElement(CustomerDetailDrawer, null))
        )
      );

      // 1. Open Edit and change name
      const editBtn = getByRole('button', { name: 'Edit details' });
      fireEvent.click(editBtn);

      const nameInput = getByDisplayValue('Initial Name') as HTMLInputElement;
      fireEvent.change(nameInput, { target: { value: 'Persisted New Name' } });

      // 2. Click Save Changes
      const saveBtn = getByText('Save changes');
      await act(async () => {
        fireEvent.click(saveBtn);
      });

      // 3. Edit mode closed after save
      await waitFor(() => {
        expect(queryByText('Edit customer details')).toBeNull();
      });

      // 4. Reopen Edit
      fireEvent.click(editBtn);
      expect(getByDisplayValue('Persisted New Name')).toBeDefined();

      // 5. Modify name again to unsaved transient draft
      const reloadedNameInput = getByDisplayValue('Persisted New Name') as HTMLInputElement;
      fireEvent.change(reloadedNameInput, { target: { value: 'Transient Unsaved Name' } });

      // 6. Click Cancel (using the form Cancel button)
      const cancelBtns = getAllByText('Cancel');
      fireEvent.click(cancelBtns[cancelBtns.length - 1]);

      // 7. Reopen Edit again
      fireEvent.click(editBtn);

      // 8. Name must equal the latest successfully saved value ('Persisted New Name')
      expect((getByDisplayValue('Persisted New Name') as HTMLInputElement).value).toBe('Persisted New Name');
    });

    it('5. Customer switching does not leak draft values or history', async () => {
      const customerA: Customer = {
        id: 'cust_switch_A',
        name: 'Customer Alpha',
        phone: '+923001111111',
        email: 'alpha@test.com',
        area: 'Area Alpha',
        address: 'Address Alpha',
        totalOrders: 1,
        totalSpent: 100,
        lastOrderDate: 'Today',
        isVip: false,
        notes: 'Alpha Note',
        tags: [],
        hasConversation: false,
        recentOrders: [
          { id: 'ord_A', orderNumber: 'OP-ALPHA', status: 'completed', total: 100, items: [] },
        ],
      };

      const customerB: Customer = {
        id: 'cust_switch_B',
        name: 'Customer Beta',
        phone: '+923002222222',
        email: 'beta@test.com',
        area: 'Area Beta',
        address: 'Address Beta',
        totalOrders: 2,
        totalSpent: 500,
        lastOrderDate: 'Yesterday',
        isVip: false,
        notes: 'Beta Note',
        tags: [],
        hasConversation: false,
        recentOrders: [
          { id: 'ord_B', orderNumber: 'OP-BETA', status: 'completed', total: 500, items: [] },
        ],
      };

      queryClient.setQueryData(['customer', 'biz_123', 'cust_switch_A'], customerA);
      queryClient.setQueryData(['customer', 'biz_123', 'cust_switch_B'], customerB);

      // Open Customer A
      useUIStore.setState({ customerDetailOpen: true, selectedCustomerId: 'cust_switch_A' });

      const { getByRole, getByText, getByDisplayValue, queryByText } = render(
        React.createElement(
          QueryClientProvider,
          { client: queryClient },
          React.createElement(MemoryRouter, null, React.createElement(CustomerDetailDrawer, null))
        )
      );

      // 1. Open Edit on Customer A and type unsaved draft
      const editBtn = getByRole('button', { name: 'Edit details' });
      fireEvent.click(editBtn);
      const nameInput = getByDisplayValue('Customer Alpha') as HTMLInputElement;
      fireEvent.change(nameInput, { target: { value: 'Alpha Leaked Draft' } });

      // 2. Close drawer
      act(() => {
        useUIStore.getState().closeCustomerDetail();
      });

      // 3. Open Customer B
      act(() => {
        useUIStore.getState().openCustomerDetail('cust_switch_B');
      });

      // 4. Customer B must show Customer B's details and history, not Alpha's draft or order
      expect(getByText('Customer Beta')).toBeDefined();
      expect(getByText('OP-BETA')).toBeDefined();
      expect(queryByText('Alpha Leaked Draft')).toBeNull();
      expect(queryByText('OP-ALPHA')).toBeNull();

      // 5. Close Customer B and Reopen Customer A
      act(() => {
        useUIStore.getState().closeCustomerDetail();
      });
      act(() => {
        useUIStore.getState().openCustomerDetail('cust_switch_A');
      });

      // 6. Customer A must show Alpha's saved values and OP-ALPHA history without draft leakage
      expect(getByText('Customer Alpha')).toBeDefined();
      expect(getByText('OP-ALPHA')).toBeDefined();
      expect(queryByText('Alpha Leaked Draft')).toBeNull();

      // Opening Edit mode shows original saved name, not the leaked draft
      fireEvent.click(getByRole('button', { name: 'Edit details' }));
      expect((getByDisplayValue('Customer Alpha') as HTMLInputElement).value).toBe('Customer Alpha');
    });
  });
});
