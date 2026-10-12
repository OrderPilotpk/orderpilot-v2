import React, { useState, useEffect } from 'react';
import { Download, Loader2, ImageOff } from 'lucide-react';
import { apiBlob } from '../../api/http';

/**
 * Determines whether a given URL points to private OrderPilot media
 * that requires authenticated binary retrieval.
 */
export function isPrivateMediaUrl(url?: string | null): boolean {
  if (!url || typeof url !== 'string') return false;
  if (url.startsWith('data:') || url.startsWith('blob:')) return false;

  // Explicit private conversation media endpoint pattern
  if (url.includes('/api/v1/conversations/') && url.includes('/media')) {
    return true;
  }

  // Relative API route
  if (url.startsWith('/api/v1/')) {
    return true;
  }

  return false;
}

/**
 * Safely resolves relative paths with origin without appending tokens.
 * Valid external presigned URLs and data URIs are left untouched.
 */
export function resolveMediaUrl(url?: string | null): string {
  if (!url) return '';
  if (url.startsWith('http://') || url.startsWith('https://') || url.startsWith('data:') || url.startsWith('blob:')) {
    return url;
  }
  const apiBase = (import.meta as any).env?.VITE_API_URL || '';
  const origin = apiBase.startsWith('http') ? new URL(apiBase).origin : '';
  const fullPath = url.startsWith('/') ? url : `/${url}`;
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
      <div className="w-full h-8 rounded-lg bg-slate-200/70 animate-pulse flex items-center justify-center text-xs text-slate-500 gap-1.5">
        <Loader2 className="w-3.5 h-3.5 animate-spin text-slate-400" />
        <span>Loading audio...</span>
      </div>
    );
  }

  if (isError || !mediaSrc) {
    return (
      <span className="text-[11px] text-slate-500 block italic">
        🎤 Voice note unavailable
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
      <div className="w-full h-44 bg-slate-100 flex items-center justify-center animate-pulse">
        <Loader2 className="w-5 h-5 text-slate-400 animate-spin" />
      </div>
    );
  }

  if (isError || !mediaSrc) {
    return (
      <div className="w-full py-6 bg-slate-100/90 text-slate-500 text-xs flex flex-col items-center justify-center gap-1.5 p-4">
        <ImageOff className="w-5 h-5 text-slate-400" />
        <span>Attachment unavailable</span>
      </div>
    );
  }

  return (
    <img
      src={mediaSrc}
      alt={alt}
      className="w-full h-auto max-h-64 object-contain rounded-xl hover:scale-[1.02] transition-transform cursor-pointer"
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
      <span className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-slate-400 bg-slate-100 rounded-lg w-full justify-center">
        <Loader2 className="w-3.5 h-3.5 animate-spin" />
        <span>Loading file...</span>
      </span>
    );
  }

  if (isError || !mediaSrc) {
    return (
      <span className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-slate-500 bg-slate-100 rounded-lg w-full justify-center italic">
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
      className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-blue-700 bg-blue-50 hover:bg-blue-100 rounded-lg transition-colors w-full justify-center"
    >
      <Download className="w-3.5 h-3.5" />
      <span>View / Download File</span>
    </a>
  );
};
