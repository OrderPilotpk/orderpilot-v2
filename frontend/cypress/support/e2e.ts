import './commands';

// Ignore uncaught exceptions in app during test run to prevent spec failure on harmless warnings
Cypress.on('uncaught:exception', () => {
  return false;
});
