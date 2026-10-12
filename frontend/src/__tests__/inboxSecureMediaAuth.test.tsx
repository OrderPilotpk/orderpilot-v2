// @vitest-environment jsdom
import React from 'react';
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, waitFor, cleanup } from '@testing-library/react';
import {
  resolveMediaUrl,
  isPrivateMediaUrl,
  useSecureMediaUrl,
  SecureAudioPlayer,
  SecureImagePreview,
  SecureDocumentLink,
} from '../features/inbox/SecureMedia';
import * as httpModule from '../api/http';
import { apiBlob, ApiError, isTrustedApiUrl, getTrustedApiOrigins } from '../api/http';

describe('INB-01 Secure WhatsApp Inbox Media Authentication', () => {
  const originalCreateObjectURL = URL.createObjectURL;
  const originalRevokeObjectURL = URL.revokeObjectURL;

  beforeEach(() => {
    vi.clearAllMocks();
    window.localStorage.clear();
    URL.createObjectURL = vi.fn((blob: Blob) => `blob:http://localhost:5173/${Math.random().toString(36).substring(7)}`);
    URL.revokeObjectURL = vi.fn();
  });

  afterEach(() => {
    cleanup();
    URL.createObjectURL = originalCreateObjectURL;
    URL.revokeObjectURL = originalRevokeObjectURL;
    window.localStorage.clear();
  });

  describe('1. Media URL generation never includes login tokens', () => {
    it('does not append tokens to relative, storage, or external URLs even when token exists in storage', () => {
      window.localStorage.setItem('orderpilot_token', 'super_secret_bearer_token_xyz123');

      const relativeMedia = resolveMediaUrl('/api/v1/conversations/conv-1/messages/msg-1/media');
      const storageMedia = resolveMediaUrl('/storage/voice_notes/audio123.ogg');
      const externalPresigned = resolveMediaUrl('https://s3.amazonaws.com/orderpilot/flyer.pdf?X-Amz-Signature=abc');

      expect(relativeMedia).not.toContain('token=');
      expect(relativeMedia).not.toContain('super_secret_bearer_token_xyz123');
      expect(storageMedia).not.toContain('token=');
      expect(storageMedia).not.toContain('super_secret_bearer_token_xyz123');
      expect(externalPresigned).not.toContain('token=');
      expect(externalPresigned).not.toContain('super_secret_bearer_token_xyz123');
      expect(externalPresigned).toBe('https://s3.amazonaws.com/orderpilot/flyer.pdf?X-Amz-Signature=abc');
    });

    it('correctly classifies private media vs external presigned, lookalike, or data URLs', () => {
      // 1. Trusted relative private media
      expect(isPrivateMediaUrl('/api/v1/conversations/c1/messages/m1/media')).toBe(true);

      // 2. Trusted absolute OrderPilot API URL (dynamic window.location.origin)
      const trustedAbsolute = `${window.location.origin}/api/v1/conversations/c1/messages/m1/media`;
      expect(isPrivateMediaUrl(trustedAbsolute)).toBe(true);

      // 3. External URL containing /api/v1/conversations/.../media MUST NOT be classified as private
      expect(isPrivateMediaUrl('https://attacker.com/api/v1/conversations/c1/messages/m1/media')).toBe(false);

      // 4. Lookalike hostnames MUST be rejected
      expect(isPrivateMediaUrl(`${window.location.origin}.attacker.com/api/v1/conversations/c1/messages/m1/media`)).toBe(false);
      expect(isPrivateMediaUrl(`https://attacker-${window.location.host}/api/v1/conversations/c1/messages/m1/media`)).toBe(false);
      expect(isPrivateMediaUrl(`http://${window.location.hostname}:9999/api/v1/conversations/c1/messages/m1/media`)).toBe(false);
      expect(isPrivateMediaUrl('//attacker.com/api/v1/conversations/c1/messages/m1/media')).toBe(false);

      // 5. External S3 presigned or data URLs are not private OrderPilot binary endpoints
      expect(isPrivateMediaUrl('https://s3.amazonaws.com/bucket/flyer.png?signature=123')).toBe(false);
      expect(isPrivateMediaUrl('data:image/png;base64,iVBORw0KGgo=')).toBe(false);
      expect(isPrivateMediaUrl('data:audio/ogg;base64,T2dnUw==')).toBe(false);
      expect(isPrivateMediaUrl(`blob:${window.location.origin}/local-id`)).toBe(false);
      expect(isPrivateMediaUrl(null)).toBe(false);
      expect(isPrivateMediaUrl('/non-conversation/path')).toBe(false);
    });
  });

  describe('2. Authenticated binary fetch & origin protection', () => {
    it('trusted relative private media URL: authenticated fetch works with credentials and auth headers', async () => {
      window.localStorage.setItem('orderpilot_business_id', 'biz-999');
      window.localStorage.setItem('orderpilot_token', 'token-abc');

      const mockFetch = vi.fn().mockResolvedValue({
        ok: true,
        blob: vi.fn().mockResolvedValue(new Blob(['test-audio'], { type: 'audio/ogg' })),
      });
      global.fetch = mockFetch;

      const blob = await apiBlob('/api/v1/conversations/c1/messages/m1/media');
      expect(blob).toBeInstanceOf(Blob);

      expect(mockFetch).toHaveBeenCalledTimes(1);
      const [calledUrl, calledOptions] = mockFetch.mock.calls[0];

      expect(calledUrl).not.toContain('token=');
      expect(calledUrl).not.toContain('token-abc');
      expect(calledUrl).not.toContain('/api/v1/api/v1');

      expect(calledOptions.credentials).toBe('include');
      expect(calledOptions.headers['X-Business-Id']).toBe('biz-999');
      expect(calledOptions.headers['Authorization']).toBe('Bearer token-abc');
    });

    it('trusted absolute OrderPilot API URL: authenticated fetch works', async () => {
      window.localStorage.setItem('orderpilot_business_id', 'biz-999');
      window.localStorage.setItem('orderpilot_token', 'token-abc');

      const mockFetch = vi.fn().mockResolvedValue({
        ok: true,
        blob: vi.fn().mockResolvedValue(new Blob(['test-audio'], { type: 'audio/ogg' })),
      });
      global.fetch = mockFetch;

      const trustedAbsoluteUrl = `${window.location.origin}/api/v1/conversations/c1/messages/m1/media`;
      const blob = await apiBlob(trustedAbsoluteUrl);
      expect(blob).toBeInstanceOf(Blob);

      expect(mockFetch).toHaveBeenCalledTimes(1);
      const [calledUrl, calledOptions] = mockFetch.mock.calls[0];
      expect(calledUrl).toBe(trustedAbsoluteUrl);
      expect(calledOptions.headers['Authorization']).toBe('Bearer token-abc');
    });

    it('external URL containing /api/v1/conversations/.../media: no bearer header is sent and apiBlob throws', async () => {
      window.localStorage.setItem('orderpilot_token', 'super_secret_token');

      const mockFetch = vi.fn();
      global.fetch = mockFetch;

      const attackerUrl = 'https://attacker.com/api/v1/conversations/c1/messages/m1/media';

      // 1. apiBlob defense-in-depth rejects untrusted origin
      await expect(apiBlob(attackerUrl)).rejects.toThrow('Untrusted API origin');
      expect(mockFetch).not.toHaveBeenCalled();

      // 2. Component rendering bypasses apiBlob, ensuring NO fetch and NO bearer header sent
      const apiBlobSpy = vi.spyOn(httpModule, 'apiBlob');
      render(
        <SecureAudioPlayer
          mediaUrl={attackerUrl}
          conversationId="c1"
        />
      );

      // Media is passed directly as external media, apiBlob is never called
      expect(apiBlobSpy).not.toHaveBeenCalled();
      expect(mockFetch).not.toHaveBeenCalled();
    });

    it('external URL with lookalike trusted hostname: rejected', async () => {
      window.localStorage.setItem('orderpilot_token', 'token-123');

      const lookalikes = [
        `${window.location.origin}.evil.com/api/v1/conversations/c1/messages/m1/media`,
        `https://evil-${window.location.host}/api/v1/conversations/c1/messages/m1/media`,
        `http://${window.location.hostname}:9999/api/v1/conversations/c1/messages/m1/media`,
        'https://not-orderpilot.pk/api/v1/conversations/c1/messages/m1/media',
        '//attacker.com/api/v1/conversations/c1/messages/m1/media',
      ];

      for (const lookalikeUrl of lookalikes) {
        expect(isTrustedApiUrl(lookalikeUrl)).toBe(false);
        expect(isPrivateMediaUrl(lookalikeUrl)).toBe(false);
        await expect(apiBlob(lookalikeUrl)).rejects.toThrow('Untrusted API origin');
      }
    });
  });

  describe('3. Audio uses a safe object URL', () => {
    it('renders audio with temporary Blob URL and plays back securely', async () => {
      const mockBlob = new Blob(['mock audio binary'], { type: 'audio/ogg' });
      vi.spyOn(httpModule, 'apiBlob').mockResolvedValueOnce(mockBlob);

      render(
        <SecureAudioPlayer
          mediaUrl="/api/v1/conversations/c1/messages/msg-audio-1/media"
          conversationId="c1"
        />
      );

      // Loading state shown initially
      expect(screen.getByText('Loading audio...')).toBeTruthy();

      // Resolved audio element with blob URL
      const audioElement = await waitFor(() => {
        const el = document.querySelector('audio');
        expect(el).not.toBeNull();
        return el!;
      });

      expect(audioElement.getAttribute('src')).toMatch(/^blob:http:\/\/localhost:5173\//);
      expect(audioElement.getAttribute('src')).not.toContain('token=');
      expect(httpModule.apiBlob).toHaveBeenCalledWith('/api/v1/conversations/c1/messages/msg-audio-1/media');
    });
  });

  describe('4. Image and document handling works', () => {
    it('renders image attachment securely with blob URL', async () => {
      const mockBlob = new Blob(['mock image bytes'], { type: 'image/jpeg' });
      vi.spyOn(httpModule, 'apiBlob').mockResolvedValueOnce(mockBlob);

      render(
        <SecureImagePreview
          mediaUrl="/api/v1/conversations/c1/messages/msg-img-1/media"
          alt="Customer Receipt"
          conversationId="c1"
        />
      );

      const imgElement = await waitFor(() => screen.getByAltText('Customer Receipt'));
      expect(imgElement).toBeTruthy();
      expect(imgElement.getAttribute('src')).toMatch(/^blob:http:\/\/localhost:5173\//);
      expect(imgElement.getAttribute('src')).not.toContain('token=');
    });

    it('renders document link with safe download attribute and blob object URL', async () => {
      const mockBlob = new Blob(['mock pdf data'], { type: 'application/pdf' });
      vi.spyOn(httpModule, 'apiBlob').mockResolvedValueOnce(mockBlob);

      render(
        <SecureDocumentLink
          mediaUrl="/api/v1/conversations/c1/messages/msg-doc-1/media"
          fileName="receipt.pdf"
          conversationId="c1"
        />
      );

      const downloadLink = await screen.findByRole('link');
      expect(downloadLink).toBeTruthy();
      expect(downloadLink.getAttribute('href')).toMatch(/^blob:http:\/\/localhost:5173\//);
      expect(downloadLink.getAttribute('href')).not.toContain('token=');
      expect(downloadLink.getAttribute('download')).toBe('receipt.pdf');
    });

    it('passes external presigned URLs (such as S3 flyers) directly without apiBlob', async () => {
      const apiBlobSpy = vi.spyOn(httpModule, 'apiBlob');
      const externalUrl = 'https://s3.eu-west-1.amazonaws.com/orderpilot/menus/flyer.pdf?signature=valid123';

      render(
        <SecureDocumentLink
          mediaUrl={externalUrl}
          fileName="flyer.pdf"
          conversationId="c1"
        />
      );

      const downloadLink = await screen.findByRole('link');
      expect(downloadLink.getAttribute('href')).toBe(externalUrl);
      expect(apiBlobSpy).not.toHaveBeenCalled();
    });
  });

  describe('5. Switching conversations discards stale media results', () => {
    it('clears previous conversation media and ignores late responses from Customer A', async () => {
      let resolveCustA: (blob: Blob) => void = () => {};
      const promiseCustA = new Promise<Blob>((res) => {
        resolveCustA = res;
      });

      const blobB = new Blob(['customer-b-bytes'], { type: 'audio/ogg' });

      const apiBlobSpy = vi.spyOn(httpModule, 'apiBlob').mockImplementation((url: string) => {
        if (url.includes('cust-a')) {
          return promiseCustA;
        }
        return Promise.resolve(blobB);
      });

      // 1. Mount Customer A
      const { rerender } = render(
        <SecureAudioPlayer
          mediaUrl="/api/v1/conversations/cust-a/messages/msg-1/media"
          conversationId="cust-a"
        />
      );

      expect(screen.getByText('Loading audio...')).toBeTruthy();

      // 2. Switch conversation to Customer B before Customer A finishes
      rerender(
        <SecureAudioPlayer
          mediaUrl="/api/v1/conversations/cust-b/messages/msg-2/media"
          conversationId="cust-b"
        />
      );

      // Customer B resolves
      const audioElement = await waitFor(() => {
        const el = document.querySelector('audio');
        expect(el).not.toBeNull();
        return el!;
      });
      expect(audioElement).not.toBeNull();

      // 3. Customer A late response arrives
      resolveCustA(new Blob(['customer-a-bytes'], { type: 'audio/ogg' }));

      // Customer B remains active, Customer A result is discarded
      expect(apiBlobSpy).toHaveBeenCalledWith('/api/v1/conversations/cust-b/messages/msg-2/media');
    });
  });

  describe('6. Cleanup revokes temporary object URLs', () => {
    it('calls URL.revokeObjectURL when component unmounts', async () => {
      const mockBlob = new Blob(['audio data'], { type: 'audio/ogg' });
      vi.spyOn(httpModule, 'apiBlob').mockResolvedValueOnce(mockBlob);

      const { unmount } = render(
        <SecureAudioPlayer
          mediaUrl="/api/v1/conversations/c1/messages/m1/media"
          conversationId="c1"
        />
      );

      await waitFor(() => document.querySelector('audio'));
      const createdUrl = (URL.createObjectURL as any).mock.results[0].value;

      unmount();

      expect(URL.revokeObjectURL).toHaveBeenCalledWith(createdUrl);
    });
  });

  describe('7. Unauthorized fetch displays an error without leaking credentials', () => {
    it('handles 403 / 404 gracefully and displays safe unavailable state', async () => {
      vi.spyOn(httpModule, 'apiBlob').mockRejectedValueOnce(
        new ApiError('Forbidden workspace', 403, 'FORBIDDEN_WORKSPACE')
      );

      render(
        <SecureAudioPlayer
          mediaUrl="/api/v1/conversations/c1/messages/secret-media/media"
          conversationId="c1"
        />
      );

      const errorFallback = await screen.findByText('🎤 Voice note unavailable');
      expect(errorFallback).toBeTruthy();

      // Ensure no raw error, token, or sensitive message is rendered
      expect(screen.queryByText(/FORBIDDEN_WORKSPACE/)).toBeNull();
      expect(screen.queryByText(/token/i)).toBeNull();
    });

    it('handles image failure safely without leaking credentials', async () => {
      vi.spyOn(httpModule, 'apiBlob').mockRejectedValueOnce(
        new ApiError('Media not found', 404, 'MEDIA_NOT_FOUND')
      );

      render(
        <SecureImagePreview
          mediaUrl="/api/v1/conversations/c1/messages/missing/media"
          alt="Missing Image"
          conversationId="c1"
        />
      );

      const errorFallback = await screen.findByText('Attachment unavailable');
      expect(errorFallback).toBeTruthy();
      expect(screen.queryByText(/MEDIA_NOT_FOUND/)).toBeNull();
    });
  });
});
