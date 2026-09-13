import { Customer } from '../types';
import { apiClient } from './http';

interface ApiResponse<T> {
  data: T;
  message?: string;
}

export const customersApi = {
  getCustomers: async (): Promise<Customer[]> => {
    try {
      const res = await apiClient<ApiResponse<Customer[]>>('/customers');
      if (Array.isArray(res.data)) {
        return res.data;
      }
      return [];
    } catch {
      await new Promise((r) => setTimeout(r, 60));
      return [];
    }
  },

  getCustomerById: async (id: string): Promise<Customer | undefined> => {
    try {
      const res = await apiClient<ApiResponse<Customer>>(`/customers/${id}`);
      return res.data;
    } catch {
      await new Promise((r) => setTimeout(r, 40));
      return undefined;
    }
  },

  updateCustomerNotes: async (id: string, notes: string): Promise<Customer> => {
    const res = await apiClient<ApiResponse<Customer>>(`/customers/${id}`, {
      method: 'PATCH',
      body: JSON.stringify({ notes }),
    });
    return res.data;
  },
};
