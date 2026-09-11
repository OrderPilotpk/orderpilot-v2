import { describe, it, expect } from 'vitest';
import { restaurantConfig } from '../verticals/restaurant/config';
import { verticalRegistry, getVerticalConfig } from '../verticals/registry';

describe('Restaurant Vertical Configuration', () => {
  it('should define correct vertical identifier and metadata', () => {
    expect(restaurantConfig.id).toBe('restaurant');
    expect(restaurantConfig.name).toBe('Restaurant');
    expect(restaurantConfig.badge).toBe('Restaurant Mode');
  });

  it('should specify exact restaurant terminology for Pakistan market', () => {
    expect(restaurantConfig.terminology.operationsLabel).toBe('Orders');
    expect(restaurantConfig.terminology.operationsSingular).toBe('Order');
    expect(restaurantConfig.terminology.catalogLabel).toBe('Menu');
    expect(restaurantConfig.terminology.catalogSingular).toBe('Menu Item');
    expect(restaurantConfig.terminology.currencyPrefix).toBe('PKR');
  });

  it('should contain all required navigation routes', () => {
    const routeHrefs = restaurantConfig.navItems.map((item) => item.href);
    expect(routeHrefs).toContain('/dashboard');
    expect(routeHrefs).toContain('/orders');
    expect(routeHrefs).toContain('/menu');
    expect(routeHrefs).toContain('/customers');
    expect(routeHrefs).toContain('/inbox');
    expect(routeHrefs).toContain('/broadcast');
    expect(routeHrefs).toContain('/analytics');
    expect(routeHrefs).toContain('/knowledge');
    expect(routeHrefs).toContain('/settings');
  });

  it('should retrieve configuration from vertical registry or default to restaurant', () => {
    expect(getVerticalConfig('restaurant')).toEqual(restaurantConfig);
    expect(getVerticalConfig('unknown' as any)).toEqual(restaurantConfig);
    expect(verticalRegistry.restaurant).toBeDefined();
  });
});
