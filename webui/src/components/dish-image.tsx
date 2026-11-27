import { useState } from "react"
import { UtensilsCrossedIcon } from "lucide-react"

import { cn } from "@/lib/utils"

type DishImageProps = {
  src?: string | null
  alt: string
  className?: string
}

/**
 * Dish/deal thumbnail. Falls back to a neutral placeholder (same sizing classes)
 * when there is no picture or the picture fails to load, so we never show a
 * broken-image icon.
 */
export function DishImage({ src, alt, className }: DishImageProps) {
  // Remember which URL failed so a new src gets a fresh attempt.
  const [failedSrc, setFailedSrc] = useState<string | null>(null)
  const hasImage = typeof src === "string" && src.trim() !== "" && failedSrc !== src

  if (hasImage) {
    return (
      <img
        alt={alt}
        className={className}
        loading="lazy"
        onError={() => setFailedSrc(src)}
        src={src}
      />
    )
  }

  // A picture with no alt text is decoration (the dish name is right beside it): hide the placeholder instead of
  // announcing an unnamed image.
  const decorative = alt.trim() === ""

  return (
    <div
      aria-hidden={decorative ? true : undefined}
      aria-label={decorative ? undefined : alt}
      className={cn(
        "flex items-center justify-center bg-counter text-ink-subtle",
        className,
      )}
      role={decorative ? undefined : "img"}
    >
      <UtensilsCrossedIcon aria-hidden="true" className="size-1/3 max-h-10 min-h-4 max-w-10 min-w-4" />
    </div>
  )
}

type RestaurantLogoProps = {
  src?: string | null
  name: string
  className?: string
}

/** Restaurant logo; shows the first letter on green when there is no usable logo. */
export function RestaurantLogo({ src, name, className }: RestaurantLogoProps) {
  const [failedSrc, setFailedSrc] = useState<string | null>(null)
  const hasImage = typeof src === "string" && src.trim() !== "" && failedSrc !== src

  if (hasImage) {
    return (
      <img
        alt={name}
        className={className}
        onError={() => setFailedSrc(src)}
        src={src}
      />
    )
  }

  const initial = name.trim().charAt(0).toUpperCase() || "R"
  return (
    <div
      aria-label={name}
      className={cn(
        "flex items-center justify-center bg-accent font-bold text-on-accent",
        className,
      )}
      role="img"
    >
      <span aria-hidden="true" className="text-3xl">
        {initial}
      </span>
    </div>
  )
}
