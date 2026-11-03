// @vitest-environment jsdom
import { describe, it, expect, afterEach, vi } from 'vitest';
import { render, screen, cleanup } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';

const state: { connection: any } = { connection: {} };
vi.mock('../hooks/useWhatsAppConnection', () => ({
  useWhatsAppConnection: () => ({ connection: state.connection }),
}));

import { WhatsAppReconnectBanner } from '../components/layout/WhatsAppReconnectBanner';

function renderBanner() {
  return render(
    <MemoryRouter>
      <WhatsAppReconnectBanner />
    </MemoryRouter>
  );
}

describe('WhatsApp reconnect banner', () => {
  afterEach(() => cleanup());

  it('shows a clear warning with a link to reconnect when Meta rejected the token', () => {
    state.connection = {
      status: 'connected',
      transport: 'meta_cloud',
      lastError: 'META_TOKEN_INVALID: Error validating access token: The session has been invalidated',
    };

    renderBanner();

    expect(screen.getByRole('alert').textContent).toMatch(/not receiving replies/i);
    expect(screen.getByRole('link', { name: /Reconnect WhatsApp/i }).getAttribute('href')).toBe('/settings?tab=whatsapp');
  });

  it('shows nothing for a healthy connection', () => {
    state.connection = { status: 'connected', transport: 'meta_cloud', lastError: null };

    renderBanner();

    expect(screen.queryByTestId('whatsapp-reconnect-banner')).toBeNull();
  });

  it('shows nothing for an unrelated last error', () => {
    state.connection = { status: 'connected', transport: 'meta_cloud', lastError: 'Socket closed' };

    renderBanner();

    expect(screen.queryByTestId('whatsapp-reconnect-banner')).toBeNull();
  });

  it('shows nothing while the connection has not loaded yet', () => {
    state.connection = {};

    renderBanner();

    expect(screen.queryByTestId('whatsapp-reconnect-banner')).toBeNull();
  });
});
