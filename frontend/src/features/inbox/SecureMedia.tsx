import React, { useState, useEffect } from 'react';
import { Download, Loader2, ImageOff } from 'lucide-react';
import { apiBlob, isTrustedApiUrl } from '../../api/http';

/**
 * Determines whether a given URL points to private OrderPilot media
 * that requires authenticated binary retrieval.
 * Uses strict URL parsing and an explicitly trusted OrderPilot API origin.
 */
export function isPrivateMediaUrl(url?: string | null): boolean {
  if (!url || typeof url !== 'string') return false;
  const trimmed = url.trim();
  if (!trimmed) return false;
  if (
    trimmed.startsWith('data:') ||
    trimmed.startsWith('blob:') ||
    trimmed.startsWith('//') ||
    trimmed.startsWith('/\\')
  ) {
    return false;
  }

  // Relative OrderPilot private conversation media path
  if (trimmed.startsWith('/')) {
    return trimmed.startsWith('/api/v1/conversations/') && trimmed.includes('/media');
  }

  // Absolute URL: Must be http/https, have trusted OrderPilot API origin, and match conversation media path
  try {
    const parsed = new URL(trimmed);
    if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
      return false;
    }
    if (!isTrustedApiUrl(trimmed)) {
      return false;
    }
    return parsed.pathname.startsWith('/api/v1/conversations/') && parsed.pathname.includes('/media');
  } catch {
    return false;
  }
}

/**
 * Safely resolves relative paths with origin without appending tokens.
 * Valid external presigned URLs, data URIs, and protocol-relative URLs are left untouched.
 */
export function resolveMediaUrl(url?: string | null): string {
  if (!url) return '';
  const trimmed = url.trim();
  if (
    trimmed.startsWith('http://') ||
    trimmed.startsWith('https://') ||
    trimmed.startsWith('data:') ||
    trimmed.startsWith('blob:') ||
    trimmed.startsWith('//')
  ) {
    return trimmed;
  }
  const apiBase = (import.meta as any).env?.VITE_API_URL || '';
  const origin = apiBase.startsWith('http') ? new URL(apiBase).origin : '';
  const fullPath = trimmed.startsWith('/') ? trimmed : `/${trimmed}`;
  return `${origin}${fullPath}`;
}

/**
 * Hook to retrieve private media as a revocable object URL with lifecycle cleanup,
 * while safely bypassing external presigned URLs and data URIs.
 */
export function useSecureMediaUrl(mediaUrl?: string | null, conversationId?: string) {
  const [mediaSrc, setMediaSrc] = useState<string | null>(null);
  const [isLoading, setIsLoading] = useState<boolean>(false);
  const [isError, setIsError] = useState<boolean>(false);

  useEffect(() => {
    if (!mediaUrl) {
      setMediaSrc(null);
      setIsLoading(false);
      setIsError(false);
      return;
    }

    // External presigned URLs (e.g. S3 flyers) and data/blob URLs are used directly
    if (!isPrivateMediaUrl(mediaUrl)) {
      setMediaSrc(resolveMediaUrl(mediaUrl));
      setIsLoading(false);
      setIsError(false);
      return;
    }

    let active = true;
    let createdBlobUrl: string | null = null;
    setIsLoading(true);
    setIsError(false);

    apiBlob(mediaUrl)
      .then((blob) => {
        if (!active) return;
        createdBlobUrl = URL.createObjectURL(blob);
        setMediaSrc(createdBlobUrl);
        setIsLoading(false);
      })
      .catch(() => {
        if (!active) return;
        setIsError(true);
        setIsLoading(false);
      });

    return () => {
      active = false;
      if (createdBlobUrl) {
        URL.revokeObjectURL(createdBlobUrl);
      }
      setMediaSrc(null);
    };
  }, [mediaUrl, conversationId]);

  return { mediaSrc, isLoading, isError };
}

interface SecureAudioPlayerProps {
  mediaUrl?: string | null;
  conversationId?: string;
}

export const SecureAudioPlayer: React.FC<SecureAudioPlayerProps> = ({ mediaUrl, conversationId }) => {
  const { mediaSrc, isLoading, isError } = useSecureMediaUrl(mediaUrl, conversationId);

  if (isLoading) {
    return (
      <div className="w-full h-8 rounded-lg bg-counter flex items-center justify-center text-xs text-ink-muted gap-1.5" aria-busy="true">
        <Loader2 className="w-3.5 h-3.5 animate-spin text-ink-subtle" />
        <span>Loading audio...</span>
      </div>
    );
  }

  if (isError || !mediaSrc) {
    return (
      <span className="text-xs text-ink-muted block">
        Voice note unavailable
      </span>
    );
  }

  return (
    <audio
      controls
      preload="metadata"
      src={mediaSrc}
      className="w-full h-8 rounded-lg outline-none"
    >
      Your browser does not support audio playback.
    </audio>
  );
};

interface SecureImagePreviewProps {
  mediaUrl?: string | null;
  alt?: string;
  conversationId?: string;
  onClick?: () => void;
}

export const SecureImagePreview: React.FC<SecureImagePreviewProps> = ({
  mediaUrl,
  alt = 'Attachment',
  conversationId,
  onClick,
}) => {
  const { mediaSrc, isLoading, isError } = useSecureMediaUrl(mediaUrl, conversationId);

  if (isLoading) {
    return (
      <div className="w-full h-44 bg-counter flex items-center justify-center" aria-busy="true">
        <Loader2 className="w-5 h-5 text-ink-subtle animate-spin" />
      </div>
    );
  }

  if (isError || !mediaSrc) {
    return (
      <div className="w-full py-6 bg-counter text-ink-muted text-xs flex flex-col items-center justify-center gap-1.5 p-4">
        <ImageOff className="w-5 h-5 text-ink-subtle" />
        <span>Attachment unavailable</span>
      </div>
    );
  }

  return (
    <img
      src={mediaSrc}
      alt={alt}
      className="w-full h-auto max-h-64 object-contain rounded-xl cursor-pointer"
      onClick={() => (onClick ? onClick() : window.open(mediaSrc, '_blank'))}
    />
  );
};

interface SecureDocumentLinkProps {
  mediaUrl?: string | null;
  fileName?: string;
  conversationId?: string;
}

export const SecureDocumentLink: React.FC<SecureDocumentLinkProps> = ({
  mediaUrl,
  fileName,
  conversationId,
}) => {
  const { mediaSrc, isLoading, isError } = useSecureMediaUrl(mediaUrl, conversationId);

  if (isLoading) {
    return (
      <span className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-ink-subtle bg-counter rounded-lg w-full justify-center">
        <Loader2 className="w-3.5 h-3.5 animate-spin" />
        <span>Loading file...</span>
      </span>
    );
  }

  if (isError || !mediaSrc) {
    return (
      <span className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-ink-muted bg-counter rounded-lg w-full justify-center">
        Document unavailable
      </span>
    );
  }

  return (
    <a
      href={mediaSrc}
      download={fileName || 'document'}
      target="_blank"
      rel="noopener noreferrer"
      className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold min-h-11 text-ink border border-line-strong bg-paper hover:bg-counter rounded-lg transition-colors w-full justify-center sm:min-h-9"
    >
      <Download className="w-3.5 h-3.5" />
      <span>Open file</span>
    </a>
  );
};
