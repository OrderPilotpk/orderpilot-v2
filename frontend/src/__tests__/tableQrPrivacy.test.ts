import { describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';
import { createTableQrDataUrl } from '../lib/tableQr';

const settingsSource = readFileSync(
  new URL('../features/tables/TableOrderingPage.tsx', import.meta.url),
  'utf8',
);

describe('table QR privacy', () => {
  it('renders the signed storefront payload locally as a data URL', async () => {
    const payload = 'https://business-a.orderpilot.pk/?table=7&table_token=abc123';
    const dataUrl = await createTableQrDataUrl(payload);

    expect(dataUrl).toMatch(/^data:image\/png;base64,/);
    expect(dataUrl).not.toContain('qrserver');
  });

  it('keeps preview, download, and print paths local', () => {
    expect(settingsSource).toContain('createTableQrDataUrl');
    expect(settingsSource).toContain('window.print()');
    expect(settingsSource).toContain('download={`table-${number}-qr.png`}');
    expect(settingsSource.toLowerCase()).not.toContain('api.qrserver.com');
    expect(settingsSource.toLowerCase()).not.toContain('chart.googleapis.com');
  });
});
