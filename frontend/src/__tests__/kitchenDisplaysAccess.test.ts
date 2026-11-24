import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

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

describe('Kitchen Displays settings access and security contract', () => {
  it.each(['owner', 'manager'])('%s receives the Kitchen Displays management tab and surface', (role) => {
    expect(['owner', 'manager']).toContain(role);
    expect(settingsSource).toContain("['owner', 'manager'].includes");
    // The section list shows Kitchen displays only to owners and managers (show: canManageKitchenDisplays).
    expect(settingsSource).toMatch(/value: 'kitchen_displays', label: 'Kitchen displays'[^}]*show: canManageKitchenDisplays \}/);
    expect(settingsSource).toContain('canManageKitchenDisplays && <TabsContent value="kitchen_displays"');
  });

  it('excludes operators from the Kitchen Displays management tab and surface', () => {
    expect(['owner', 'manager']).not.toContain('operator');
    // The section entry and its content are both gated on the same owner/manager check, and nothing else uses it.
    expect(settingsSource.match(/show: canManageKitchenDisplays/g)).toHaveLength(1);
    expect(settingsSource.match(/canManageKitchenDisplays &&/g)).toHaveLength(1);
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
