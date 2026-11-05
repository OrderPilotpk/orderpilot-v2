/** What the Menu form accepts as a dish picture. */
export const MENU_IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
export const MENU_IMAGE_MAX_SOURCE_BYTES = 15 * 1024 * 1024;
export const MENU_IMAGE_MAX_SIDE = 900;
export const MENU_IMAGE_SERVER_LIMIT_BYTES = 5 * 1024 * 1024;

export class MenuImageError extends Error {}

/** The size a picture is shrunk to: its longer side becomes at most `max`, the shape is kept. */
export function fitWithin(width: number, height: number, max = MENU_IMAGE_MAX_SIDE): { width: number; height: number } {
  const longest = Math.max(width, height);
  if (longest <= max) return { width, height };
  const scale = max / longest;
  return { width: Math.round(width * scale), height: Math.round(height * scale) };
}

function loadImage(file: File): Promise<HTMLImageElement> {
  return new Promise((resolve, reject) => {
    const url = URL.createObjectURL(file);
    const img = new Image();
    img.onload = () => {
      URL.revokeObjectURL(url);
      resolve(img);
    };
    img.onerror = () => {
      URL.revokeObjectURL(url);
      reject(new MenuImageError('This file could not be read as a picture.'));
    };
    img.src = url;
  });
}

/**
 * Checks the picture and shrinks it before upload (longer side 900 px, JPEG), so the menu and the customer web menu
 * stay fast. A phone photo of 4 MB becomes about 100 KB.
 */
export async function prepareMenuImage(file: File): Promise<File> {
  if (!MENU_IMAGE_TYPES.includes(file.type)) {
    throw new MenuImageError('Please choose a JPG, PNG or WebP picture.');
  }
  if (file.size > MENU_IMAGE_MAX_SOURCE_BYTES) {
    throw new MenuImageError('This picture is too large (over 15 MB). Please choose a smaller one.');
  }

  let img: HTMLImageElement;
  try {
    img = await loadImage(file);
  } catch (error) {
    // The browser cannot decode it here; a small enough original can still be sent as it is.
    if (file.size <= MENU_IMAGE_SERVER_LIMIT_BYTES) return file;
    throw error;
  }

  const { width, height } = fitWithin(img.naturalWidth, img.naturalHeight);
  const canvas = document.createElement('canvas');
  canvas.width = width;
  canvas.height = height;
  const context = canvas.getContext('2d');
  if (!context) {
    if (file.size <= MENU_IMAGE_SERVER_LIMIT_BYTES) return file;
    throw new MenuImageError('This picture could not be prepared. Please choose a smaller one.');
  }
  // JPEG has no transparency: a transparent PNG would turn black.
  context.fillStyle = '#ffffff';
  context.fillRect(0, 0, width, height);
  context.drawImage(img, 0, 0, width, height);

  const blob: Blob | null = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.82));
  if (!blob) {
    if (file.size <= MENU_IMAGE_SERVER_LIMIT_BYTES) return file;
    throw new MenuImageError('This picture could not be prepared. Please choose a smaller one.');
  }

  const name = file.name.replace(/\.[^.]+$/, '') || 'dish';
  return new File([blob], `${name}.jpg`, { type: 'image/jpeg' });
}
