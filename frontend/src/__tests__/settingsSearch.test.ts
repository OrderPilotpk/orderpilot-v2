import { describe, expect, it } from 'vitest';
import { filterSettingsSections } from '../features/settings/settingsSearch';

const sections = [
  { value: 'profile', label: 'Business profile', hint: 'Name, address, hours, delivery and order types', keywords: 'logo opening hours minimum order' },
  { value: 'whatsapp', label: 'WhatsApp', hint: 'The number customers message and order on', keywords: 'connect reconnect meta' },
  { value: 'account', label: 'Account', hint: 'Your name, email and password', keywords: 'login sign out' },
];

describe('filterSettingsSections', () => {
  it('keeps every section when the query is empty or blank', () => {
    expect(filterSettingsSections(sections, '')).toHaveLength(3);
    expect(filterSettingsSections(sections, '   ')).toHaveLength(3);
  });

  it('matches the name, the hint and the keywords, ignoring capitals', () => {
    expect(filterSettingsSections(sections, 'WHATSAPP').map((s) => s.value)).toEqual(['whatsapp']);
    expect(filterSettingsSections(sections, 'password').map((s) => s.value)).toEqual(['account']);
    expect(filterSettingsSections(sections, 'logo').map((s) => s.value)).toEqual(['profile']);
  });

  it('needs every word to match, in any order', () => {
    expect(filterSettingsSections(sections, 'order minimum').map((s) => s.value)).toEqual(['profile']);
    expect(filterSettingsSections(sections, 'password logo')).toEqual([]);
  });

  it('returns nothing for a word that appears nowhere', () => {
    expect(filterSettingsSections(sections, 'zzz')).toEqual([]);
  });
});
