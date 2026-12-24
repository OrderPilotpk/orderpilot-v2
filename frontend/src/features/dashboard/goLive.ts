/**
 * The "get live" checklist on Home: the few things a new restaurant has to do before real customers can order.
 * Every step is worked out from data the app already has; nothing is stored except whether the owner hid the card.
 */
export type GoLiveStepId = 'menu' | 'whatsapp' | 'order' | 'table';

export interface GoLiveStep {
  id: GoLiveStepId;
  title: string;
  detail: string;
  /** Where the button takes the owner. */
  to: string;
  cta: string;
  done: boolean;
}

export interface GoLiveInput {
  /** Number of dishes on the menu; null while it is unknown (loading or failed). */
  menuItemCount: number | null;
  whatsappConnected: boolean;
  /** False when the plan has no WhatsApp (the step is left out). Defaults to true. */
  whatsappInPlan?: boolean;
  /** False when the plan has no public page (the first-order step stops pointing at a store link). Defaults to true. */
  storefrontInPlan?: boolean;
  /** Number of orders the restaurant has ever received; null while unknown. */
  orderCount: number | null;
  /** Number of dine-in tables; null while unknown, or when the owner cannot see them. */
  tableCount: number | null;
  /** False when the restaurant does not serve dine-in: the table step is then left out. */
  dineInEnabled: boolean;
}

export interface GoLiveSummary {
  steps: GoLiveStep[];
  done: number;
  total: number;
  /** The first step that is not done yet: the one thing to do next. */
  next: GoLiveStep | null;
  complete: boolean;
  /** False while a number the checklist depends on is still unknown: show nothing rather than a wrong list. */
  ready: boolean;
}

export function buildGoLive(input: GoLiveInput): GoLiveSummary {
  const ready = input.menuItemCount !== null && input.orderCount !== null;

  const whatsappInPlan = input.whatsappInPlan !== false;
  const storefrontInPlan = input.storefrontInPlan !== false;
  const steps: GoLiveStep[] = [
    {
      id: 'menu', title: 'Add your menu', done: (input.menuItemCount ?? 0) > 0,
      detail: 'Add at least one dish with a price, so customers have something to order.', to: '/menu', cta: 'Add dishes',
    },
    {
      id: 'order', title: 'Get your first order', done: (input.orderCount ?? 0) > 0,
      detail: storefrontInPlan
        ? 'Open your store link on your phone and place a test order, or use New order. It will show up in Orders.'
        : 'Use New order to place a test order. It will show up in Orders.',
      to: '/orders', cta: 'Open Orders',
    },
  ];

  if (whatsappInPlan) {
    steps.splice(1, 0, {
      id: 'whatsapp', title: 'Connect WhatsApp', done: input.whatsappConnected,
      detail: 'Link the number your customers message. The assistant then takes orders and sends updates.', to: '/settings?tab=whatsapp', cta: 'Connect WhatsApp',
    });
  }

  if (input.dineInEnabled && input.tableCount !== null) {
    steps.push({
      id: 'table', title: 'Make a table QR code', done: input.tableCount > 0,
      detail: 'Create a table and print its QR code, so guests can order from their seat.', to: '/tables', cta: 'Make a QR code',
    });
  }

  const done = steps.filter((step) => step.done).length;

  return {
    steps,
    done,
    total: steps.length,
    next: steps.find((step) => !step.done) ?? null,
    complete: done === steps.length,
    ready,
  };
}
