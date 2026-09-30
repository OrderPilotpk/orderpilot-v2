import { describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';

const settingsSource = readFileSync(
  new URL('../features/settings/SettingsPage.tsx', import.meta.url),
  'utf8',
);
const plansSource = readFileSync(
  new URL('../features/superadmin/pages/PlansBillingPage.tsx', import.meta.url),
  'utf8',
);
const businessHeaderSource = readFileSync(
  new URL('../features/superadmin/components/BusinessDetailHeader.tsx', import.meta.url),
  'utf8',
);
const businessAiPanelSource = readFileSync(
  new URL('../features/superadmin/ai/business/BusinessUsageApiPanel.tsx', import.meta.url),
  'utf8',
);

describe('billing refactor phase 1 product surface', () => {
  it('removes the restaurant technical Usage & API surface while preserving AI Preferences', () => {
    expect(settingsSource).not.toContain('UsageApiSettings');
    expect(settingsSource).not.toContain('Usage & API');
    expect(settingsSource).not.toContain('Business API');
    expect(settingsSource).not.toContain('Gemini API Key');
    expect(settingsSource).toContain('AI Preferences');
  });

  it('keeps plans read-only while exposing SuperAdmin-only BYOK and runtime controls', () => {
    expect(plansSource).toContain('Read-only');
    expect(plansSource).toContain('Disabled');
    expect(plansSource).not.toContain('EditPlanModal');
    expect(plansSource).not.toContain('ChangePlanModal');
    expect(plansSource).not.toContain('Change Plan');
    expect(businessHeaderSource).not.toContain('onClick={onChangePlanClick}');
    // Product policy changed after phase 1: owners remain locked out, while this
    // Business 360 panel is now the authorized SuperAdmin configuration surface.
    expect(businessAiPanelSource).toContain('Save key');
    expect(businessAiPanelSource).toContain('SuperAdmin-only runtime controls');
    expect(businessAiPanelSource).toContain('Save runtime policy');
    expect(businessAiPanelSource).toContain('BYOK credential');
  });
});
