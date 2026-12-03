import { useNavigate } from 'react-router-dom';
import { useWorkspaceStore } from '../../store/workspace.store';
import { useInAppShell } from '../../components/layout/appShellContext';
import { Button } from '../../components/ui/button';
import {
  AlertCircle,
  MessageSquare,
  Sparkles,
} from 'lucide-react';

export function EcommerceAnalytics() {
  const inAppShell = useInAppShell();
  const navigate = useNavigate();
  const { currentWorkspace } = useWorkspaceStore();

  return (
    <div className="space-y-6 sm:space-y-8">
      {/* Header */}
      {!inAppShell && (
        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
          <div>
            <div className="flex items-center gap-2">
              <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-ink">
                Ecommerce Analytics
              </h1>
              <span className="inline-flex items-center gap-1 text-[11px] font-semibold px-2.5 py-0.5 rounded-full bg-counter text-ink border border-line">
                <Sparkles className="w-3 h-3 text-ink-muted" />
                Preview Mode
              </span>
            </div>
            <p className="text-sm text-ink-muted mt-1">
              Storefront product velocity, order revenue, and WhatsApp sales conversion for {currentWorkspace.name}.
            </p>
          </div>
        </div>
      )}

      {/* Clean Analytics Unavailable State */}
      <div className="p-8 sm:p-12 text-center bg-paper rounded-2xl border border-line shadow-subtle flex flex-col items-center justify-center gap-4">
        <div className="p-3 rounded-2xl bg-warning-soft text-warning border border-warning/30">
          <AlertCircle className="w-8 h-8 text-warning" />
        </div>
        <div className="max-w-md">
          <h2 className="text-lg font-bold text-ink">
            Ecommerce Operational Analytics Unavailable
          </h2>
          <p className="text-sm text-ink-muted mt-1 leading-relaxed">
            Automated storefront catalog sales tracking and shipping pipeline analytics are currently in preview mode. Financial and operational analytics are active for Restaurant workspaces.
          </p>
        </div>
        <div className="flex flex-wrap items-center justify-center gap-3 mt-2">
          <Button
            size="sm"
            onClick={() => navigate('/inbox')}
            className="bg-accent hover:bg-accent-strong text-white font-semibold rounded-lg h-9 px-4 gap-2"
          >
            <MessageSquare className="w-4 h-4" />
            <span>Open WhatsApp Inbox</span>
          </Button>
        </div>
      </div>
    </div>
  );
}
