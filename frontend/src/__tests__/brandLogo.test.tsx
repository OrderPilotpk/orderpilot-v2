// @vitest-environment jsdom
import { afterEach, describe, expect, it } from 'vitest';
import { cleanup, render } from '@testing-library/react';
import { existsSync, readFileSync } from 'node:fs';
import { resolve } from 'node:path';

import { BrandLogo } from '../components/shared/BrandLogo';

afterEach(cleanup);

const root = resolve(__dirname, '../..');

describe('brand logo', () => {
  it('shows the light logo normally and the dark-mode logo only inside a dark theme', () => {
    const { container } = render(<BrandLogo className="h-9 w-auto" />);
    const light = container.querySelector('[data-brand-logo="light"]')!;
    const dark = container.querySelector('[data-brand-logo="dark"]')!;

    expect(light.getAttribute('src')).toBe('/brand/logo.png');
    expect(light.getAttribute('alt')).toBe('OrderPilot');
    expect(light.className).toContain('dark:hidden');
    expect(dark.getAttribute('src')).toBe('/brand/logo-dark.png');
    expect(dark.className).toContain('hidden');
    expect(dark.className).toContain('dark:block');
    // The dark copy is decoration: a screen reader must hear the name once.
    expect(dark.getAttribute('aria-hidden')).toBe('true');
    expect(dark.getAttribute('alt')).toBe('');
    expect(light.className).toContain('h-9');
  });
});

describe('icons the page and the installed app point to exist', () => {
  const inPublic = (url: string) => existsSync(resolve(root, 'public', url.replace(/^\//, '')));

  it('index.html: favicon and home-screen icon files exist', () => {
    const html = readFileSync(resolve(root, 'index.html'), 'utf8');
    const hrefs = [...html.matchAll(/<link[^>]+rel="(?:icon|apple-touch-icon)"[^>]*href="([^"]+)"/g)].map((m) => m[1]);

    expect(hrefs.length).toBeGreaterThanOrEqual(3);
    for (const href of hrefs) expect(inPublic(href), href).toBe(true);
    expect(html).toContain('/brand/favicon.ico');
  });

  it('manifest: every icon exists and the declared size is the real size', () => {
    const manifest = JSON.parse(readFileSync(resolve(root, 'public/manifest.webmanifest'), 'utf8'));

    for (const icon of manifest.icons as Array<{ src: string; sizes: string }>) {
      expect(inPublic(icon.src), icon.src).toBe(true);
      const png = readFileSync(resolve(root, 'public', icon.src.replace(/^\//, '')));
      const [w, h] = [png.readUInt32BE(16), png.readUInt32BE(20)];
      expect(`${w}x${h}`, icon.src).toBe(icon.sizes);
    }
  });
});
