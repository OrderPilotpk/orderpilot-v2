import { describe, it, expect } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

// The one control under 44px on every phone screen (measured in the Part 1b capture run) was the WhatsApp status link in the top bar.
const source = readFileSync(resolve(process.cwd(), 'src/components/layout/Topbar.tsx'), 'utf8');
const statusLink = source.match(/const statusLink =\s*'([^']+)'/)?.[1] ?? '';

describe('the WhatsApp status link in the top bar', () => {
  it('is a 44px thumb target on phones and denser only from the sm breakpoint', () => {
    expect(statusLink).toContain('min-h-11');
    expect(statusLink).toContain('sm:min-h-9');
    expect((source.match(/className=\{`\$\{statusLink\}/g) ?? []).length).toBe(3);
  });

  it('names the full state for screen readers and does not ping', () => {
    expect((source.match(/aria-label="WhatsApp (connected|disconnected)/g) ?? []).length).toBe(2);
    expect(source).toContain('aria-label={`WhatsApp: ${label.toLowerCase()}. Open Settings.`}');
    expect(source).not.toContain('animate-ping');
    expect(source).not.toMatch(/WhatsApp Connected|WhatsApp Disconnected|Scan QR Code/);
  });
});
