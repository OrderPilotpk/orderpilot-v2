/**
 * Pictures are made smaller in the browser before upload: the model reads at most about 1568 px on the long edge (≈1.15 MP), so
 * anything larger only costs upload time. Every picture is re-encoded as JPEG; transparency becomes white.
 */
export const MAX_EDGE_PX = 1568;
export const MAX_PIXELS = 1_150_000;
export const JPEG_QUALITY = 0.85;
export const ACCEPTED_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
/** Originals larger than this are refused before decoding (a phone photo is a few MB). */
export const MAX_SOURCE_BYTES = 25 * 1024 * 1024;

export function targetSize(width: number, height: number): { width: number; height: number } {
  const byEdge = MAX_EDGE_PX / Math.max(width, height);
  const byPixels = Math.sqrt(MAX_PIXELS / Math.max(1, width * height));
  const scale = Math.min(1, byEdge, byPixels);
  return { width: Math.max(1, Math.floor(width * scale)), height: Math.max(1, Math.floor(height * scale)) };
}

type Drawable = { width: number; height: number; source: CanvasImageSource; release: () => void };

async function decode(file: File): Promise<Drawable> {
  if (typeof createImageBitmap === 'function') {
    const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' } as ImageBitmapOptions);
    return { width: bitmap.width, height: bitmap.height, source: bitmap, release: () => bitmap.close?.() };
  }
  const url = URL.createObjectURL(file);
  try {
    const img = await new Promise<HTMLImageElement>((resolve, reject) => {
      const el = new Image();
      el.onload = () => resolve(el);
      el.onerror = () => reject(new Error('decode'));
      el.src = url;
    });
    return { width: img.naturalWidth, height: img.naturalHeight, source: img, release: () => undefined };
  } finally {
    URL.revokeObjectURL(url);
  }
}

export async function downscaleImage(file: File): Promise<File> {
  if (!ACCEPTED_TYPES.includes(file.type)) throw new Error('Only JPG, PNG and WebP pictures can be read.');
  if (file.size > MAX_SOURCE_BYTES) throw new Error('This picture is too large. Use a photo under 25 MB.');

  let image: Drawable;
  try {
    image = await decode(file);
  } catch {
    throw new Error('This picture could not be opened. Try another photo.');
  }
  try {
    const { width, height } = targetSize(image.width, image.height);
    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    const ctx = canvas.getContext('2d');
    if (!ctx) throw new Error('This picture could not be prepared.');
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, width, height);
    ctx.drawImage(image.source, 0, 0, width, height);
    const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/jpeg', JPEG_QUALITY));
    if (!blob) throw new Error('This picture could not be prepared.');
    const base = file.name.replace(/\.[^.]+$/, '') || 'menu';
    return new File([blob], `${base}.jpg`, { type: 'image/jpeg' });
  } finally {
    image.release();
  }
}
