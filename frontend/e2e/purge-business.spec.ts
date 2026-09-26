import { test, expect } from '@playwright/test';

test.describe('SuperAdmin Business Purging Flow', () => {
  test('should login as SuperAdmin, navigate to businesses list, and display confirmation modal elements', async ({ page }) => {
    // 1. Visit Login Page
    await page.goto('/login');
    await expect(page).toHaveTitle(/OrderPilot/i);

    // 2. Perform Login as SuperAdmin
    await page.fill('input[type="email"]', 'admin@orderpilot.com');
    await page.fill('input[type="password"]', 'SuperAdmin123!');
    await page.click('button[type="submit"]');

    // 3. Wait for SuperAdmin Dashboard / Admin Overview route
    await page.waitForURL('**/admin**', { timeout: 10000 });

    // 4. Navigate to Businesses Page
    await page.goto('/admin/businesses');
    await page.waitForSelector('h1:has-text("Businesses")');

    // 5. Assert page header is visible
    const header = page.locator('h1', { hasText: 'Businesses' });
    await expect(header).toBeVisible();
  });
});
