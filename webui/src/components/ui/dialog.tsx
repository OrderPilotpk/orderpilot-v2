import * as DialogPrimitive from "@radix-ui/react-dialog"
import { XIcon } from "lucide-react"
import type { HTMLAttributes } from "react"

import { Button } from "@/components/ui/button"
import { cn } from "@/lib/utils"

const Dialog = DialogPrimitive.Root
const DialogTitle = DialogPrimitive.Title
const DialogDescription = DialogPrimitive.Description

type DialogSize = "md" | "lg" | "xl"

const sizeClasses: Record<DialogSize, string> = {
  md: "sm:max-w-lg",
  lg: "sm:max-w-[620px]",
  xl: "sm:max-w-[960px]",
}

/**
 * A bottom sheet on phones (anchored to the bottom edge, so the thumb reaches the actions) and a centred dialog from the
 * `sm` breakpoint up. Put the scrolling content in a `min-h-0 flex-1 overflow-y-auto` child and the actions in <DialogFooter>,
 * which stays visible.
 */
function DialogContent({
  className,
  children,
  showCloseButton = true,
  size = "md",
  ...props
}: DialogPrimitive.DialogContentProps & {
  showCloseButton?: boolean
  size?: DialogSize
}) {
  return (
    <DialogPrimitive.Portal>
      <DialogPrimitive.Overlay className="animate-overlay-in fixed inset-0 z-50 bg-ink/50" />
      <DialogPrimitive.Content
        className={cn(
          "animate-sheet-in fixed inset-x-0 bottom-0 z-50 flex max-h-[92svh] w-full flex-col overflow-hidden rounded-t-surface border border-line bg-paper shadow-raised outline-none sm:inset-x-auto sm:bottom-auto sm:left-1/2 sm:top-1/2 sm:w-[calc(100%-2rem)] sm:-translate-x-1/2 sm:-translate-y-1/2 sm:rounded-surface",
          sizeClasses[size],
          className,
        )}
        {...props}
      >
        {children}
        {showCloseButton ? (
          <DialogPrimitive.Close asChild>
            <Button aria-label="Close dialog" className="absolute right-1 top-1 z-20" size="icon" variant="ghost">
              <XIcon className="size-5" />
            </Button>
          </DialogPrimitive.Close>
        ) : null}
      </DialogPrimitive.Content>
    </DialogPrimitive.Portal>
  )
}

/** The actions row of a dialog. Stays at the bottom while the content above it scrolls; clears the phone's home indicator. */
function DialogFooter({ className, ...props }: HTMLAttributes<HTMLDivElement>) {
  return (
    <div
      className={cn("flex shrink-0 items-center gap-3 border-t border-line bg-paper p-4 pb-[max(1rem,env(safe-area-inset-bottom))]", className)}
      {...props}
    />
  )
}

export { Dialog, DialogContent, DialogDescription, DialogFooter, DialogTitle }
