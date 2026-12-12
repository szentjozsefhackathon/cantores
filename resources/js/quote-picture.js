import { onAlpineInit } from './alpine-init.js';

/**
 * Choosing the picture a quote is set on.
 *
 * The photo is made ready here rather than on the server. A phone's is several
 * thousand pixels wide and lying on its side with a note saying which way is up;
 * the browser reads that note, and a picture brought down to what a projector
 * can show uploads in a moment instead of a minute.
 */

/** A projector shows no more than this along its longer side. */
const MAX_SIDE = 1920;

/** Kept under what a stock PHP accepts as one upload. */
const MAX_BYTES = 1_800_000;

const QUALITIES = [0.88, 0.8, 0.7, 0.55];

/** The size a picture is brought down to; one that is small enough is left so. */
export function shrunkSize({ width, height }, maxSide = MAX_SIDE) {
    const scale = Math.min(1, maxSide / Math.max(width, height));

    return { width: Math.max(1, Math.round(width * scale)), height: Math.max(1, Math.round(height * scale)) };
}

async function preparedPicture(file) {
    const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
    const { width, height } = shrunkSize(bitmap);
    const canvas = document.createElement('canvas');

    canvas.width = width;
    canvas.height = height;

    const context = canvas.getContext('2d');

    context.fillStyle = '#ffffff';
    context.fillRect(0, 0, width, height);
    context.imageSmoothingQuality = 'high';
    context.drawImage(bitmap, 0, 0, width, height);
    bitmap.close();

    let blob = null;

    for (const quality of QUALITIES) {
        blob = await new Promise((resolve) => { canvas.toBlob(resolve, 'image/jpeg', quality); });

        if (blob && blob.size <= MAX_BYTES) { break; }
    }

    if (!blob) { throw new Error('the picture could not be encoded'); }

    return new File([blob], 'picture.jpg', { type: 'image/jpeg' });
}

onAlpineInit(() => {
    Alpine.data('quotePicture', () => ({
        uploading: false,
        failed: false,
        dropping: false,

        async choose(file) {
            if (!file || this.uploading) { return; }

            this.uploading = true;
            this.failed = false;

            try {
                const ready = await preparedPicture(file);

                await new Promise((resolve, reject) => {
                    this.$wire.upload('picture', ready, resolve, () => reject(new Error('the upload failed')));
                });
            } catch (e) {
                console.error('[quote] could not upload a picture', e);
                this.failed = true;
            } finally {
                this.uploading = false;
            }
        },
    }));
});
