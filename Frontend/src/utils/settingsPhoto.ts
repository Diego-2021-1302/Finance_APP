const MAX_UPLOAD_BYTES = 4_800_000;
const MAX_IMAGE_DIMENSION = 2048;
const IMAGE_TYPES: Record<string, string> = {
  jpg: 'image/jpeg',
  jpeg: 'image/jpeg',
  png: 'image/png',
  webp: 'image/webp',
};

function fileExtension(name: string): string {
  return name.split('.').pop()?.toLowerCase() ?? '';
}

function isHeicPhoto(file: File): boolean {
  return /image\/(heic|heif)/i.test(file.type) || /\.(heic|heif)$/i.test(file.name);
}

function loadImage(file: File): Promise<{ image: HTMLImageElement; objectUrl: string }> {
  return new Promise((resolve, reject) => {
    const objectUrl = URL.createObjectURL(file);
    const image = new Image();
    image.onload = () => resolve({ image, objectUrl });
    image.onerror = () => {
      URL.revokeObjectURL(objectUrl);
      reject(new Error('No pudimos leer la imagen. Prueba con otra foto.'));
    };
    image.src = objectUrl;
  });
}

function canvasBlob(canvas: HTMLCanvasElement, type: string, quality: number): Promise<Blob> {
  return new Promise((resolve, reject) => {
    canvas.toBlob((blob) => {
      if (blob) resolve(blob);
      else reject(new Error('No se pudo preparar la imagen en este dispositivo.'));
    }, type, quality);
  });
}

function makeFile(blob: Blob, originalName: string): File {
  const extension = blob.type === 'image/webp' ? 'webp' : blob.type === 'image/png' ? 'png' : 'jpg';
  const baseName = originalName.replace(/\.[^.]+$/, '') || 'foto';
  return new File([blob], `${baseName}.${extension}`, { type: blob.type, lastModified: Date.now() });
}

export async function normalizeSettingsPhoto(photo: File): Promise<File> {
  let source = photo;
  const heic = isHeicPhoto(photo);

  if (heic) {
    try {
      const { default: convertHeic } = await import('heic2any');
      const converted = await convertHeic({ blob: photo, toType: 'image/jpeg', quality: 0.88 });
      const jpeg = Array.isArray(converted) ? converted[0] : converted;
      source = makeFile(jpeg, photo.name);
    } catch {
      throw new Error('No se pudo convertir la foto HEIC. En iPhone, cambia Cámara > Formatos a “Más compatible” e inténtalo de nuevo.');
    }
  } else {
    const extension = fileExtension(photo.name);
    const imageType = IMAGE_TYPES[extension] ?? photo.type.toLowerCase();
    if (!Object.values(IMAGE_TYPES).includes(imageType)) {
      throw new Error('Selecciona una imagen JPG, PNG, WebP o HEIC.');
    }
    if (photo.type !== imageType) {
      source = new File([photo], photo.name, { type: imageType, lastModified: photo.lastModified });
    }
  }

  const { image, objectUrl } = await loadImage(source);
  try {
    const originalWidth = image.naturalWidth;
    const originalHeight = image.naturalHeight;
    if (!originalWidth || !originalHeight) {
      throw new Error('La imagen no tiene dimensiones válidas. Prueba con otra foto.');
    }

    const scale = Math.min(1, MAX_IMAGE_DIMENSION / originalWidth, MAX_IMAGE_DIMENSION / originalHeight);
    if (!heic && source.size <= MAX_UPLOAD_BYTES && scale === 1) return source;

    const preserveTransparency = source.type === 'image/png' || source.type === 'image/webp';
    const outputType = preserveTransparency ? 'image/webp' : 'image/jpeg';
    let outputScale = scale;
    let quality = 0.86;

    for (let attempt = 0; attempt < 8; attempt++) {
      const canvas = document.createElement('canvas');
      canvas.width = Math.max(1, Math.round(originalWidth * outputScale));
      canvas.height = Math.max(1, Math.round(originalHeight * outputScale));
      const context = canvas.getContext('2d');
      if (!context) throw new Error('No se pudo preparar la imagen en este dispositivo.');
      if (outputType === 'image/jpeg') {
        context.fillStyle = '#ffffff';
        context.fillRect(0, 0, canvas.width, canvas.height);
      }
      context.drawImage(image, 0, 0, canvas.width, canvas.height);

      const blob = await canvasBlob(canvas, outputType, quality);
      if (blob.size <= MAX_UPLOAD_BYTES && Object.values(IMAGE_TYPES).includes(blob.type)) {
        return makeFile(blob, photo.name);
      }

      outputScale *= 0.82;
      quality = Math.max(0.62, quality - 0.04);
    }

    throw new Error('La imagen sigue siendo demasiado pesada. Elige una foto más pequeña.');
  } finally {
    URL.revokeObjectURL(objectUrl);
  }
}