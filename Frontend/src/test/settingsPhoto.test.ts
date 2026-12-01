import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const heicConverter = vi.hoisted(() => vi.fn());

vi.mock('heic2any', () => ({ default: heicConverter }));

import { normalizeSettingsPhoto } from '../utils/settingsPhoto';

describe('settings photo normalization', () => {
  let canvas: HTMLCanvasElement;

  beforeEach(() => {
    vi.clearAllMocks();
    heicConverter.mockResolvedValue(new Blob(['converted-heic'], { type: 'image/jpeg' }));
    vi.stubGlobal('Image', class {
      naturalWidth = 4032;
      naturalHeight = 3024;
      onload: (() => void) | null = null;
      onerror: (() => void) | null = null;
      set src(_value: string) { this.onload?.(); }
    });
    canvas = {
      width: 0,
      height: 0,
      getContext: vi.fn(() => ({ fillStyle: '', fillRect: vi.fn(), drawImage: vi.fn() })),
      toBlob: vi.fn((callback: BlobCallback, type?: string) => callback(new Blob(['optimized'], { type: type ?? 'image/jpeg' }))),
    } as unknown as HTMLCanvasElement;
    vi.stubGlobal('document', { createElement: vi.fn(() => canvas) });
    vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:iphone-photo');
    vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => undefined);
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
  });

  it('converts an iPhone HEIC photo to a resized JPEG', async () => {
    const photo = new File(['heic-photo'], 'iphone-photo.HEIC', { type: 'image/heic' });

    const normalized = await normalizeSettingsPhoto(photo);

    expect(heicConverter).toHaveBeenCalledWith({ blob: photo, toType: 'image/jpeg', quality: 0.88 });
    expect(normalized.type).toBe('image/jpeg');
    expect(normalized.name).toBe('iphone-photo.jpg');
    expect(canvas.width).toBe(2048);
    expect(canvas.height).toBe(1536);
    expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:iphone-photo');
  });

  it('rejects files that are not supported images', async () => {
    const document = new File(['text'], 'notes.pdf', { type: 'application/pdf' });

    await expect(normalizeSettingsPhoto(document)).rejects.toThrow('Selecciona una imagen JPG, PNG, WebP o HEIC.');
  });
});