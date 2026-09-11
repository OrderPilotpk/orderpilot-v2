import { Customer } from '../types';
import { mockCustomers } from '../mocks/mockData';

let customersStore = [...mockCustomers];

export const customersApi = {
  getCustomers: async (): Promise<Customer[]> => {
    await new Promise((r) => setTimeout(r, 60));
    return [...customersStore];
  },

  getCustomerById: async (id: string): Promise<Customer | undefined> => {
    await new Promise((r) => setTimeout(r, 40));
    return customersStore.find((c) => c.id === id);
  },

  updateCustomerNotes: async (id: string, notes: string): Promise<Customer> => {
    await new Promise((r) => setTimeout(r, 50));
    const index = customersStore.findIndex((c) => c.id === id);
    if (index === -1) throw new Error('Customer not found');
    const updated = { ...customersStore[index], notes };
    customersStore[index] = updated;
    return updated;
  },
};
