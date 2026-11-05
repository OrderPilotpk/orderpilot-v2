import { describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';

const read = (path: string) => readFileSync(new URL(path, import.meta.url), 'utf8');

const pages = {
  businessesList: read('../features/superadmin/pages/BusinessesListPage.tsx'),
  business360: read('../features/superadmin/pages/Business360DetailPage.tsx'),
  header: read('../features/superadmin/components/BusinessDetailHeader.tsx'),
  addBusiness: read('../features/superadmin/modals/AddBusinessModal.tsx'),
};

/**
 * The length of the free trial is a platform setting (Platform Settings > default trial days, 14 unless changed).
 * The admin screens must not decide it themselves: a hard-coded 3 once made every approved restaurant lock out
 * after 3 days.
 */
describe('free trial length', () => {
  it('is not hard-coded when approving a restaurant', () => {
    expect(pages.businessesList).not.toMatch(/trial_days\s*:/);
    expect(pages.business360).not.toMatch(/trial_days\s*:/);
  });

  it('is not written as a fixed number of days anywhere on the approval screens', () => {
    for (const source of Object.values(pages)) {
      expect(source).not.toMatch(/\b3[- ]day/i);
    }
  });
});
