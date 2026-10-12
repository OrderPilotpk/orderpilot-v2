import { describe, it, expect } from 'vitest';
import {
  loginSchema,
  signupSchema,
  menuItemSchema,
  quickOrderSchema,
} from '../lib/validations';

describe('Important Zod Schemas Validation', () => {
  describe('loginSchema', () => {
    it('should validate valid email and password', () => {
      const result = loginSchema.safeParse({
        email: 'owner@burgerhouse.pk',
        password: 'password123',
      });
      expect(result.success).toBe(true);
    });

    it('should reject invalid email format', () => {
      const result = loginSchema.safeParse({
        email: 'invalid-email',
        password: 'password123',
      });
      expect(result.success).toBe(false);
    });

    it('should reject passwords shorter than 6 characters', () => {
      const result = loginSchema.safeParse({
        email: 'owner@burgerhouse.pk',
        password: '123',
      });
      expect(result.success).toBe(false);
    });
  });

  describe('signupSchema', () => {
    it('should validate valid signup with agreed terms and strong password', () => {
      const result = signupSchema.safeParse({
        name: 'Ali Raza',
        email: 'ali@burgerhousehyd.pk',
        phone: '03001234567',
        password: 'Password123!',
        agreeTerms: true,
      });
      expect(result.success).toBe(true);
    });

    it('should reject password without mixed-case, number, or special character', () => {
      const result = signupSchema.safeParse({
        name: 'Ali Raza',
        email: 'ali@burgerhousehyd.pk',
        phone: '03001234567',
        password: 'securepassword123',
        agreeTerms: true,
      });
      expect(result.success).toBe(false);
    });

    it('should reject signup without agreed terms', () => {
      const result = signupSchema.safeParse({
        name: 'Ali Raza',
        email: 'ali@burgerhousehyd.pk',
        phone: '03001234567',
        password: 'Password123!',
        agreeTerms: false,
      });
      expect(result.success).toBe(false);
    });
  });

  describe('menuItemSchema', () => {
    it('should validate valid menu item with required fields', () => {
      const result = menuItemSchema.safeParse({
        name: 'Smash Beef Burger',
        categoryId: 'cat_burgers',
        price: 850,
        description: 'Double beef patty with melted cheddar cheese',
        imageUrl: 'https://images.unsplash.com/photo-1568901346375-23c9450c58cd',
        isAvailable: true,
      });
      expect(result.success).toBe(true);
    });

    it('should reject non-positive price', () => {
      const result = menuItemSchema.safeParse({
        name: 'Smash Beef Burger',
        categoryId: 'cat_burgers',
        price: -50,
      });
      expect(result.success).toBe(false);
    });

    it('should validate optional AI Details with variants and spice levels', () => {
      const result = menuItemSchema.safeParse({
        name: 'Crispy Zinger',
        categoryId: 'cat_burgers',
        price: 650,
        aiDetails: {
          aliases: ['Zinger Burger', 'Chicken Burger'],
          ingredients: ['Crispy chicken breast', 'Brioche bun', 'Mayo', 'Lettuce'],
          spiceLevel: 'medium',
          dietaryType: 'halal',
          servingSize: '1 Person',
          prepTimeMinutes: 12,
          variants: [{ id: 'v1', name: 'Double Patty', price: 200 }],
          addOns: [{ id: 'a1', name: 'Extra Cheese Slice', price: 60 }],
        },
      });
      expect(result.success).toBe(true);
    });
  });

  describe('quickOrderSchema', () => {
    it('should validate valid counter/phone order inputs', () => {
      const result = quickOrderSchema.safeParse({
        customerName: 'Muhammad Bilal',
        customerPhone: '03331122334',
        area: 'Latifabad Unit 7',
        deliveryAddress: 'House 42, Street 3',
        notes: 'Extra spicy please',
      });
      expect(result.success).toBe(true);
    });

    it('should reject missing delivery area', () => {
      const result = quickOrderSchema.safeParse({
        customerName: 'Muhammad Bilal',
        customerPhone: '03331122334',
        area: '',
        deliveryAddress: 'House 42, Street 3',
      });
      expect(result.success).toBe(false);
    });
  });
});
