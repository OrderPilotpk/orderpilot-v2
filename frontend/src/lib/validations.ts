import { z } from 'zod';

export const loginSchema = z.object({
  email: z.string().email('Please enter a valid business email'),
  password: z.string().min(6, 'Password must be at least 6 characters'),
  rememberMe: z.boolean().default(false),
});

export type LoginFormData = z.infer<typeof loginSchema>;

export const passwordSchema = z.string()
  .min(8, 'Password must be at least 8 characters long')
  .regex(/[A-Z]/, 'Password must contain at least one uppercase letter (A-Z)')
  .regex(/[a-z]/, 'Password must contain at least one lowercase letter (a-z)')
  .regex(/[0-9]/, 'Password must contain at least one number (0-9)')
  .regex(/[^A-Za-z0-9]/, 'Password must contain at least one special character (!@#$%^&*...)');

export function validatePassword(password: string): string | null {
  if (!password || password.length < 8) return 'Password must be at least 8 characters long.';
  if (!/[A-Z]/.test(password)) return 'Password must contain at least one uppercase letter (A-Z).';
  if (!/[a-z]/.test(password)) return 'Password must contain at least one lowercase letter (a-z).';
  if (!/[0-9]/.test(password)) return 'Password must contain at least one number (0-9).';
  if (!/[^A-Za-z0-9]/.test(password)) return 'Password must contain at least one special character (!@#$%^&*...).';
  return null;
}

export function normalizePakistaniPhone(val: string | null | undefined): string | null {
  if (!val) return null;
  const clean = val.trim().replace(/[\s\-]/g, '');
  if (!clean) return null;

  if (!/^\+?\d+$/.test(clean)) {
    return null;
  }

  if (/^\+923\d{9}$/.test(clean)) {
    return clean;
  }
  if (/^923\d{9}$/.test(clean)) {
    return `+${clean}`;
  }
  if (/^03\d{9}$/.test(clean)) {
    return `+92${clean.substring(1)}`;
  }
  if (/^3\d{9}$/.test(clean)) {
    return `+92${clean}`;
  }

  return null;
}

export const signupSchema = z.object({
  name: z.string().min(2, 'Name must be at least 2 characters'),
  email: z.string().email('Please enter a valid email address'),
  phone: z.string().refine((val) => normalizePakistaniPhone(val) !== null, {
    message: 'Please enter a valid Pakistani WhatsApp mobile number (e.g. 0312 3456789).',
  }),
  password: passwordSchema,
  agreeTerms: z.literal(true, {
    errorMap: () => ({ message: 'You must agree to the Terms of Service' }),
  }),
});

export type SignupFormData = z.infer<typeof signupSchema>;

export const menuItemSchema = z.object({
  name: z.string().min(2, 'Item name must be at least 2 characters'),
  categoryId: z.string().min(1, 'Please select a category'),
  price: z.number({ invalid_type_error: 'Price must be a number' }).positive('Price must be greater than 0'),
  description: z.string().optional().default(''),
  imageUrl: z.string().optional().default(''),
  isAvailable: z.boolean().default(true),
  aiDetails: z.object({
    aliases: z.array(z.string()).default([]),
    ingredients: z.array(z.string()).default([]),
    spiceLevel: z.enum(['none', 'mild', 'medium', 'hot']).default('mild'),
    dietaryType: z.enum(['halal', 'vegetarian', 'non_vegetarian', 'vegan', 'other']).default('halal'),
    servingSize: z.string().default('1 Person'),
    prepTimeMinutes: z.number().nonnegative().default(15),
    variants: z.array(
      z.object({
        id: z.string(),
        name: z.string().min(1, 'Variant name required'),
        price: z.number().nonnegative(),
      })
    ).default([]),
    addOns: z.array(
      z.object({
        id: z.string(),
        name: z.string().min(1, 'Add-on name required'),
        price: z.number().nonnegative(),
      })
    ).default([]),
  }).optional(),
});

export type MenuItemFormData = z.infer<typeof menuItemSchema>;

export const quickOrderSchema = z.object({
  customerName: z.string().min(2, 'Customer name must be at least 2 characters'),
  customerPhone: z.string().min(10, 'Valid phone number required'),
  area: z.string().min(2, 'Delivery area is required'),
  deliveryAddress: z.string().min(3, 'Address is required'),
  notes: z.string().optional(),
});

export type QuickOrderFormData = z.infer<typeof quickOrderSchema>;
