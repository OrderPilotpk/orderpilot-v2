import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

const kitchenSource = readFileSync(
  new URL('../features/kitchen/KitchenPage.tsx', import.meta.url),
  'utf8',
);
const settingsSource = readFileSync(
  new URL('../features/settings/SettingsPage.tsx', import.meta.url),
  'utf8',
);
const managementApiSource = readFileSync(
  new URL('../api/kitchenStations.api.ts', import.meta.url),
  'utf8',
);
const sectionSource = readFileSync(
  new URL('../features/settings/KitchenDisplaysSection.tsx', import.meta.url),
  'utf8',
);

describe('Kitchen Displays access and security contract', () => {
  it.each(['owner', 'manager'])('%s receives the Kitchen Displays management tab and surface inside Kitchen', (role) => {
    expect(['owner', 'manager']).toContain(role);
    expect(kitchenSource).toContain("['owner', 'manager'].includes");
    expect(kitchenSource).toContain('<span>Kitchen displays</span>');
    expect(kitchenSource).toContain('canManageKitchenDisplays && activeTab === \'displays\'');
    expect(settingsSource).toContain('Navigate to="/kitchen?tab=displays"');
  });

  it('excludes operators from the Kitchen Displays management tab and surface', () => {
    expect(['owner', 'manager']).not.toContain('operator');
    // Both the tablist switcher and KitchenDisplaysSection surface are gated on canManageKitchenDisplays.
    expect(kitchenSource.match(/canManageKitchenDisplays &&/g)).toHaveLength(2);
  });

  it('uses the owner dashboard client and exposes no KDS credential material', () => {
    expect(managementApiSource).toContain("import { apiClient } from './http'");
    expect(managementApiSource).not.toContain('kdsApi');
    expect(managementApiSource).not.toMatch(/credential|digest|cookie/i);
    expect(sectionSource).not.toContain('kdsApi');
    expect(sectionSource).not.toMatch(/localStorage|sessionStorage/);
    expect(sectionSource).not.toMatch(/credential|digest|cookie/i);
  });
});
