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

/** Types a browser may render or play from a blob URL. Anything else is only ever offered as a download. */
const SAFE_IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
const SAFE_AUDIO_TYPES = [
  'audio/ogg', 'audio/opus', 'audio/mpeg', 'audio/mp4', 'audio/aac', 'audio/amr', 'audio/wav', 'audio/3gpp',
  'video/mp4', 'video/3gpp',
];
const SAFE_DOCUMENT_TYPES = ['application/pdf'];
export const SAFE_MEDIA_TYPES: readonly string[] = [...SAFE_IMAGE_TYPES, ...SAFE_AUDIO_TYPES, ...SAFE_DOCUMENT_TYPES];

/**
 * Rebuilds a downloaded blob with a type from the allowlist. A type the server (or anyone) supplied that is not
 * allowlisted, such as text/html or image/svg+xml, becomes application/octet-stream so it can never be rendered as a page.
 */
export function toSafeMediaBlob(blob: Blob): { blob: Blob; type: string; safe: boolean } {
  const declared = (blob.type || '').split(';')[0].trim().toLowerCase();
  if (SAFE_MEDIA_TYPES.includes(declared)) {
    return { blob: blob.type === declared ? blob : new Blob([blob], { type: declared }), type: declared, safe: true };
  }
  return { blob: new Blob([blob], { type: 'application/octet-stream' }), type: 'application/octet-stream', safe: false };
}

/** Opens a blob URL in a new tab only for images and PDFs; every other type is downloaded instead. */
export function openOrDownloadBlobUrl(url: string, type: string, fileName = 'attachment'): void {
  if (SAFE_IMAGE_TYPES.includes(type) || SAFE_DOCUMENT_TYPES.includes(type)) {
    window.open(url, '_blank', 'noopener,noreferrer');
    return;
  }
  const a = document.createElement('a');
  a.href = url;
  a.download = fileName;
  a.rel = 'noopener noreferrer';
  document.body.appendChild(a);
  a.click();
  a.remove();
}

/**
 * Hook to retrieve private media as a revocable object URL with lifecycle cleanup,
 * while safely bypassing external presigned URLs and data URIs.
 */
export function useSecureMediaUrl(mediaUrl?: string | null, conversationId?: string) {
  const [mediaSrc, setMediaSrc] = useState<string | null>(null);
  const [isLoading, setIsLoading] = useState<boolean>(false);
  const [isError, setIsError] = useState<boolean>(false);
  const [mediaType, setMediaType] = useState<string | null>(null);

  useEffect(() => {
    if (!mediaUrl) {
      setMediaType(null);
      setMediaSrc(null);
      setIsLoading(false);
      setIsError(false);
      return;
    }

    // External presigned URLs (e.g. S3 flyers) and data/blob URLs are used directly
    if (!isPrivateMediaUrl(mediaUrl)) {
      setMediaType(null);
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
        const safe = toSafeMediaBlob(blob);
        createdBlobUrl = URL.createObjectURL(safe.blob);
        setMediaType(safe.type);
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

  return { mediaSrc, isLoading, isError, mediaType };
}

interface SecureAudioPlayerProps {
  mediaUrl?: string | null;
  conversationId?: string;
}

export const SecureAudioPlayer: React.FC<SecureAudioPlayerProps> = ({ mediaUrl, conversationId }) => {
  const { mediaSrc, isLoading, isError, mediaType } = useSecureMediaUrl(mediaUrl, conversationId);

  if (isLoading) {
    return (
      <div className="w-full h-8 rounded-lg bg-counter flex items-center justify-center text-xs text-ink-muted gap-1.5" aria-busy="true">
        <Loader2 className="w-3.5 h-3.5 animate-spin text-ink-subtle" />
        <span>Loading audio...</span>
      </div>
    );
  }

  if (isError || !mediaSrc || (mediaType !== null && !SAFE_AUDIO_TYPES.includes(mediaType))) {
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
  const { mediaSrc, isLoading, isError, mediaType } = useSecureMediaUrl(mediaUrl, conversationId);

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

  if (mediaType !== null && !SAFE_IMAGE_TYPES.includes(mediaType)) {
    // Not an image we can show safely: offer a download, never render or navigate to it.
    return (
      <button
        type="button"
        onClick={() => openOrDownloadBlobUrl(mediaSrc, mediaType, 'attachment')}
        className="w-full py-6 bg-counter text-ink text-xs font-semibold flex items-center justify-center gap-1.5 p-4"
      >
        <Download className="w-4 h-4" />
        <span>Download attachment</span>
      </button>
    );
  }

  return (
    <img
      src={mediaSrc}
      alt={alt}
      className="w-full h-auto max-h-64 object-contain rounded-xl cursor-pointer"
      onClick={() => (onClick ? onClick() : openOrDownloadBlobUrl(mediaSrc, mediaType ?? 'image/jpeg', 'attachment'))}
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
