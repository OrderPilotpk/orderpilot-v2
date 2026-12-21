import { useEffect, useRef, useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import {
  AlertCircle,
  Check,
  Copy,
  Download,
  ExternalLink,
  Loader2,
  Lock,
  Plus,
  Printer,
  QrCode,
  RefreshCw,
  RotateCcw,
  Trash2,
} from 'lucide-react';
import { workspaceApi } from '../../api/workspace.api';
import { useInAppShell } from '../../components/layout/appShellContext';
import { Button } from '../../components/ui/button';
import { Card } from '../../components/ui/card';
import { Input } from '../../components/ui/input';
import { Switch } from '../../components/ui/switch';
import { MAX_CONFIGURED_TABLES } from '../../lib/tableOrderingLimits';
import { isValidTableIdentifier, TABLE_IDENTIFIER_ERROR } from '../../lib/tableIdentifier';
import { createTableQrDataUrl } from '../../lib/tableQr';
import {
  activeTableQrCredentials,
  isPersistedActiveTable,
  normalizeTableOrderingResponse,
  tableOrderingLock,
  tableRemovalConfirmText,
  type TableQrCredential,
} from '../../lib/tableOrderingState';
import { cn } from '../../lib/utils';
import { useWorkspaceStore } from '../../store/workspace.store';
import { StorefrontCustomDomainSection } from '../settings/StorefrontCustomDomainSection';

function TableQrPreview({ url, number }: { url: string; number: string }) {
  const [dataUrl, setDataUrl] = useState<string | null>(null);

  useEffect(() => {
    let active = true;
    setDataUrl(null);
    void createTableQrDataUrl(url).then((value) => {
      if (active) setDataUrl(value);
    });
    return () => {
      active = false;
    };
  }, [url]);

  if (!dataUrl) {
    return <div className="w-32 h-32 flex items-center justify-center text-xs text-ink-subtle">Preparing QR…</div>;
  }

  return <img src={dataUrl} alt={`QR for Table ${number}`} className="w-32 h-32 object-contain" />;
}

function TableQrDownload({ url, number }: { url: string; number: string }) {
  const [dataUrl, setDataUrl] = useState<string | null>(null);

  useEffect(() => {
    let active = true;
    void createTableQrDataUrl(url).then((value) => {
      if (active) setDataUrl(value);
    });
    return () => {
      active = false;
    };
  }, [url]);

  return (
    <a
      href={dataUrl ?? undefined}
      download={`table-${number}-qr.png`}
      aria-disabled={!dataUrl}
      className={cn(
        'inline-flex min-h-11 sm:min-h-8 items-center justify-center gap-1 px-1 rounded-lg text-xs font-medium transition-colors',
        dataUrl ? 'text-accent hover:bg-accent-soft' : 'text-ink-subtle pointer-events-none',
      )}
      title="Download Standee QR"
    >
      <Download className="w-3.5 h-3.5 stroke-[1.75]" />
      <span>{dataUrl ? 'PNG' : 'Preparing…'}</span>
    </a>
  );
}

export function TableOrderingPage() {
  const inAppShell = useInAppShell();
  const queryClient = useQueryClient();
  const { currentWorkspace, setWorkspace, currentUser } = useWorkspaceStore();

  const { data: settings } = useQuery({
    queryKey: ['workspace-settings', currentWorkspace.id],
    queryFn: workspaceApi.getWorkspace,
  });

  const { data: tableSettingsData, refetch: refetchTableSettings, isLoading: tableSettingsLoading } = useQuery({
    queryKey: ['table-ordering-settings', currentWorkspace.id, currentUser.id, currentUser.role],
    queryFn: workspaceApi.getTableOrderingSettings,
  });

  const { data: storefrontDomainData, refetch: refetchStorefrontDomain } = useQuery({
    queryKey: ['table-ordering-storefront-domain', currentWorkspace.id],
    queryFn: workspaceApi.getStorefrontDomain,
  });

  const [tableOrderingEnabled, setTableOrderingEnabled] = useState(false);
  const [tablesList, setTablesList] = useState<string[]>([]);
  const [newTableName, setNewTableName] = useState('');
  const [tableQrList, setTableQrList] = useState<TableQrCredential[]>([]);
  const [canManageTableCredentials, setCanManageTableCredentials] = useState(false);
  const credentialScopeRef = useRef<string | null>(null);
  const [isSavingTableOrdering, setIsSavingTableOrdering] = useState(false);
  const [tableSaveSuccess, setTableSaveSuccess] = useState(false);
  const [tableSaveError, setTableSaveError] = useState<string | null>(null);
  const [rotatingTable, setRotatingTable] = useState<string | null>(null);

  useEffect(() => {
    const scope = `${currentWorkspace.id}:${currentUser.id}:${currentUser.role}`;
    if (credentialScopeRef.current !== null && credentialScopeRef.current !== scope) {
      credentialScopeRef.current = scope;
      setTableQrList([]);
      setCanManageTableCredentials(false);
    } else if (credentialScopeRef.current === null) {
      credentialScopeRef.current = scope;
    }

    if (tableSettingsData) {
      const snapshot = normalizeTableOrderingResponse(tableSettingsData);
      setTableOrderingEnabled(snapshot.enabled);
      setTableQrList(snapshot.qrCredentials);
      setCanManageTableCredentials(snapshot.canManageCredentials);
      setTablesList(snapshot.tableNumbers);
    }
  }, [currentWorkspace.id, currentUser.id, currentUser.role, tableSettingsData]);

  // Table QR scans are refused while the Dine-In channel is off in Business Profile.
  const savedDineInEnabled = settings?.dineInEnabled ?? currentWorkspace.dineInEnabled ?? true;
  const [isEnablingDineIn, setIsEnablingDineIn] = useState(false);

  const handleEnableDineIn = async () => {
    setIsEnablingDineIn(true);
    try {
      const updated = await workspaceApi.updateWorkspace({ dineInEnabled: true });
      queryClient.setQueryData(['workspace-settings', currentWorkspace.id], updated);
      setWorkspace(updated);
      queryClient.invalidateQueries({ queryKey: ['workspace-settings', currentWorkspace.id] });
      toast.success('Dine-In is on. Table QR codes will work now.');
    } catch (e: any) {
      toast.error(e?.response?.data?.message || e?.message || 'Could not turn on Dine-In. Please try again.');
    } finally {
      setIsEnablingDineIn(false);
    }
  };

  const handleAddSingleTable = () => {
    const trimmed = newTableName.trim();
    if (!trimmed) return;
    if (!isValidTableIdentifier(trimmed)) {
      setTableSaveError(TABLE_IDENTIFIER_ERROR);
      return;
    }
    if (tablesList.includes(trimmed)) {
      setTableSaveError(`Table "${trimmed}" already exists.`);
      return;
    }
    if (tablesList.length >= MAX_CONFIGURED_TABLES) {
      setTableSaveError(`You can configure up to ${MAX_CONFIGURED_TABLES} tables.`);
      return;
    }
    setTablesList((prev) => [...prev, trimmed]);
    setNewTableName('');
    setTableSaveError(null);
  };

  const handleRemoveTableCard = (index: number) => {
    setTablesList((prev) => prev.filter((_, i) => i !== index));
  };

  const handleAddPresetTables = (count: number) => {
    if (tablesList.length + count > MAX_CONFIGURED_TABLES) {
      setTableSaveError(`You can configure up to ${MAX_CONFIGURED_TABLES} tables.`);
      return;
    }
    const nextList = [...tablesList];
    let numericMax = 0;
    tablesList.forEach((t) => {
      const num = parseInt(t, 10);
      if (!isNaN(num) && num > numericMax) numericMax = num;
    });

    for (let i = 1; i <= count; i++) {
      const nextNum = String(numericMax + i);
      if (!nextList.includes(nextNum)) {
        nextList.push(nextNum);
      }
    }
    setTablesList(nextList);
  };

  const handleSaveTableOrdering = async () => {
    setIsSavingTableOrdering(true);
    setTableSaveError(null);
    const invalidTable = tablesList.find((table) => !isValidTableIdentifier(table.trim()));
    const normalizedTables = tablesList.map((table) => table.trim());
    if (normalizedTables.length > MAX_CONFIGURED_TABLES) {
      setTableSaveError(`You can configure up to ${MAX_CONFIGURED_TABLES} tables.`);
      setIsSavingTableOrdering(false);
      return;
    }
    if (invalidTable || normalizedTables.length !== new Set(normalizedTables).size) {
      setTableSaveError(invalidTable ? TABLE_IDENTIFIER_ERROR : 'Table identifiers must be unique.');
      setIsSavingTableOrdering(false);
      return;
    }
    // Removing saved tables revokes their printed QR codes: the owner must agree, naming how many stop working.
    const savedTables = tableSettingsData ? normalizeTableOrderingResponse(tableSettingsData).tableNumbers : [];
    const removedTables = savedTables.filter((table) => !normalizedTables.includes(table));
    if (removedTables.length > 0 && !window.confirm(tableRemovalConfirmText(removedTables))) {
      setIsSavingTableOrdering(false);
      return;
    }
    try {
      const res = await workspaceApi.updateTableOrderingSettings({
        enabled: tableOrderingEnabled,
        tables: normalizedTables,
        ...(removedTables.length > 0 ? { confirm_table_removal: true } : {}),
      });

      const snapshot = normalizeTableOrderingResponse(res);
      setTableQrList(snapshot.qrCredentials);
      setTablesList(snapshot.tableNumbers);
      setTableOrderingEnabled(snapshot.enabled);
      await refetchTableSettings();
      setTableSaveSuccess(true);
      setTimeout(() => setTableSaveSuccess(false), 2500);
    } catch (err: any) {
      setTableSaveError(err.message || 'Failed to save table ordering settings');
    } finally {
      setIsSavingTableOrdering(false);
    }
  };

  const handleRotateTableQr = async (tableNumber: string) => {
    if (!canManageTableCredentials || !tableOrderingEnabled || !isPersistedActiveTable(tableNumber, tableQrList, tableOrderingEnabled)) {
      return;
    }

    const confirmed = window.confirm(`Existing printed QR for Table ${tableNumber} will stop working.`);
    if (!confirmed || rotatingTable) return;

    setTableSaveError(null);
    setRotatingTable(tableNumber);
    try {
      const rotated = await workspaceApi.rotateTableQr(tableNumber);
      setTableQrList((current) => [
        ...current.filter((credential) => credential.number !== rotated.number),
        {
          number: String(rotated.number),
          tableToken: String(rotated.tableToken),
          url: String(rotated.url),
        },
      ]);
      setTableSaveSuccess(true);
      setTimeout(() => setTableSaveSuccess(false), 2500);
    } catch (err: any) {
      setTableSaveError(err.message || `Failed to rotate QR for Table ${tableNumber}.`);
    } finally {
      setRotatingTable(null);
    }
  };

  const tableLock = tableOrderingLock(tableSettingsData);

  const displayQrList = canManageTableCredentials
    ? activeTableQrCredentials(tableQrList, tablesList, tableOrderingEnabled)
    : [];

  const savedSnapshot = tableSettingsData ? normalizeTableOrderingResponse(tableSettingsData) : null;
  const hasUnsavedChanges = Boolean(
    savedSnapshot &&
      (savedSnapshot.enabled !== tableOrderingEnabled ||
        savedSnapshot.tableNumbers.length !== tablesList.length ||
        savedSnapshot.tableNumbers.some((t, idx) => t !== tablesList[idx])),
  );

  const handlePrintAllStandees = async () => {
    let qrDataUrls: string[];
    try {
      qrDataUrls = await Promise.all(displayQrList.map((table: any) => createTableQrDataUrl(table.url)));
    } catch {
      alert('Unable to prepare the table QR codes locally. Please try again.');
      return;
    }

    const printWin = window.open('', '_blank');
    if (!printWin) return;
    const html = `
      <!DOCTYPE html>
      <html>
        <head>
          <title>Table QR Standees - OrderPilot</title>
          <style>
            @page { size: A4 portrait; margin: 10mm; }
            * { box-sizing: border-box; }
            body { font-family: system-ui, -apple-system, sans-serif; padding: 0; margin: 0; background: #fff; }
            .grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 16px; width: 100%; }
            .standee {
              break-inside: avoid !important;
              page-break-inside: avoid !important;
              border: 2px solid #e2e8f0;
              border-radius: 16px;
              padding: 18px 14px;
              text-align: center;
              background: #fff;
              display: flex;
              flex-direction: column;
              align-items: center;
              justify-content: space-between;
            }
            .brand-logo { height: 38px; width: auto; margin: 0 auto 6px; display: block; object-fit: contain; }
            .table-title { font-size: 22px; font-weight: 800; margin: 6px 0 2px; color: #0f172a; letter-spacing: -0.5px; }
            .subtitle { font-size: 11px; color: #64748b; font-weight: 600; margin-bottom: 10px; }
            .qr { width: 180px; height: 180px; margin: 0 auto 8px; display: block; }
            .url { font-size: 9px; font-family: monospace; color: #94a3b8; word-break: break-all; }
            @media print { body { padding: 0; margin: 0; } }
          </style>
        </head>
        <body>
          <div class="grid">
            ${displayQrList.map((t: any, index: number) => `
              <div class="standee">
                <div>
                  <img class="brand-logo" src="${window.location.origin}/brand/logo.png" alt="OrderPilot" />
                  <div class="subtitle">Scan to View Menu & Place Order</div>
                </div>
                <img class="qr" src="${qrDataUrls[index]}" />
                <div>
                  <div class="table-title">TABLE ${t.number}</div>
                  <div class="url">Secure HMAC Token Verified</div>
                </div>
              </div>
            `).join('')}
          </div>
          <script>window.onload = function() { window.print(); }</script>
        </body>
      </html>
    `;
    printWin.document.write(html);
    printWin.document.close();
  };

  // The platform refuses table ordering for this restaurant (e.g. a monthly plan without it): say so once, clearly, and offer no
  // controls that cannot work (no switch, no table editor, no print, no save).
  // Until the server has answered, do not flash controls that may turn out to be refused.
  if (tableSettingsLoading) {
    return <p role="status" className="p-4 text-sm text-ink-muted" data-testid="table-ordering-loading">Loading table ordering…</p>;
  }
  if (tableLock.locked) {
    return (
      <div className={cn('w-full', inAppShell ? 'space-y-3' : 'space-y-5')}>
        {!inAppShell && (
          <header>
            <h1 className="text-2xl font-bold text-ink sm:text-3xl">Table &amp; QR</h1>
          </header>
        )}
        <section
          role="status"
          aria-labelledby="table-ordering-locked-title"
          data-testid="table-ordering-locked"
          data-reason={tableLock.code}
          className="flex items-start gap-3 rounded-xl border border-line bg-counter p-4"
        >
          <Lock className="mt-0.5 h-5 w-5 shrink-0 text-ink-muted" aria-hidden="true" />
          <div>
            <h2 id="table-ordering-locked-title" className="text-sm font-semibold text-ink">{tableLock.title}</h2>
            <p className="mt-1 text-sm text-ink-muted">{tableLock.message}</p>
          </div>
        </section>
      </div>
    );
  }

  return (
    <div className={cn('w-full', inAppShell ? 'space-y-3' : 'space-y-5')}>
      {!inAppShell && (
        <header className="flex flex-wrap items-center justify-between gap-3">
          <div>
            <h1 className="text-2xl font-bold text-ink sm:text-3xl">Table &amp; QR</h1>
            <p className="mt-1 text-sm text-ink-muted">
              Allow sitting customers to scan table QR codes and place orders directly from their smartphone.
            </p>
          </div>
        </header>
      )}

      {/* Compact Top Toolbar (matches Orders / Menu / Customers) */}
      <div className="flex flex-wrap items-center justify-between gap-2.5">
        <div className="inline-flex min-h-11 sm:min-h-10 items-center gap-3 rounded-lg border border-line bg-paper px-3 py-1.5">
          <QrCode className="w-4 h-4 text-accent shrink-0 stroke-[1.75]" />
          <span className="text-sm font-semibold text-ink">Turn on table QR ordering</span>
          <span
            className={cn(
              'px-2 py-0.5 rounded-full text-xs font-semibold',
              tableOrderingEnabled ? 'bg-accent-soft text-accent-strong' : 'bg-counter text-ink-muted',
            )}
          >
            {tableOrderingEnabled ? 'Live' : 'Off'}
          </span>
          <Switch
            aria-label="Table QR ordering"
            checked={tableOrderingEnabled}
            onCheckedChange={setTableOrderingEnabled}
          />
        </div>

        <div className="flex flex-wrap items-center gap-2">
          {tableSaveSuccess && (
            <p role="status" className="inline-flex items-center gap-1.5 text-sm font-medium text-success mr-1">
              <Check className="h-4 w-4 stroke-[1.75]" aria-hidden="true" />
              Saved
            </p>
          )}
          {!tableSaveSuccess && hasUnsavedChanges && (
            <span className="inline-flex items-center gap-1.5 rounded-full bg-warning-soft px-2.5 py-1 text-xs font-semibold text-warning mr-1">
              <span className="h-1.5 w-1.5 rounded-full bg-warning" />
              Unsaved changes
            </span>
          )}
          {displayQrList[0]?.url && (
            <a
              href={displayQrList[0].url}
              target="_blank"
              rel="noopener noreferrer"
              className="inline-flex min-h-11 sm:min-h-9 items-center justify-center gap-1.5 px-3 rounded-lg bg-paper border border-line text-ink text-sm font-semibold hover:bg-counter transition-colors"
            >
              <ExternalLink className="w-4 h-4 stroke-[1.75]" />
              <span>Customer view</span>
            </a>
          )}
          {displayQrList.length > 0 && (
            <Button type="button" variant="outline" onClick={() => void handlePrintAllStandees()}>
              <Printer className="h-4 w-4 stroke-[1.75]" aria-hidden="true" />
              <span>Print all</span>
            </Button>
          )}
          <Button onClick={handleSaveTableOrdering} disabled={isSavingTableOrdering}>
            {isSavingTableOrdering ? (
              <>
                <Loader2 className="w-4 h-4 animate-spin stroke-[1.75]" />
                <span>Saving</span>
              </>
            ) : (
              <>
                <RefreshCw className="w-4 h-4 stroke-[1.75]" />
                <span>Save changes</span>
              </>
            )}
          </Button>
        </div>
      </div>

      {tableSaveError && (
        <div className="p-3.5 rounded-xl bg-danger-soft border border-danger/30 text-danger text-sm flex items-center gap-2">
          <AlertCircle className="w-4 h-4 shrink-0 stroke-[1.75]" />
          <span>{tableSaveError}</span>
        </div>
      )}

      {!savedDineInEnabled && (
        <div
          role="alert"
          data-testid="dine-in-off-warning"
          className="p-3.5 rounded-xl bg-warning-soft border border-warning/30 text-warning text-sm flex flex-col sm:flex-row sm:items-center justify-between gap-3"
        >
          <span className="flex items-start gap-2">
            <AlertCircle className="w-4 h-4 shrink-0 mt-0.5 stroke-[1.75]" />
            <span>
              <strong>Dine-In is switched off,</strong> so customers who scan a table QR are told table ordering is unavailable.
              Turn it on to let table QR codes work.
            </span>
          </span>
          <button
            type="button"
            onClick={handleEnableDineIn}
            disabled={isEnablingDineIn}
            className="inline-flex min-h-11 shrink-0 items-center rounded-lg bg-accent px-4 text-sm font-semibold text-paper hover:bg-accent-strong disabled:opacity-60 sm:min-h-9"
          >
            {isEnablingDineIn ? 'Turning on…' : 'Turn on Dine-In'}
          </button>
        </div>
      )}

      {/* Consolidated Tables & QR Standees Card */}
      <Card className="p-4 sm:p-5 rounded-xl border border-line bg-paper space-y-4">
        <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-3 pb-3.5 border-b border-line">
          <div className="flex items-center gap-2 w-full lg:max-w-md">
            <Input
              value={newTableName}
              onChange={(e) => setNewTableName(e.target.value)}
              onKeyDown={(e) => {
                if (e.key === 'Enter') {
                  e.preventDefault();
                  handleAddSingleTable();
                }
              }}
              placeholder="Table # or name (e.g. 11, VIP)"
              className="h-11 sm:h-9 px-3 rounded-lg border border-line bg-paper text-ink text-sm focus:border-accent focus:ring-1 focus:ring-accent flex-1"
            />
            <Button type="button" onClick={handleAddSingleTable} className="shrink-0">
              <Plus className="w-4 h-4 stroke-[1.75]" />
              <span>Add Table</span>
            </Button>
          </div>

          <div className="flex flex-wrap items-center gap-2">
            <span className="text-xs font-semibold text-ink-muted tabular-nums mr-1">
              {tablesList.length} {tablesList.length === 1 ? 'table' : 'tables'}
            </span>
            <button
              type="button"
              onClick={() => handleAddPresetTables(5)}
              className="min-h-11 sm:min-h-9 px-3 text-xs font-semibold rounded-lg border border-line bg-counter hover:bg-line text-ink transition-colors"
            >
              +5 Tables
            </button>
            <button
              type="button"
              onClick={() => handleAddPresetTables(10)}
              className="min-h-11 sm:min-h-9 px-3 text-xs font-semibold rounded-lg border border-line bg-counter hover:bg-line text-ink transition-colors"
            >
              +10 Tables
            </button>
            {tablesList.length > 0 && (
              <button
                type="button"
                onClick={() => setTablesList([])}
                className="min-h-11 sm:min-h-9 px-3 text-xs font-semibold rounded-lg border border-danger/20 bg-danger-soft text-danger hover:bg-danger/15 transition-colors"
              >
                Clear All
              </button>
            )}
          </div>
        </div>

        {tablesList.length > 0 ? (
          <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
            {tablesList.map((tableName, index) => {
              const activeQr = displayQrList.find((qr: any) => qr.number === tableName);
              const isActive = isPersistedActiveTable(tableName, tableQrList, tableOrderingEnabled);

              return (
                <div
                  key={`${tableName}-${index}`}
                  className="p-3.5 rounded-xl border border-line bg-paper hover:border-line-strong transition-colors flex flex-col justify-between gap-3"
                >
                  <div className="flex items-start justify-between gap-2">
                    <div className="min-w-0">
                      <div className="flex items-center gap-1.5">
                        <QrCode className="w-4 h-4 text-accent-strong shrink-0 stroke-[1.75]" />
                        <span className="font-bold text-sm text-ink truncate">
                          Table {tableName}
                        </span>
                      </div>
                      <span
                        className={cn(
                          'mt-1.5 inline-flex items-center gap-1.5 text-[11px] font-semibold px-2 py-0.5 rounded-full',
                          isActive ? 'text-accent-strong bg-accent-soft' : 'text-warning bg-warning-soft',
                        )}
                      >
                        <span className={cn('h-1.5 w-1.5 rounded-full', isActive ? 'bg-accent' : 'bg-warning')} />
                        {isActive ? 'Active QR' : 'Unsaved / Preview'}
                      </span>
                    </div>
                    <button
                      type="button"
                      onClick={() => handleRemoveTableCard(index)}
                      className="flex h-11 w-11 sm:h-7 sm:w-7 shrink-0 items-center justify-center rounded-lg text-ink-subtle hover:bg-danger-soft hover:text-danger focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                      title="Remove table"
                      aria-label={`Remove table ${tableName}`}
                    >
                      <Trash2 className="w-3.5 h-3.5 stroke-[1.75]" />
                    </button>
                  </div>

                  {activeQr ? (
                    <>
                      <div className="p-3 rounded-lg bg-counter/60 border border-line flex items-center justify-center">
                        <div className="p-2 rounded-lg bg-paper border border-line/70">
                          <TableQrPreview url={activeQr.url} number={tableName} />
                        </div>
                      </div>

                      <div className="grid grid-cols-4 items-center gap-1 pt-2.5 border-t border-line">
                        <a
                          href={activeQr.url}
                          target="_blank"
                          rel="noopener noreferrer"
                          className="inline-flex min-h-11 sm:min-h-8 items-center justify-center gap-1 px-1 rounded-lg text-ink-muted hover:text-ink hover:bg-counter text-xs font-medium transition-colors"
                          title="Test Order Page"
                        >
                          <ExternalLink className="w-3.5 h-3.5 stroke-[1.75]" />
                          <span>Test</span>
                        </a>
                        <button
                          type="button"
                          onClick={() => {
                            navigator.clipboard.writeText(activeQr.url);
                            toast.success(`Copied URL for Table ${tableName}`);
                          }}
                          className="inline-flex min-h-11 sm:min-h-8 items-center justify-center gap-1 px-1 rounded-lg text-ink-muted hover:text-ink hover:bg-counter text-xs font-medium transition-colors"
                          title="Copy URL"
                        >
                          <Copy className="w-3.5 h-3.5 stroke-[1.75]" />
                          <span>Copy</span>
                        </button>
                        <TableQrDownload url={activeQr.url} number={tableName} />
                        <button
                          type="button"
                          onClick={() => void handleRotateTableQr(tableName)}
                          disabled={rotatingTable !== null}
                          className="inline-flex min-h-11 sm:min-h-8 items-center justify-center gap-1 px-1 rounded-lg text-ink-muted hover:text-warning hover:bg-warning-soft text-xs font-medium transition-colors disabled:cursor-not-allowed disabled:opacity-50"
                          title={`Rotate QR for Table ${tableName}`}
                        >
                          <RotateCcw className={cn('w-3.5 h-3.5 stroke-[1.75]', rotatingTable === tableName && 'animate-spin')} />
                          <span>{rotatingTable === tableName ? 'Rotating...' : 'Rotate'}</span>
                        </button>
                      </div>
                    </>
                  ) : (
                    <div className="min-h-[144px] rounded-lg border border-dashed border-line bg-counter/40 px-3 py-5 flex flex-col items-center justify-center gap-1.5 text-center">
                      <QrCode className="w-6 h-6 text-ink-subtle/50 stroke-[1.5]" />
                      <span className="text-xs font-medium text-ink-muted">
                        {tableOrderingEnabled
                          ? 'Save changes to generate QR'
                          : 'Ordering turned off'}
                      </span>
                    </div>
                  )}
                </div>
              );
            })}
          </div>
        ) : (
          <div className="rounded-xl border border-dashed border-line-strong bg-counter px-5 py-8 text-center">
            <p className="text-sm font-semibold text-ink">No tables configured yet.</p>
            <p className="mt-1 text-sm text-ink-muted">Add a table above, then save changes to issue its secure QR credential.</p>
          </div>
        )}
      </Card>

      {/* Storefront & QR Custom Domain Card */}
      {storefrontDomainData?.can_manage && (
        <Card className="p-4 sm:p-5 rounded-xl border border-line bg-paper">
          <StorefrontCustomDomainSection
            storefrontDomainData={storefrontDomainData}
            refetchStorefrontDomain={refetchStorefrontDomain}
            refetchTableSettings={refetchTableSettings}
          />
        </Card>
      )}
    </div>
  );
}
