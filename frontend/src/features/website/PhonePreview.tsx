import { useCallback, useEffect, useMemo, useRef } from 'react';
import type { WebsiteDraft } from '../../api/website.api';

export const PREVIEW_MESSAGE = 'orderpilot:website-preview';
export const PREVIEW_READY = 'orderpilot:preview-ready';

/** What the storefront needs to show the owner's unsaved choices (see webui/src/lib/previewMode.ts). */
export function buildPreviewMessage(draft: WebsiteDraft, coverFallback: string[] = []) {
  const text = draft.announcement.text.trim();
  return {
    type: PREVIEW_MESSAGE,
    theme: { accent: draft.accent, headingFont: draft.headingFont, bodyFont: draft.bodyFont },
    // With no banners of its own the real menu shows the restaurant's existing cover, so the preview does too.
    banners: draft.banners.length ? draft.banners.map((banner) => banner.url) : coverFallback,
    announcement: draft.announcement.enabled && text ? { text } : null,
  };
}

function previewUrl(storefrontUrl: string): URL | null {
  try {
    const url = new URL(storefrontUrl);
    url.searchParams.set('preview', '1');
    return url;
  } catch {
    return null;
  }
}

/**
 * The real storefront in a phone-sized frame. It is opened in preview mode (orders and WhatsApp are off there) and gets the
 * draft by postMessage: only to this frame's own origin, and only after the storefront says it is ready and that message
 * came from this frame's window at that origin.
 */
export function PhonePreview({
  storefrontUrl,
  draft,
  coverFallback,
  fill = false,
}: {
  storefrontUrl: string | null;
  draft: WebsiteDraft;
  coverFallback?: string[];
  fill?: boolean;
}) {
  const frameRef = useRef<HTMLIFrameElement>(null);
  // Set when the storefront has said it is ready; it says so again after every reload of the frame.
  const ready = useRef(false);
  const url = useMemo(() => (storefrontUrl ? previewUrl(storefrontUrl) : null), [storefrontUrl]);
  const message = useMemo(() => buildPreviewMessage(draft, coverFallback), [draft, coverFallback]);
  const latest = useRef(message);
  latest.current = message;

  const send = useCallback(() => {
    if (!url) return;
    frameRef.current?.contentWindow?.postMessage(latest.current, url.origin);
  }, [url]);

  useEffect(() => {
    if (!url) return;
    const onMessage = (event: MessageEvent) => {
      const frame = frameRef.current?.contentWindow;
      if (event.origin !== url.origin || !frame || event.source !== frame) return;
      if ((event.data as { type?: string } | null)?.type !== PREVIEW_READY) return;
      ready.current = true;
      send();
    };
    window.addEventListener('message', onMessage);
    return () => window.removeEventListener('message', onMessage);
  }, [url, send]);

  const key = JSON.stringify(message);
  useEffect(() => {
    if (ready.current) send();
  }, [key, send]);

  if (!url) {
    return <p className="rounded-xl border border-line bg-paper p-4 text-sm text-ink-muted">The preview is available once your menu address is set up.</p>;
  }

  return (
    <div className={fill ? 'flex h-full flex-col items-center justify-center' : 'flex flex-col items-center'}>
      <div className={`overflow-hidden rounded-[2.5rem] border-[10px] border-ink bg-paper shadow-raised ${fill ? 'h-full max-h-[780px] w-full max-w-[390px]' : 'h-[680px] w-[340px]'}`}>
        <iframe
          className="size-full border-0"
          ref={frameRef}
          sandbox="allow-scripts allow-same-origin allow-forms"
          src={url.toString()}
          title="Live preview"
        />
      </div>
      <p className="mt-2 text-xs text-ink-muted">Live preview. Orders are switched off here.</p>
    </div>
  );
}
