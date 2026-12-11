import { useQuery } from '@tanstack/react-query';
import { Copy, ExternalLink, Share2 } from 'lucide-react';
import { toast } from 'sonner';
import { workspaceApi } from '../../api/workspace.api';
import { pickStoreLink, storeShareMessage, whatsappShareUrl } from './storeLink';
import { useFeatureLock } from '../../hooks/useFeatureLock';
import { ModuleLockNotice } from '../../components/shared/ModuleLockNotice';

const linkButton =
  'inline-flex min-h-11 items-center justify-center gap-1.5 rounded-lg border border-line-strong bg-paper px-3 text-sm font-semibold text-ink transition-colors hover:bg-counter focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent sm:min-h-9 shrink-0';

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
  // A plan without the public page has no usable link anywhere: no address, no copy, no share, no open (the lock notice offers the upgrade).
  const lock = useFeatureLock('public_storefront');
  const { data: url } = useQuery({
    queryKey: ['store-link', businessId],
    queryFn: async () => pickStoreLink(await workspaceApi.getStorefrontDomain()),
    enabled: Boolean(businessId) && lock === null,
    staleTime: 5 * 60_000,
    retry: false,
  });

  if (lock !== null) return <ModuleLockNotice feature="public_storefront" />;
  if (!url) return null;

  return (
    <section className="rounded-xl border border-line bg-paper px-4 py-3" aria-label="Your store link" data-testid="store-link">
      <div className="flex flex-col gap-2.5 lg:flex-row lg:items-center lg:justify-between">
        <div className="flex min-w-0 flex-col gap-1 sm:flex-row sm:items-center sm:gap-3">
          <h2 className="shrink-0 text-sm font-semibold text-ink">Your store link</h2>
          <p className="min-w-0 truncate rounded-lg bg-counter px-3 py-1.5 text-sm font-medium text-ink" data-testid="store-link-url" title={url}>{url}</p>
        </div>
        <div className="flex flex-wrap items-center gap-2 shrink-0">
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
      </div>
    </section>
  );
}
