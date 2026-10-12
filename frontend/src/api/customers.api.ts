import { Customer } from '../types';
import { apiClient } from './http';

export interface CustomersQueryOptions {
  page?: number;
  perPage?: number;
  search?: string;
  filter?: 'all' | 'vip' | 'frequent';
}

export interface CustomersListResponse {
  data: Customer[];
  meta: {
    total: number;
    current_page: number;
    last_page: number;
    per_page: number;
  };
}

export const customersApi = {
  getCustomers: async (options: CustomersQueryOptions = {}): Promise<CustomersListResponse> => {
    const params = new URLSearchParams();
    if (options.page) params.append('page', options.page.toString());
    if (options.perPage) params.append('per_page', options.perPage.toString());
    if (options.search && options.search.trim()) params.append('search', options.search.trim());
    if (options.filter && options.filter !== 'all') params.append('filter', options.filter);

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
