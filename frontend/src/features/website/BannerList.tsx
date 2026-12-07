import { useRef, useState } from 'react';
import { ChevronLeft, ChevronRight, ImagePlus, Loader2, X } from 'lucide-react';
import { Button } from '../../components/ui/button';
import { MAX_BANNERS, type WebsiteBanner } from '../../api/website.api';

const ALLOWED_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
const MAX_BYTES = 2 * 1024 * 1024;

export interface BannerListProps {
  banners: WebsiteBanner[];
  onUpload: (file: File) => Promise<void>;
  onRemove: (id: string) => void;
  onMove: (from: number, to: number) => void;
  max?: number;
}

/** Up to five slider banners: upload, remove, and reorder by dragging or with the move buttons. */
export function BannerList({ banners, onUpload, onRemove, onMove, max = MAX_BANNERS }: BannerListProps) {
  const inputRef = useRef<HTMLInputElement>(null);
  const [error, setError] = useState<string | null>(null);
  const [uploading, setUploading] = useState(false);
  const [dragFrom, setDragFrom] = useState<number | null>(null);
  const full = banners.length >= max;

  const choose = async (file: File | undefined) => {
    if (!file) return;
    setError(null);
    if (!ALLOWED_TYPES.includes(file.type)) {
      setError('Only JPG, PNG or WebP images can be used.');
      return;
    }
    if (file.size > MAX_BYTES) {
      setError('That image is larger than 2 MB. Please choose a smaller one.');
      return;
    }
    setUploading(true);
    try {
      await onUpload(file);
    } catch (e) {
      setError(e instanceof Error ? e.message : 'The banner could not be uploaded. Please try again.');
    } finally {
      setUploading(false);
      if (inputRef.current) inputRef.current.value = '';
    }
  };

  return (
    <div>
      <div className="flex flex-wrap gap-3">
        {banners.map((banner, index) => (
          <div
            className="w-44 rounded-lg border border-line bg-counter p-1.5"
            draggable
            key={banner.id}
            onDragOver={(event) => event.preventDefault()}
            onDragStart={() => setDragFrom(index)}
            onDrop={() => {
              if (dragFrom !== null && dragFrom !== index) onMove(dragFrom, index);
              setDragFrom(null);
            }}
          >
            <img alt={`Banner ${index + 1}`} className="aspect-[2/1] w-full rounded-md object-cover" draggable={false} src={banner.url} />
            <div className="mt-1.5 flex items-center justify-between">
              <div className="flex gap-1">
                <Button
                  aria-label={`Move banner ${index + 1} earlier`}
                  disabled={index === 0}
                  onClick={() => onMove(index, index - 1)}
                  size="icon"
                  type="button"
                  variant="ghost"
                >
                  <ChevronLeft aria-hidden="true" className="size-4" />
                </Button>
                <Button
                  aria-label={`Move banner ${index + 1} later`}
                  disabled={index === banners.length - 1}
                  onClick={() => onMove(index, index + 1)}
                  size="icon"
                  type="button"
                  variant="ghost"
                >
                  <ChevronRight aria-hidden="true" className="size-4" />
                </Button>
              </div>
              <Button aria-label={`Remove banner ${index + 1}`} onClick={() => onRemove(banner.id)} size="icon" type="button" variant="ghost">
                <X aria-hidden="true" className="size-4" />
              </Button>
            </div>
          </div>
        ))}
        <button
          className="flex aspect-[2/1] w-44 flex-col items-center justify-center gap-1 rounded-lg border border-dashed border-line-strong text-sm text-ink-muted hover:bg-counter disabled:cursor-not-allowed disabled:opacity-50"
          disabled={full || uploading}
          onClick={() => inputRef.current?.click()}
          type="button"
        >
          {uploading ? <Loader2 aria-hidden="true" className="size-5 animate-spin" /> : <ImagePlus aria-hidden="true" className="size-5" />}
          {uploading ? 'Uploading…' : 'Add banner'}
        </button>
      </div>
      <input
        accept="image/jpeg,image/png,image/webp"
        aria-label="Upload banner"
        className="sr-only"
        disabled={full || uploading}
        onChange={(event) => void choose(event.target.files?.[0])}
        ref={inputRef}
        type="file"
      />
      <p className="mt-2 text-xs text-ink-muted">
        {banners.length}/{max}
      </p>
      <p className="text-xs text-ink-muted">Best size 1200 × 600 px (2:1), up to 2 MB. Other shapes are cropped to fit. They change every 5 seconds.</p>
      {banners.length === 0 ? <p className="mt-1 text-xs text-ink-muted">With no banners, your menu shows your existing cover picture, or a plain default one.</p> : null}
      {error ? (
        <p className="mt-2 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger" role="alert">
          {error}
        </p>
      ) : null}
    </div>
  );
}
