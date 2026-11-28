import { describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';

const read = (path: string) => readFileSync(new URL(path, import.meta.url), 'utf8');

/**
 * Since Phase 2 the server can refuse an approval (409: already approved, or pricing not set up — then the restaurant
 * stays pending) or a rejection (409: not pending). The SuperAdmin must see that message; a refusal that is only logged
 * to the console looks like a button that did nothing.
 */
describe('approval and rejection refusals', () => {
  it('are shown on the businesses list', () => {
    const list = read('../features/superadmin/pages/BusinessesListPage.tsx');
    const approve = list.slice(list.indexOf('const handleApproveBusiness'), list.indexOf('const handleRejectBusiness'));
    const reject = list.slice(list.indexOf('const handleRejectBusiness'), list.indexOf('const handleArchiveConfirm'));

    expect(approve).toMatch(/window\.alert\(\s*e instanceof Error && e\.message \? e\.message/);
    expect(reject).toMatch(/window\.alert\(\s*e instanceof Error && e\.message \? e\.message/);
  });

  it('are shown on the Business 360 page', () => {
    expect(read('../features/superadmin/pages/Business360DetailPage.tsx')).toMatch(/alert\(err\?\.message \|\| 'Failed to approve business'\)/);
  });
});
