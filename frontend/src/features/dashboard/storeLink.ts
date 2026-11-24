/** Helpers for sharing the public store link. Pure, so they can be tested without a browser. */

/** The address customers open. The server's canonical address wins; its default address is the fallback. */
export function pickStoreLink(domain: { canonical_url?: string | null; default_url?: string | null } | null | undefined): string | null {
  const url = (domain?.canonical_url || domain?.default_url || '').trim();

  return /^https?:\/\//i.test(url) ? url.replace(/\/+$/, '') : null;
}

/** The text that goes into a WhatsApp message with the link. */
export function storeShareMessage(storeName: string, url: string): string {
  const name = storeName.trim();

  return `${name ? `Order from ${name}` : 'Order from us'} here: ${url}`;
}

/** wa.me link with no phone number: WhatsApp then lets the owner pick who to send it to. */
export function whatsappShareUrl(message: string): string {
  return `https://wa.me/?text=${encodeURIComponent(message)}`;
}
