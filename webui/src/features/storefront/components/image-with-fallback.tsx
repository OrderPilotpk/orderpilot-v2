import { useState, type ImgHTMLAttributes } from "react"
import { ImageOffIcon, UtensilsCrossedIcon } from "lucide-react"

import { cn } from "@/lib/utils"

type ImageWithFallbackProps = Omit<ImgHTMLAttributes<HTMLImageElement>, "src"> & {
  src?: string | null
  fallbackLabel?: string
  fallbackVariant?: "product" | "restaurant"
  wrapperClassName?: string
}

export function ImageWithFallback({
  alt,
  className,
  fallbackLabel,
  fallbackVariant = "product",
  onError,
  src,
  wrapperClassName,
  ...props
}: ImageWithFallbackProps) {
  const [failed, setFailed] = useState(false)
  const showFallback = !src || failed
  const Icon = fallbackVariant === "restaurant" ? ImageOffIcon : UtensilsCrossedIcon

  if (showFallback) {
    return (
      <div
        aria-label={fallbackLabel || alt || "Image unavailable"}
        className={cn(
          "flex items-center justify-center bg-emerald-50 text-emerald-700",
          wrapperClassName,
          className,
        )}
        role="img"
      >
        <Icon aria-hidden="true" className="size-1/3 min-h-5 min-w-5" />
      </div>
    )
  }

  return (
    <img
      alt={alt}
      className={className}
      onError={(event) => {
        setFailed(true)
        onError?.(event)
      }}
      src={src}
      {...props}
    />
  )
}
