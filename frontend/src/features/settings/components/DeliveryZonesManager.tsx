import { useState } from 'react';
import { toast } from 'sonner';
import { Edit2, Navigation, Plus, Trash2 } from 'lucide-react';
import { Button } from '../../../components/ui/button';
import { Card, CardTitle } from '../../../components/ui/card';
import { ConfirmModal } from '../../../components/ui/confirm-modal';
import { Input } from '../../../components/ui/input';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import { useWorkspaceStore } from '../../../store/workspace.store';
import { workspaceApi } from '../../../api/workspace.api';
import { DeliveryZone } from '../../../types';

/**
 * Delivery zones and area rates: operational restaurant configuration, so it is available to owners and managers whatever the
 * plan or wallet state. It reads and saves only through the workspace API (never the premium Knowledge endpoints) and shows
 * the zones of the restaurant that is open now. It is keyed by restaurant, so switching restaurants resets any open form.
 */
export function DeliveryZonesManager() {
  const workspaceId = useWorkspaceStore((s) => s.currentWorkspace.id);
  return <DeliveryZonesEditor key={workspaceId} workspaceId={workspaceId} />;
}

function DeliveryZonesEditor({ workspaceId }: { workspaceId: string }) {
  const { currentWorkspace, currentUser, setWorkspace } = useWorkspaceStore();
  const canMutate = currentUser.role === 'owner' || currentUser.role === 'manager';
  const isRestaurant = currentWorkspace.vertical === 'restaurant';
  const deliveryZones = currentWorkspace.deliveryZones || [];

  // Delivery Zone Modal
  const [zoneModalOpen, setZoneModalOpen] = useState(false);
  const [zoneToDelete, setZoneToDelete] = useState<DeliveryZone | null>(null);
  const [zoneError, setZoneError] = useState<string | null>(null);
  const [editingZoneId, setEditingZoneId] = useState<string | null>(null);
  const [zoneName, setZoneName] = useState('');
  const [zoneKeywords, setZoneKeywords] = useState('');
  const [zoneFee, setZoneFee] = useState<number | ''>('');
  const [zoneMinOrder, setZoneMinOrder] = useState<number | ''>('');
  const [isSavingZone, setIsSavingZone] = useState(false);

  const handleOpenAddZone = () => {
    setEditingZoneId(null);
    setZoneError(null);
    setZoneName('');
    setZoneKeywords('');
    setZoneFee('');
    setZoneMinOrder('');
    setZoneModalOpen(true);
  };

  const handleOpenEditZone = (z: DeliveryZone) => {
    setEditingZoneId(z.id);
    setZoneName(z.name);
    setZoneKeywords(z.keywords ? z.keywords.join(', ') : '');
    setZoneFee(z.fee);
    setZoneMinOrder(z.min_order ?? '');
    setZoneModalOpen(true);
  };

  const handleSaveZone = async (e: React.FormEvent) => {
    e.preventDefault();
    setZoneError(null);

    if (!zoneName.trim()) {
      setZoneError('Zone name is required.');
      toast.error('Zone name is required.');
      return;
    }

    if (zoneFee === '' || zoneFee === null || zoneFee === undefined) {
      setZoneError('Delivery fee is required.');
      toast.error('Delivery fee is required.');
      return;
    }

    const parsedFee = Number(zoneFee);
    if (isNaN(parsedFee) || parsedFee < 0) {
      setZoneError('Delivery fee must be a valid non-negative number.');
      toast.error('Delivery fee must be a valid non-negative number.');
      return;
    }

    let parsedMinOrder: number | null = null;
    if (zoneMinOrder !== '' && zoneMinOrder !== null && zoneMinOrder !== undefined) {
      const numMin = Number(zoneMinOrder);
      if (isNaN(numMin) || numMin < 0) {
        setZoneError('Minimum order requirement must be a valid non-negative number.');
        toast.error('Minimum order requirement must be a valid non-negative number.');
        return;
      }
      parsedMinOrder = numMin;
    }

    setIsSavingZone(true);
    const keywordsArr = zoneKeywords
      .split(',')
      .map((k) => k.trim().toLowerCase())
      .filter((k) => k.length > 0);

    let newZones: DeliveryZone[] = [];
    if (editingZoneId !== null && editingZoneId !== '') {
      newZones = deliveryZones.map((z) =>
        z.id === editingZoneId
          ? {
              ...z,
              name: zoneName.trim(),
              keywords: keywordsArr,
              fee: parsedFee,
              min_order: parsedMinOrder,
            }
          : z
      );
    } else {
      const newZoneObj: DeliveryZone = {
        id: crypto.randomUUID ? crypto.randomUUID() : `zone_${Date.now()}`,
        name: zoneName.trim(),
        keywords: keywordsArr,
        fee: parsedFee,
        min_order: parsedMinOrder,
      };
      newZones = [...deliveryZones, newZoneObj];
    }

    try {
      const updated = await workspaceApi.updateWorkspace({ deliveryZones: newZones });
      if (useWorkspaceStore.getState().currentWorkspace.id === workspaceId) setWorkspace(updated);
      toast.success('Delivery zone saved successfully.');
      setZoneModalOpen(false);
    } catch (err: any) {
      const errMessage = err?.message || 'Failed to save delivery zone. Please try again.';
      setZoneError(errMessage);
      toast.error(errMessage);
    } finally {
      setIsSavingZone(false);
    }
  };

  const handleDeleteZone = async (zoneId: string) => {
    if (!canMutate) return;
    const zone = deliveryZones.find((z) => z.id === zoneId);
    if (!zone) {
      toast.error('This delivery zone could not be identified. Refresh the page and try again.');
      return;
    }
    const newZones = deliveryZones.filter((z) => z.id !== zoneId);
    setIsSavingZone(true);
    try {
      const updated = await workspaceApi.updateWorkspace({ deliveryZones: newZones });
      if (useWorkspaceStore.getState().currentWorkspace.id === workspaceId) setWorkspace(updated);
      toast.success('Delivery zone removed successfully.');
    } catch (err: any) {
      toast.error(err?.message || 'Failed to delete delivery zone. Please try again.');
    } finally {
      setIsSavingZone(false);
    }
  };

  if (!isRestaurant) return null;

  return (
    <>
      <Card className="p-6 sm:p-8 space-y-6 rounded-2xl border border-slate-200/80 shadow-[0_1px_3px_rgba(0,0,0,0.02)] bg-white">
        <div className="flex flex-col gap-3 pb-3 border-b border-slate-100 sm:flex-row sm:items-center sm:justify-between">
          <div className="flex items-center gap-3">
            <div className="w-8 h-8 rounded-lg bg-emerald-50 border border-emerald-200/70 flex items-center justify-center text-[#16A34A] shrink-0">
              <Navigation className="w-4.5 h-4.5 stroke-[2]" />
            </div>
            <CardTitle className="text-base font-bold text-slate-900">Delivery Zones & Area Rates ({deliveryZones.length})</CardTitle>
          </div>
          {canMutate && <Button type="button" onClick={handleOpenAddZone} className="h-11 w-full min-w-[180px] px-5 text-sm font-semibold gap-2 bg-[#16A34A] hover:bg-[#15803D] text-white rounded-xl shadow-sm whitespace-nowrap sm:w-auto">
            <Plus className="w-4 h-4" />
            <span>Add Delivery Zone</span>
          </Button>}
        </div>

        <p className="text-sm text-slate-500">
          Define custom delivery fees and minimum order requirements for specific areas. The WhatsApp bot automatically matches the customer's area and calculates the exact delivery fee.
        </p>

        <div className="grid grid-cols-1 md:grid-cols-3 gap-3.5">
          {deliveryZones.map((zone) => (
            <div
              key={zone.id}
              className="p-4 rounded-xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] flex flex-col justify-between gap-3 relative hover:border-slate-300 transition-all"
            >
              <div>
                <div className="flex items-center justify-between gap-2">
                  <h4 className="font-bold text-sm text-slate-900 truncate">{zone.name}</h4>
                  <span className="px-2 py-0.5 rounded-md bg-emerald-50 border border-emerald-200/60 text-[#16A34A] font-bold text-xs shrink-0">
                    Rs {zone.fee}
                  </span>
                </div>

                <p className="text-[11px] text-slate-500 mt-1">
                  Min. Order:{' '}
                  <strong className="text-slate-900 font-semibold">
                    {zone.min_order !== null && zone.min_order !== undefined
                      ? (zone.min_order === 0 ? 'Rs 0 (No minimum)' : `Rs ${zone.min_order}`)
                      : currentWorkspace.minOrder !== null && currentWorkspace.minOrder !== undefined
                      ? `Uses default minimum (Rs ${currentWorkspace.minOrder})`
                      : 'No minimum'}
                  </strong>
                </p>

                {zone.keywords && zone.keywords.length > 0 && (
                  <div className="flex flex-wrap gap-1 mt-2.5">
                    {zone.keywords.slice(0, 4).map((kw, i) => (
                      <span
                        key={i}
                        className="text-[10px] px-1.5 py-0.5 rounded-md bg-slate-100 border border-slate-200 text-slate-700 font-medium"
                      >
                        {kw}
                      </span>
                    ))}
                    {zone.keywords.length > 4 && (
                      <span className="text-[10px] px-1.5 py-0.5 rounded-md bg-slate-100 text-slate-500 font-medium">
                        +{zone.keywords.length - 4} more
                      </span>
                    )}
                  </div>
                )}
              </div>

              <div className="flex items-center justify-end gap-2 pt-2 border-t border-slate-100">
                <button
                  onClick={() => handleOpenEditZone(zone)}
                  disabled={!canMutate}
                  className="inline-flex h-9 items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 text-sm font-medium text-slate-600 transition-colors hover:border-emerald-200 hover:bg-emerald-50 hover:text-[#16A34A]"
                  title="Edit Zone"
                >
                  <Edit2 className="w-3.5 h-3.5" />
                  <span>Edit</span>
                </button>
                <span className="text-slate-300">|</span>
                <button
                  onClick={() => canMutate && setZoneToDelete(zone)}
                  disabled={!canMutate}
                  className="inline-flex h-9 items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 text-sm font-medium text-slate-600 transition-colors hover:border-red-200 hover:bg-red-50 hover:text-red-600"
                  title="Delete Zone"
                >
                  <Trash2 className="w-3.5 h-3.5" />
                  <span>Remove</span>
                </button>
              </div>
            </div>
          ))}
        </div>
      </Card>

      {/* Add / Edit Delivery Zone Modal */}
      <Dialog open={zoneModalOpen} onOpenChange={setZoneModalOpen}>
        <DialogContent className="max-w-md">
          <DialogHeader>
            <DialogTitle>
              {editingZoneId ? 'Edit Delivery Zone' : 'Add Delivery Zone & Rate'}
            </DialogTitle>
          </DialogHeader>

          <form onSubmit={handleSaveZone} className="space-y-4">
            {zoneError && (
              <div className="text-xs text-red-600 font-semibold bg-red-50 border border-red-200 px-3 py-1.5 rounded-lg">
                {zoneError}
              </div>
            )}
            <div className="space-y-1">
              <label className="text-xs font-semibold uppercase text-brand-slate">
                Zone Name
              </label>
              <Input
                value={zoneName}
                onChange={(e) => setZoneName(e.target.value)}
                placeholder="e.g. Qasimabad & Wadhu Wah"
                required
              />
            </div>

            <div className="space-y-1">
              <label className="text-xs font-semibold uppercase text-brand-slate">
                Keywords / Sub-areas (Comma Separated)
              </label>
              <Input
                value={zoneKeywords}
                onChange={(e) => setZoneKeywords(e.target.value)}
                placeholder="e.g. qasimabad, wadhu wah, nasim nagar, citizen colony"
              />
              <span className="text-[11px] text-brand-muted block">
                The bot uses these keywords to detect customer delivery locations on WhatsApp.
              </span>
            </div>

            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1">
                <label className="text-xs font-semibold uppercase text-brand-slate">
                  Delivery Fee (PKR)
                </label>
                <Input
                  type="number"
                  value={zoneFee}
                  onChange={(e) => setZoneFee(e.target.value === '' ? '' : Number(e.target.value))}
                  placeholder="150"
                  required
                />
              </div>

              <div className="space-y-1">
                <label className="text-xs font-semibold uppercase text-brand-slate">
                  Min. Order Requirement (PKR)
                </label>
                <Input
                  type="number"
                  value={zoneMinOrder}
                  onChange={(e) => setZoneMinOrder(e.target.value === '' ? '' : Number(e.target.value))}
                  placeholder="700 (Optional)"
                />
              </div>
            </div>

            <div className="pt-2 flex justify-end gap-2">
              <Button type="button" variant="outline" onClick={() => setZoneModalOpen(false)}>
                Cancel
              </Button>
              <Button type="submit" disabled={isSavingZone} className="font-bold">
                {isSavingZone ? 'Saving...' : 'Save Zone'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>

      <ConfirmModal
        isOpen={Boolean(zoneToDelete)}
        onClose={() => setZoneToDelete(null)}
        onConfirm={async () => {
          if (zoneToDelete) await handleDeleteZone(zoneToDelete.id);
          setZoneToDelete(null);
        }}
        title="Delete Delivery Zone?"
        description={zoneToDelete ? `This will remove the delivery zone "${zoneToDelete.name}" and its area rate from this workspace.` : ''}
        confirmText="Delete Zone"
        isLoading={isSavingZone}
      />
    </>
  );
}
