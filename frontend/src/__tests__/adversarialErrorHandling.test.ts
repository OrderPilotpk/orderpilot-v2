import { describe, it, expect, vi, beforeEach } from 'vitest';
import { ordersApi } from '../api/orders.api';
import { catalogApi } from '../api/catalog.api';
import { knowledgeApi } from '../api/knowledge.api';
import { broadcastsApi } from '../api/broadcasts.api';
import { ecommerceApi } from '../api/ecommerce.api';
import { salonApi } from '../api/salon.api';

// Mock the apiClient module
vi.mock('../api/http', () => ({
  apiClient: vi.fn(),
}));

import { apiClient } from '../api/http';

describe('Adversarial Error Handling & Zero-Fabrication Guarantees', () => {
  beforeEach(() => {
    vi.resetAllMocks();
  });

  describe('Orders API Adversarial Behavior', () => {
    it('API 500 on createOrder throws error and never fabricates a fake #ORD-xxxx object', async () => {
      vi.mocked(apiClient).mockRejectedValue(new Error('Internal Server Error 500: Database lock timeout'));

      await expect(
        ordersApi.createOrder({
          customerName: 'Ahmad Khan',
          customerPhone: '03001234567',
          type: 'delivery',
          items: [{ menuItemId: 'item-1', name: 'Burger', quantity: 1, price: 500 }],
        } as any)
      ).rejects.toThrow('Internal Server Error 500');
    });

    it('API 500 on verifyPayment throws error and never marks order as paid or confirmed', async () => {
      vi.mocked(apiClient).mockRejectedValue(new Error('Verification API unreachable: Connection refused'));

      await expect(
        ordersApi.verifyPayment('ord-12345')
      ).rejects.toThrow('Verification API unreachable');
    });

    it('API 500 on updateOrderStatus throws error and does not falsely return updated status', async () => {
      vi.mocked(apiClient).mockRejectedValue(new Error('500 Server Error: State machine collision'));

      await expect(
        ordersApi.updateOrderStatus('ord-12345', 'confirmed')
      ).rejects.toThrow('500 Server Error');
    });
  });

  describe('Catalog & Knowledge API Adversarial Behavior', () => {
    it('API 500 on createMenuItem throws error and never creates a fake local item with item_Date.now()', async () => {
      vi.mocked(apiClient).mockRejectedValue(new Error('Database unique constraint error'));

      await expect(
        catalogApi.createMenuItem({
          name: 'Spicy Burger',
          price: 650,
          categoryId: 'cat-12345678-1234-1234-1234-123456789abc',
          categoryName: 'Burgers',
          description: 'Juicy burger',
          isAvailable: true,
        } as any)
      ).rejects.toThrow('Database unique constraint error');
    });

    it('API 500 on createCategory throws error and does not fabricate a fake cat_Date.now()', async () => {
      vi.mocked(apiClient).mockRejectedValue(new Error('Category insertion failed on server'));

      await expect(
        catalogApi.createCategory({ name: 'New Exclusive Deals ' + Date.now() })
      ).rejects.toThrow('Category insertion failed on server');
    });

    it('API 500 on createFAQ throws error and does not fabricate a fake faq_Date.now()', async () => {
      vi.mocked(apiClient).mockRejectedValue(new Error('FAQ store unavailable'));

      await expect(
        knowledgeApi.createFAQ({
          question: 'What are your hours?',
          answer: 'We are open 9am to 10pm',
          category: 'Timings',
          isActive: true,
        })
      ).rejects.toThrow('FAQ store unavailable');
    });
  });

  describe('Disabled / Feature-Gated Verticals Zero-Fabrication Guarantees', () => {
    it('Broadcasts campaign creation throws error and does not fabricate delivered counts', async () => {
      await expect(
        broadcastsApi.createCampaign({
          name: 'Promo Blast',
          message: 'Get 20% off today!',
          targetAudience: 'all',
          recipientCount: 500,
        } as any)
      ).rejects.toThrow('Broadcast campaigns module is not enabled for this workspace.');
    });

    it('Ecommerce order creation throws explicit error rather than saving to in-memory store', async () => {
      await expect(
        ecommerceApi.createOrder({
          customerName: 'Ecommerce Customer',
          customerPhone: '03001234567',
          items: [],
          total: 2500,
          status: 'pending',
          paymentMethod: 'cod',
          paymentStatus: 'pending',
          shippingAddress: 'Gulberg Lahore',
        } as any)
      ).rejects.toThrow('Ecommerce vertical is not enabled for this workspace.');
    });

    it('Salon booking creation throws explicit error rather than saving to in-memory store', async () => {
      await expect(
        salonApi.createBooking({
          customerName: 'Salon Client',
          customerPhone: '03001234567',
          services: [],
          total: 3000,
          date: '2026-09-20',
          time: '14:00',
          status: 'confirmed',
          staffId: 'staff-1',
          staffName: 'Stylist A',
        } as any)
      ).rejects.toThrow('Salon vertical is not enabled for this workspace.');
    });
  });
});
