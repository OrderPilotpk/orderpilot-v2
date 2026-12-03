import { Customer } from '../types';
import { apiClient } from './http';

export type CustomerFilterValue = 'all' | 'vip' | 'frequent' | 'regulars' | 'new' | 'enquired' | 'at_risk';
export type CustomerChannelFilter = 'all' | 'whatsapp' | 'web' | 'qr_menu' | 'manual';
export type CustomerOrderTypeFilter = 'all' | 'delivery' | 'pickup' | 'dine_in';
export type CustomerSortValue = 'last_active' | 'top_spent' | 'most_orders';

export interface CustomerSegmentCounts {
  vip: number;
  regulars: number;
  new: number;
  at_risk: number;
  enquired: number;
}

export interface CustomersQueryOptions {
  page?: number;
  perPage?: number;
  search?: string;
  filter?: CustomerFilterValue;
  channel?: CustomerChannelFilter;
  orderType?: CustomerOrderTypeFilter;
  startDate?: string | null;
  endDate?: string | null;
  sort?: CustomerSortValue;
}

export interface CustomersListResponse {
  data: Customer[];
  meta: {
    total: number;
    current_page: number;
    last_page: number;
    per_page: number;
    segment_counts?: CustomerSegmentCounts;
  };
}

export const customersApi = {
  getCustomers: async (options: CustomersQueryOptions = {}): Promise<CustomersListResponse> => {
    const params = new URLSearchParams();
    if (options.page) params.append('page', options.page.toString());
    if (options.perPage) params.append('per_page', options.perPage.toString());
    if (options.search && options.search.trim()) params.append('search', options.search.trim());
    if (options.filter && options.filter !== 'all') params.append('filter', options.filter);
    if (options.channel && options.channel !== 'all') params.append('channel', options.channel);
    if (options.orderType && options.orderType !== 'all') params.append('order_type', options.orderType);
    if (options.startDate) params.append('start_date', options.startDate);
    if (options.endDate) params.append('end_date', options.endDate);
    if (options.sort && options.sort !== 'last_active') params.append('sort', options.sort);

    const queryString = params.toString();
    const url = `/customers${queryString ? `?${queryString}` : ''}`;
    const res = await apiClient<CustomersListResponse>(url);
    return res;
  },

  getCustomerById: async (id: string): Promise<Customer> => {
    const res = await apiClient<{ data: Customer }>(`/customers/${id}`);
    return res.data;
  },

  updateCustomer: async (id: string, data: Partial<Customer>): Promise<Customer> => {
    const res = await apiClient<{ data: Customer }>(`/customers/${id}`, {
      method: 'PATCH',
      body: JSON.stringify(data),
    });
    return res.data;
  },

  updateCustomerNotes: async (id: string, notes: string): Promise<Customer> => {
    const res = await apiClient<{ data: Customer }>(`/customers/${id}/notes`, {
      method: 'PATCH',
      body: JSON.stringify({ notes }),
    });
    return res.data;
  },
};
