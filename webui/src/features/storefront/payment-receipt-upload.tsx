import { useEffect, useMemo, useRef, useState, type DragEvent } from "react"
import { FileTextIcon, LoaderCircleIcon, UploadCloudIcon, XIcon } from "lucide-react"

import { Button } from "@/components/ui/button"
import { formatFileSize, receiptFileError } from "@/lib/paymentMethods"
import { cn } from "@/lib/utils"

/**
 * Choose or drop a payment screenshot, see what was picked, and send it. The file is checked here (type and 5 MB) before
 * anything is sent; an error from the server is shown in its own words.
 */
export function PaymentReceiptUpload({ onUpload, chooseLabel = "Choose screenshot" }: { onUpload: (file: File) => Promise<void>; chooseLabel?: string }) {
  const inputRef = useRef<HTMLInputElement>(null)
  const [file, setFile] = useState<File | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [dragging, setDragging] = useState(false)
  const [uploading, setUploading] = useState(false)

  const previewUrl = useMemo(() => (file && file.type.startsWith("image/") && typeof URL.createObjectURL === "function" ? URL.createObjectURL(file) : null), [file])
  useEffect(() => {
    if (!previewUrl) return
    return () => URL.revokeObjectURL?.(previewUrl)
  }, [previewUrl])

  function pick(next?: File) {
    if (!next || uploading) return
    const problem = receiptFileError(next)
    if (problem) {
      setError(problem)
      return
    }
    setError(null)
    setFile(next)
  }

  function onDrop(event: DragEvent<HTMLDivElement>) {
    event.preventDefault()
    setDragging(false)
    pick(event.dataTransfer.files[0])
  }

  async function send() {
    if (!file || uploading) return
    setUploading(true)
    setError(null)
    try {
      await onUpload(file)
      setFile(null)
    } catch (err) {
      setError(err instanceof Error && err.message ? err.message : "We could not send your screenshot. Try again.")
    } finally {
      setUploading(false)
    }
  }

  return (
    <div>
      <div
        className={cn(
          "flex flex-col items-center justify-center gap-3 rounded-control border-2 border-dashed bg-paper p-4 text-center transition-colors",
          dragging ? "border-accent bg-accent-soft" : "border-line-strong",
          error && "border-danger",
        )}
        data-testid="receipt-dropzone"
        onDragEnter={(event) => {
          event.preventDefault()
          setDragging(true)
        }}
        onDragLeave={() => setDragging(false)}
        onDragOver={(event) => event.preventDefault()}
        onDrop={onDrop}
      >
        {file ? (
          <>
            {previewUrl ? <img alt="Preview of your screenshot" className="max-h-40 max-w-full rounded-control border border-line object-contain" src={previewUrl} /> : <FileTextIcon aria-hidden="true" className="size-8 text-accent" />}
            <div className="min-w-0 max-w-full">
              <p className="truncate text-sm font-semibold" data-testid="receipt-file-name">
                {file.name}
              </p>
              <p className="text-sm tabular-nums text-ink-muted">{formatFileSize(file.size)}</p>
            </div>
            <div className="flex w-full flex-wrap justify-center gap-2">
              <Button disabled={uploading} onClick={() => void send()} type="button">
                {uploading ? <LoaderCircleIcon aria-hidden="true" className="size-4 animate-spin" /> : <UploadCloudIcon aria-hidden="true" className="size-4" />}
                {uploading ? "Uploading..." : "Upload"}
              </Button>
              <Button disabled={uploading} onClick={() => { setFile(null); setError(null) }} type="button" variant="secondary">
                <XIcon aria-hidden="true" className="size-4" />
                Remove
              </Button>
            </div>
          </>
        ) : (
          <>
            <UploadCloudIcon aria-hidden="true" className="size-8 text-accent" />
            <p className="text-sm text-ink-muted">Drag and drop your screenshot here, or choose it from your phone.</p>
            <Button onClick={() => inputRef.current?.click()} type="button">
              {chooseLabel}
            </Button>
            <p className="text-sm text-ink-muted">JPG, PNG, WebP or PDF, up to 5 MB</p>
          </>
        )}
        <input
          accept="image/jpeg,image/png,image/webp,application/pdf"
          aria-label="Payment screenshot file"
          className="sr-only"
          onChange={(event) => {
            pick(event.target.files?.[0])
            event.target.value = ""
          }}
          ref={inputRef}
          tabIndex={-1}
          type="file"
        />
      </div>
      {error ? (
        <p className="mt-2 text-sm font-medium text-danger" role="alert">
          {error}
        </p>
      ) : null}
    </div>
  )
}
