import type { ReactNode } from "react"
import { XIcon } from "lucide-react"

import { DishImage } from "@/components/dish-image"
import { Dialog, DialogContent, DialogFooter } from "@/components/ui/dialog"
import { Button } from "@/components/ui/button"
import { cn } from "@/lib/utils"

/** Classes for the black "Add ... to order" button pinned at the bottom of an item dialog. */
export const PINNED_BUTTON_CLASSES = "min-h-14 w-full rounded-surface bg-ink px-5 font-semibold text-paper hover:bg-ink/90 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent"

/** The note box and the quantity pill share these classes in both dialogs. */
export const NOTE_BOX_CLASSES =
  "mt-3 block min-h-32 w-full resize-y rounded-surface border border-transparent bg-counter p-4 text-base text-ink placeholder:text-ink-subtle focus:border-line-strong focus:bg-paper focus:outline-2 focus:outline-accent focus-visible:ring-2 focus-visible:ring-accent"

/** Radio and checkbox rows as tappable cards: a selected card gets a dark outline. */
export const CHOICE_CARD_CLASSES =
  "min-h-14 rounded-surface border-line bg-paper px-4 hover:bg-counter has-[:checked]:border-ink has-[:checked]:bg-paper has-[:checked]:ring-1 has-[:checked]:ring-ink has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-accent"

type ItemDialogFrameProps = {
  open: boolean
  onOpenChange?: (open: boolean) => void
  closeLabel: string
  photoUrl?: string | null
  photoAlt: string
  className?: string
  /** The right-hand column (on a phone, everything under the photo). */
  children: ReactNode
  /** Pinned at the bottom: a status line and the black button. */
  footer: ReactNode
}

/**
 * The shared shell of the dish and deal dialogs. A full-height sheet on a phone (photo on top, content scrolling, the black button
 * pinned at the bottom above the safe area) and a centred modal from 640px up (photo left, content right, button pinned at the bottom).
 */
export function ItemDialogFrame({ open, onOpenChange, closeLabel, photoUrl, photoAlt, className, children, footer }: ItemDialogFrameProps) {
  const hasPhoto = typeof photoUrl === "string" && photoUrl.trim() !== ""
  return (
    <Dialog onOpenChange={onOpenChange} open={open}>
      <DialogContent
        className={cn(
          "h-dvh max-h-dvh gap-0 rounded-t-none border-0 bg-paper p-0 sm:h-auto sm:max-h-[90svh] sm:rounded-surface",
          className,
        )}
        showCloseButton={false}
        size="xl"
      >
        <Button
          aria-label={closeLabel}
          className="absolute left-3 top-3 z-20 rounded-full bg-paper! text-ink shadow-raised hover:bg-counter! focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent sm:left-5 sm:top-5 sm:shadow-none"
          onClick={() => onOpenChange?.(false)}
          size="icon"
          type="button"
          variant="ghost"
        >
          <XIcon className="size-5" />
        </Button>

        <div className="min-h-0 flex-1 overflow-y-auto sm:grid sm:grid-cols-2 sm:items-start sm:gap-10 sm:px-8 sm:pb-8 sm:pt-20">
          <DishImage
            alt={photoAlt}
            className={cn(
              hasPhoto ? "aspect-4/3 w-full object-cover" : "hidden aspect-4/3 w-full",
              "sm:sticky sm:top-0 sm:flex sm:aspect-square sm:rounded-surface",
              hasPhoto && "sm:block",
            )}
            src={photoUrl}
          />
          <div className={cn("px-5 pb-8 pt-6 sm:p-0", !hasPhoto && "pt-20 sm:pt-0")}>{children}</div>
        </div>

        <DialogFooter className="flex-col items-stretch gap-2 border-line px-5 pt-4 sm:px-8">{footer}</DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
