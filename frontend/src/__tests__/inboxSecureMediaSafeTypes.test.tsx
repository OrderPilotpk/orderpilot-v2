// @vitest-environment jsdom
import React from 'react';
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, waitFor, cleanup, fireEvent } from '@testing-library/react';
import { SecureImagePreview, toSafeMediaBlob } from '../features/inbox/SecureMedia';
import * as httpModule from '../api/http';

// SEC-001: a sender controls the bytes of "images"; the dashboard must never render or open a blob of an unknown type.
describe('SEC-001 secure media only opens allowlisted blob types', () => {
  const originalCreate = URL.createObjectURL;
  const originalRevoke = URL.revokeObjectURL;
  let created: Blob[] = [];

  beforeEach(() => {
    vi.restoreAllMocks();
    created = [];
    URL.createObjectURL = vi.fn((blob: Blob) => {
      created.push(blob);
      return 'blob:http://localhost:5173/abc';
    });
    URL.revokeObjectURL = vi.fn();
  });

  afterEach(() => {
    cleanup();
    URL.createObjectURL = originalCreate;
    URL.revokeObjectURL = originalRevoke;
  });

  it('rebuilds unknown and active types as application/octet-stream', () => {
    for (const type of ['text/html', 'image/svg+xml', 'application/xhtml+xml', 'text/html; charset=utf-8', '']) {
      const out = toSafeMediaBlob(new Blob(['<script>alert(1)</script>'], { type }));
      expect(out.safe).toBe(false);
      expect(out.type).toBe('application/octet-stream');
      expect(out.blob.type).toBe('application/octet-stream');
    }
  });

  it('keeps allowlisted types and strips parameters', () => {
    const out = toSafeMediaBlob(new Blob(['x'], { type: 'image/png; foo=bar' }));
    expect(out.safe).toBe(true);
    expect(out.blob.type).toBe('image/png');
  });

  it('does not render or open a blob of unknown type; offers a download instead', async () => {
    vi.spyOn(httpModule, 'apiBlob').mockResolvedValueOnce(new Blob(['<html></html>'], { type: 'text/html' }));
    const openSpy = vi.spyOn(window, 'open').mockReturnValue(null);
    const clickSpy = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});

    render(<SecureImagePreview mediaUrl="/api/v1/conversations/c1/messages/m1/media" alt="Att" conversationId="c1" />);

    const button = await waitFor(() => screen.getByText('Download attachment'));
    expect(screen.queryByAltText('Att')).toBeNull();
    expect(created[0].type).toBe('application/octet-stream');

    fireEvent.click(button);
    expect(openSpy).not.toHaveBeenCalled();
    expect(clickSpy).toHaveBeenCalledTimes(1);
  });

  it('still renders real images as <img> and opens them in a new tab', async () => {
    vi.spyOn(httpModule, 'apiBlob').mockResolvedValueOnce(new Blob(['png'], { type: 'image/png' }));
    const openSpy = vi.spyOn(window, 'open').mockReturnValue(null);

    render(<SecureImagePreview mediaUrl="/api/v1/conversations/c1/messages/m2/media" alt="Att" conversationId="c1" />);

    const img = await waitFor(() => screen.getByAltText('Att'));
    fireEvent.click(img);
    expect(openSpy).toHaveBeenCalledTimes(1);
  });
});
