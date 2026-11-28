import { useQuery } from '@tanstack/react-query';
import { Copy, ExternalLink, Share2 } from 'lucide-react';
import { toast } from 'sonner';
import { workspaceApi } from '../../api/workspace.api';
import { pickStoreLink, storeShareMessage, whatsappShareUrl } from './storeLink';

const linkButton =
  'inline-flex min-h-11 items-center justify-center gap-2 rounded-lg border border-line-strong bg-paper px-3 text-sm font-semibold text-ink transition-colors hover:bg-counter focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent';

async function copyLink(url: string) {
  try {
    await navigator.clipboard.writeText(url);
    toast.success('Store link copied');
  } catch {
    toast.error('Could not copy the link. Select it and copy by hand.');
  }
}

/**
 * Your public store link, with the three things an owner does with it: copy it, send it on WhatsApp, open it.
 * Nothing is shown while the link is loading or if the server has none, so the card never shows a made-up address.
 */
export function StoreLinkCard({ businessId, storeName }: { businessId: string | undefined; storeName: string }) {
  const { data: url } = useQuery({
    queryKey: ['store-link', businessId],
    queryFn: async () => pickStoreLink(await workspaceApi.getStorefrontDomain()),
    enabled: Boolean(businessId),
    staleTime: 5 * 60_000,
    retry: false,
  });

  if (!url) return null;

  return (
    <section className="rounded-xl border border-line bg-paper p-4 sm:p-5" aria-label="Your store link" data-testid="store-link">
      <h2 className="text-lg font-semibold text-ink">Your store link</h2>
      <p className="mt-1 text-sm text-ink-muted">Customers order from this address. Share it on WhatsApp, Instagram or Google.</p>
      <p className="mt-3 break-all rounded-lg bg-counter px-3 py-2.5 text-sm font-medium text-ink" data-testid="store-link-url">{url}</p>
      <div className="mt-3 flex flex-wrap gap-2">
        <button type="button" onClick={() => void copyLink(url)} className={linkButton}>
          <Copy className="h-4 w-4" aria-hidden="true" />Copy link
        </button>
        <a href={whatsappShareUrl(storeShareMessage(storeName, url))} target="_blank" rel="noopener noreferrer" className={linkButton} data-testid="store-link-whatsapp">
          <Share2 className="h-4 w-4" aria-hidden="true" />Send on WhatsApp
        </a>
        <a href={url} target="_blank" rel="noopener noreferrer" className={linkButton}>
          <ExternalLink className="h-4 w-4" aria-hidden="true" />Open store
        </a>
      </div>
    </section>
  );
}
