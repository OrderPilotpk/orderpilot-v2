export type PaymentMethodIconKind = 'cod' | 'jazzcash' | 'easypaisa' | 'bank';

const IMAGE_META: Record<'cod' | 'jazzcash' | 'easypaisa', { src: string; alt: string }> = {
  cod: { src: '/payments/cod.png', alt: 'Cash on delivery' },
  jazzcash: { src: '/payments/jazzcash.png', alt: 'JazzCash' },
  easypaisa: { src: '/payments/easypaisa.png', alt: 'EasyPaisa' },
};

/**
 * Payment method emblems in Settings -> Payments using verified transparent-bg PNGs
 * and crisp bank transfer artwork inside uniform Ink-on-Paper frames.
 */
export function PaymentMethodIcon({ method }: { method: PaymentMethodIconKind }) {
  if (method !== 'bank') {
    const asset = IMAGE_META[method];
    return (
      <div
        className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-line bg-paper p-1.5"
        aria-hidden="true"
      >
        <img src={asset.src} alt="" className="h-full w-full object-contain" />
      </div>
    );
  }

  return (
    <div
      className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-line bg-paper p-1.5"
      aria-hidden="true"
    >
      <svg viewBox="0 0 32 32" className="h-6 w-6" fill="none">
        <path d="M5 12L16 6l11 6H5Z" fill="#E2E8F0" stroke="#334155" strokeWidth="1.75" strokeLinejoin="round" />
        <path d="M9 14v8M14 14v8M18 14v8M23 14v8" stroke="#334155" strokeWidth="1.75" strokeLinecap="round" />
        <path d="M5 24h22" stroke="#0F172A" strokeWidth="2" strokeLinecap="round" />
      </svg>
    </div>
  );
}
