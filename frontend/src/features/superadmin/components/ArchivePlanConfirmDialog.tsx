import React from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { AlertTriangle, Loader2 } from 'lucide-react';
import { toast } from 'sonner';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '../../../components/ui/dialog';
import { Button } from '../../../components/ui/button';
import { subscriptionBillingAdminApi } from '../api/subscriptionBillingAdminApi';

interface ArchivePlanConfirmDialogProps {
  planId: string | null;
  planName: string;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  onSuccess?: () => void;
}

export function ArchivePlanConfirmDialog({
  planId,
  planName,
  open,
  onOpenChange,
  onSuccess,
}: ArchivePlanConfirmDialogProps) {
  const queryClient = useQueryClient();

  const archiveMutation = useMutation({
    mutationFn: async () => {
      if (!planId) return;
      return subscriptionBillingAdminApi.archivePlan(planId);
    },
    onSuccess: () => {
      toast.success(`Plan "${planName}" archived successfully`);
      queryClient.invalidateQueries({ queryKey: ['superadmin', 'subscription-plans'] });
      queryClient.invalidateQueries({ queryKey: ['admin-subscription-plans'] });
      if (planId) {
        queryClient.invalidateQueries({ queryKey: ['superadmin', 'subscription-plan-detail', planId] });
      }
      onOpenChange(false);
      onSuccess?.();
    },
    onError: (err: any) => {
      toast.error(err?.message || 'Failed to archive plan');
    },
  });

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="sm:max-w-md">
        <DialogHeader>
          <div className="flex items-center gap-3">
            <span className="p-2.5 rounded-xl bg-amber-50 text-amber-700 border border-amber-200">
              <AlertTriangle className="w-5 h-5" />
            </span>
            <div>
              <DialogTitle className="text-base font-bold text-slate-900">Archive Subscription Plan</DialogTitle>
              <DialogDescription className="text-xs text-slate-500 mt-0.5">
                Are you sure you want to archive <strong className="text-slate-800">{planName}</strong>?
              </DialogDescription>
            </div>
          </div>
        </DialogHeader>

        <div className="py-2 text-xs text-slate-600 space-y-2">
          <p>
            Archiving will immediately unpublish this plan and make it inactive. It will no longer appear in the public
            catalog or be selectable for new subscriptions.
          </p>
          <p className="text-[11px] text-slate-500 bg-slate-50 p-2 rounded-lg border border-slate-200">
            Existing subscribers pinned to an immutable version of this plan will remain unaffected.
          </p>
        </div>

        <DialogFooter className="gap-2 sm:gap-0">
          <Button
            type="button"
            variant="outline"
            size="sm"
            onClick={() => onOpenChange(false)}
            disabled={archiveMutation.isPending}
          >
            Cancel
          </Button>
          <Button
            type="button"
            variant="destructive"
            size="sm"
            onClick={() => archiveMutation.mutate()}
            disabled={archiveMutation.isPending}
            className="bg-rose-600 hover:bg-rose-700 text-white font-medium"
          >
            {archiveMutation.isPending && <Loader2 className="w-3.5 h-3.5 mr-1.5 animate-spin" />}
            Confirm Archive
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
