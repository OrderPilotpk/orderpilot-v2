import React from 'react';
import {
  Dialog,
  DialogContent,
  DialogTitle,
  DialogDescription,
  DialogFooter,
} from './dialog';
import { Button } from './button';
import { AlertTriangle, Trash2, Loader2 } from 'lucide-react';

interface ConfirmModalProps {
  isOpen: boolean;
  onClose: () => void;
  onConfirm: () => void | Promise<void>;
  title: string;
  description: string;
  confirmText?: string;
  cancelText?: string;
  variant?: 'danger' | 'warning' | 'primary';
  icon?: React.ReactNode;
  hideCloseButton?: boolean;
  isLoading?: boolean;
  loadingText?: string;
}

export function ConfirmModal({
  isOpen,
  onClose,
  onConfirm,
  title,
  description,
  confirmText = 'Confirm',
  cancelText = 'Cancel',
  variant = 'danger',
  icon,
  hideCloseButton = false,
  isLoading = false,
  loadingText = 'Processing...',
}: ConfirmModalProps) {
  const handleConfirm = async () => {
    await onConfirm();
  };
  const showSideIcon = icon !== null;

  return (
    <Dialog open={isOpen} onOpenChange={(open) => !open && !isLoading && onClose()}>
      <DialogContent className={showSideIcon ? 'max-w-md p-6' : 'max-w-sm p-6'} hideCloseButton={hideCloseButton}>
        <div className={showSideIcon ? 'flex items-start gap-4' : ''}>
          {showSideIcon && (
            <div
              className={`h-11 w-11 rounded-lg flex items-center justify-center shrink-0 ${
                variant === 'danger'
                  ? 'bg-danger-soft text-danger'
                  : variant === 'primary'
                    ? 'bg-accent-soft text-accent-strong'
                    : 'bg-warning-soft text-warning'
              }`}
            >
              {icon ?? (variant === 'danger' ? (
                <Trash2 className="w-5 h-5" />
              ) : (
                <AlertTriangle className="w-5 h-5" />
              ))}
            </div>
          )}
          <div className="space-y-1.5 flex-1">
            <DialogTitle className="text-base font-semibold text-ink">
              {title}
            </DialogTitle>
            <DialogDescription className="text-sm text-ink-muted leading-relaxed">
              {description}
            </DialogDescription>
          </div>
        </div>

        <DialogFooter className="flex items-center justify-end gap-2 border-t-0 pt-1">
          <Button
            type="button"
            variant="outline"
            onClick={onClose}
            disabled={isLoading}
            className="font-semibold"
          >
            {cancelText}
          </Button>
          <Button
            type="button"
            onClick={handleConfirm}
            disabled={isLoading}
            variant={variant === 'danger' ? 'destructive' : 'default'}
            className="gap-1.5 font-semibold"
          >
            {isLoading ? (
              <>
                <Loader2 className="w-3.5 h-3.5 animate-spin" />
                <span>{loadingText}</span>
              </>
            ) : (
              <>
                {variant === 'danger' && <Trash2 className="w-3.5 h-3.5" />}
                <span>{confirmText}</span>
              </>
            )}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
