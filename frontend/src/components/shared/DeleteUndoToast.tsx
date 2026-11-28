import { useState, useEffect } from 'react';
import { toast } from 'sonner';
import { X } from 'lucide-react';

export interface DeleteUndoToastCardProps {
  itemName: string;
  itemType?: string;
  onUndo: () => void;
  onClose: () => void;
  durationSeconds?: number;
}

export function DeleteUndoToastCard({
  itemName,
  itemType = 'Item',
  onUndo,
  onClose,
  durationSeconds = 10,
}: DeleteUndoToastCardProps) {
  const [secondsLeft, setSecondsLeft] = useState(durationSeconds);

  useEffect(() => {
    const timer = setInterval(() => {
      setSecondsLeft((prev) => {
        if (prev <= 1) {
          clearInterval(timer);
          onClose();
          return 0;
        }
        return prev - 1;
      });
    }, 1000);
    return () => clearInterval(timer);
  }, [onClose]);

  return (
    <div
      style={{ pointerEvents: 'auto' }}
      onPointerDown={(e) => e.stopPropagation()}
      className="pointer-events-auto relative w-[380px] max-w-[calc(100vw-32px)] bg-paper text-ink border border-line shadow-xl rounded-2xl p-4 flex items-center justify-between gap-3 animate-in fade-in slide-in-from-bottom-4"
    >
      <button
        type="button"
        style={{ pointerEvents: 'auto' }}
        onPointerDown={(e) => e.stopPropagation()}
        onClick={(e) => {
          e.stopPropagation();
          onClose();
        }}
        className="pointer-events-auto absolute -top-2.5 -left-2.5 w-6 h-6 rounded-full bg-paper border border-line shadow-sm flex items-center justify-center text-ink-muted hover:text-ink hover:bg-counter transition-colors cursor-pointer"
        title="Dismiss and confirm"
      >
        <X className="w-3.5 h-3.5" />
      </button>

      <div className="flex-1 min-w-0 pr-2">
        <p className="text-sm font-semibold text-ink tracking-tight truncate">
          {itemType} &quot;{itemName}&quot; deleted
        </p>
        <p className="text-xs text-ink-muted mt-0.5">
          You can undo this deletion within {secondsLeft} seconds.
        </p>
      </div>

      <button
        type="button"
        style={{ pointerEvents: 'auto' }}
        onPointerDown={(e) => e.stopPropagation()}
        onClick={(e) => {
          e.stopPropagation();
          onUndo();
        }}
        className="pointer-events-auto px-3.5 py-1.5 bg-slate-900 hover:bg-slate-800 text-white text-xs font-semibold rounded-lg transition-all shrink-0 cursor-pointer active:scale-95 shadow-sm"
      >
        Undo ({secondsLeft}s)
      </button>
    </div>
  );
}

export interface ShowDeleteUndoToastOptions {
  itemName: string;
  itemType?: string;
  onUndo: () => void;
  onCommit: () => void | Promise<void>;
  durationSeconds?: number;
}

export function showDeleteUndoToast({
  itemName,
  itemType = 'Item',
  onUndo,
  onCommit,
  durationSeconds = 10,
}: ShowDeleteUndoToastOptions) {
  let isUndone = false;
  let isCommitted = false;

  const executeCommit = () => {
    if (!isUndone && !isCommitted) {
      isCommitted = true;
      onCommit();
    }
  };

  const toastId = toast.custom(
    (t) => (
      <DeleteUndoToastCard
        itemName={itemName}
        itemType={itemType}
        durationSeconds={durationSeconds}
        onUndo={() => {
          isUndone = true;
          toast.dismiss(t);
          onUndo();
          toast.success(`Restored "${itemName}"`, { duration: 2500 });
        }}
        onClose={() => {
          toast.dismiss(t);
          executeCommit();
        }}
      />
    ),
    {
      duration: durationSeconds * 1000,
      onAutoClose: () => {
        executeCommit();
      },
      onDismiss: () => {
        executeCommit();
      },
    }
  );

  return toastId;
}
