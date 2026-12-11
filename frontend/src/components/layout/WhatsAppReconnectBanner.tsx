import { useWhatsAppInPlan } from '../../hooks/useFeatureLock';
import { Link } from 'react-router-dom';
import { AlertTriangle } from 'lucide-react';
import { useWhatsAppConnection } from '../../hooks/useWhatsAppConnection';

/** The marker the server puts on a connection when Meta rejects its token (see MetaCloudGateway). */
export const META_TOKEN_INVALID = 'META_TOKEN_INVALID';

/**
 * Shown on every dashboard page when Meta no longer accepts the restaurant's WhatsApp token. Until the owner
 * reconnects, every reply the assistant sends fails, so this must not hide in a settings tab.
 */
export function WhatsAppReconnectBanner() {
  const { connection } = useWhatsAppConnection();
  const inPlan = useWhatsAppInPlan();
  const needsReconnect = connection?.transport === 'meta_cloud' && String(connection?.lastError ?? '').startsWith(META_TOKEN_INVALID);

  if (!needsReconnect || !inPlan) return null;

  return (
    <div role="alert" data-testid="whatsapp-reconnect-banner" className="border-b border-danger/30 bg-danger-soft px-4 py-3 text-danger sm:px-6">
      <div className="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-3">
        <div className="flex items-start gap-2.5">
          <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0 text-danger" />
          <p className="text-sm font-semibold">
            Your WhatsApp connection has expired. Customers are not receiving replies until you reconnect.
          </p>
        </div>
        <Link
          to="/settings?tab=whatsapp"
          className="rounded-lg bg-danger px-3.5 py-2 text-xs font-bold text-white hover:bg-danger"
        >
          Reconnect WhatsApp
        </Link>
      </div>
    </div>
  );
}
