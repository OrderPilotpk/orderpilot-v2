/**
 * The status message an owner sends to a customer from the order sheet. It opens WhatsApp with the text already typed;
 * the owner reads it and presses send, so nothing is ever sent automatically from here.
 * The message carries no tracking link: that link needs a secret only the customer's own order page has.
 */

interface MessageOrder {
  orderNumber: string;
  customerName?: string | null;
  status: string;
  fulfillmentType?: string | null;
}

/** A Pakistani number as WhatsApp wants it (country code, no plus or spaces); null when it is too short to be a number. */
export function toWhatsAppNumber(phone?: string | null): string | null {
  const digits = String(phone ?? '').replace(/\D/g, '');
  if (!digits) return null;

  let normalized = digits;
  if (digits.startsWith('92') && digits.length === 12) normalized = digits;
  else if (digits.startsWith('03') && digits.length === 11) normalized = `92${digits.slice(1)}`;
  else if (digits.startsWith('3') && digits.length === 10) normalized = `92${digits}`;

  return normalized.length >= 10 && normalized.length <= 15 ? normalized : null;
}

function firstName(name?: string | null): string {
  const first = String(name ?? '').trim().split(/\s+/)[0] ?? '';

  return /^(walk-?in|customer|guest)$/i.test(first) ? '' : first;
}

function statusSentence(order: MessageOrder): string {
  const no = order.orderNumber;
  const type = order.fulfillmentType;

  switch (String(order.status).toLowerCase()) {
    case 'new':
    case 'pending':
      return `we have received your order ${no} and will confirm it shortly.`;
    case 'confirmed':
      return `your order ${no} is confirmed.`;
    case 'preparing':
      return `your order ${no} is being prepared.`;
    case 'ready':
      return type === 'delivery'
        ? `your order ${no} is ready and will be on its way shortly.`
        : type === 'dine_in'
          ? `your order ${no} is ready and is coming to your table.`
          : `your order ${no} is ready for pickup.`;
    case 'completed':
      return type === 'delivery'
        ? `your order ${no} has been delivered.`
        : type === 'dine_in'
          ? `your order ${no} has been served.`
          : `your order ${no} has been collected.`;
    case 'cancelled':
      return `your order ${no} has been cancelled. Please message us if you have any questions.`;
    default:
      return `here is an update on your order ${no}.`;
  }
}

/** One short message: greeting, where the order is, and who it is from. */
export function orderStatusMessage(order: MessageOrder, businessName: string): string {
  const name = firstName(order.customerName);
  const greeting = name ? `Hi ${name}, ` : 'Hi, ';
  const body = `${greeting}${statusSentence(order)}`;
  const business = businessName.trim();
  if (!business) return body;

  return String(order.status).toLowerCase() === 'cancelled' ? `${body} (${business})` : `${body} Thank you for choosing ${business}.`;
}

/** The wa.me link that opens a chat with that customer with the message typed in; null when there is no usable number. */
export function orderStatusWhatsAppUrl(order: MessageOrder & { customerPhone?: string | null }, businessName: string): string | null {
  const number = toWhatsAppNumber(order.customerPhone);
  if (!number) return null;

  return `https://wa.me/${number}?text=${encodeURIComponent(orderStatusMessage(order, businessName))}`;
}
