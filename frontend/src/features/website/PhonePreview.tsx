import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import type { WebsiteDraft } from '../../api/website.api';

export const PREVIEW_MESSAGE = 'orderpilot:website-preview';
export const PREVIEW_READY = 'orderpilot:preview-ready';

/** What the storefront needs to show the owner's unsaved choices (see webui/src/lib/previewMode.ts). */
/** An iPhone 16 screen (393 x 852) inside a 10 px bezel. */
const SCREEN_W = 393;
const SCREEN_H = 852;
const BEZEL = 10;
const DEVICE_W = SCREEN_W + BEZEL * 2;
const DEVICE_H = SCREEN_H + BEZEL * 2;

/** How much to shrink the phone so it fits the column it is in (and the window's height), never enlarging it. */
function useFitScale(ref: React.RefObject<HTMLDivElement | null>) {
  const [scale, setScale] = useState(1);
  useEffect(() => {
    const node = ref.current;
    if (!node) return;
    const update = () => {
      const byWidth = node.clientWidth / DEVICE_W;
      const byHeight = (window.innerHeight - 72 - 16 - 32) / DEVICE_H;
      setScale(Math.max(0.3, Math.min(1, byWidth, byHeight)));
    };
    update();
    window.addEventListener('resize', update);
    const observer = typeof ResizeObserver === 'function' ? new ResizeObserver(update) : null;
    observer?.observe(node);
    return () => {
      window.removeEventListener('resize', update);
      observer?.disconnect();
    };
  }, [ref]);
  return scale;
}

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
  const boxRef = useRef<HTMLDivElement>(null);
  const scale = useFitScale(boxRef);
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

  const iframe = (
    <iframe
      className="size-full border-0"
      ref={frameRef}
      sandbox="allow-scripts allow-same-origin allow-forms"
      src={url.toString()}
      title="Live preview"
    />
  );

  if (fill) {
    return (
      <div className="flex h-full flex-col items-center justify-center">
        <div className="h-full max-h-[780px] w-full max-w-[390px] overflow-hidden rounded-[2.5rem] border-[10px] border-ink bg-paper shadow-raised">{iframe}</div>
        <p className="mt-2 text-xs text-ink-muted">Live preview. Orders are switched off here.</p>
      </div>
    );
  }

  return (
    <div className="flex flex-col items-center" ref={boxRef}>
      {/* The phone is always 393 x 852 inside; it is scaled down as a whole when the column is narrower. */}
      <div style={{ width: DEVICE_W * scale, height: DEVICE_H * scale }}>
        <div
          className="overflow-hidden rounded-[3.25rem] border-ink bg-paper shadow-raised"
          style={{ width: DEVICE_W, height: DEVICE_H, borderWidth: BEZEL, transform: `scale(${scale})`, transformOrigin: 'top left' }}
        >
          {iframe}
        </div>
      </div>
      <p className="mt-2 text-xs text-ink-muted">Live preview. Orders are switched off here.</p>
    </div>
  );
}
