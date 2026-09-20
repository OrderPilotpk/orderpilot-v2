describe('SaaS Plans & Subscriptions E2E Suite', () => {
  beforeEach(() => {
    cy.viewport(1280, 800);
    cy.clearLocalStorage();
    cy.clearCookies();
  });

  describe('SuperAdmin Plans Management', () => {
    it('logs in as SuperAdmin, navigates to Plans & Billing, and updates plan price', () => {
      cy.intercept('POST', '/api/v1/auth/login').as('adminLogin');
      cy.intercept('GET', '/api/v1/superadmin/plans').as('getPlansReq');
      cy.intercept('PATCH', '/api/v1/superadmin/plans/*').as('updatePlanReq');

      // 1. Log in via UI as SuperAdmin
      cy.visit('/login');
      cy.get('#email').clear().type('admin@orderpilot.com');
      cy.get('#password').clear().type('SuperAdmin123!');
      cy.get('button[type="submit"]').click();

      // 2. Wait for login API response and navigation
      cy.wait('@adminLogin', { timeout: 25000 });
      cy.url({ timeout: 20000 }).should('include', '/admin');

      // 3. Click Plans & Billing in SuperAdmin Sidebar
      cy.get('aside', { timeout: 25000 }).contains('Plans & Billing', { timeout: 20000 }).should('be.visible').click();
      cy.url({ timeout: 20000 }).should('include', '/admin/plans');
      cy.wait('@getPlansReq', { timeout: 20000 });

      // 4. Verify Plan Cards and Entitlements Table
      cy.contains('Plans & Billing', { timeout: 20000 }).should('be.visible');
      cy.contains('Starter').should('be.visible');
      cy.contains('Pro').should('be.visible');
      cy.contains('Business').should('be.visible');
      cy.contains('Feature Entitlement Matrix').should('be.visible');

      // 5. Open Edit Plan Modal for Starter plan
      cy.contains('Starter').parents('.bg-white').find('button[title*="Edit"]').click();
      cy.contains('Edit Starter Plan').should('be.visible');

      // 6. Update Monthly Price to 9999
      cy.get('input[type="number"]').first().type('{selectall}9999');
      cy.contains('Save Plan Changes').click();
      cy.wait('@updatePlanReq', { timeout: 20000 });

      // 7. Verify updated price is rendered on page
      cy.contains('9,999', { timeout: 20000 }).should('be.visible');
    });
  });

  describe('Tenant Settings Subscription Tab', () => {
    it('logs in as Business Owner and verifies Subscription & Billing tab', () => {
      cy.intercept('POST', '/api/v1/auth/login').as('tenantLogin');

      // 1. Log in via UI as Tenant Owner
      cy.visit('/login');
      cy.get('#email').clear().type('owner@karachispice.com');
      cy.get('#password').clear().type('Password123!');
      cy.get('button[type="submit"]').click();

      // 2. Wait for login API response and navigation
      cy.wait('@tenantLogin', { timeout: 25000 });
      cy.url({ timeout: 20000 }).should('include', '/dashboard');

      // 3. Click Settings link in Tenant Sidebar
      cy.contains('Settings', { timeout: 20000 }).should('be.visible').click();
      cy.url().should('include', '/settings');

      // 4. Click Subscription & Billing tab button
      cy.contains('Subscription & Billing', { timeout: 20000 }).should('be.visible').click();

      // 5. Verify Subscription entitlements UI components
      cy.contains('Subscription & Plan Entitlements', { timeout: 20000 }).should('be.visible');
      cy.contains('Staff User Quota').should('be.visible');
      cy.contains('Active Feature Entitlements').should('be.visible');
      cy.contains('Direct WhatsApp QR Connection').should('be.visible');
    });
  });
});

