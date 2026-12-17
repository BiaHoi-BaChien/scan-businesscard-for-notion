const maxBytes = 4 * 1024 * 1024;
const formats = [
    { type: 'image/jpeg', extension: '.jpg', signature: [0xff, 0xd8, 0xff], exif: 'Exif\0\0' },
    { type: 'image/png', extension: '.png', signature: [0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a], exif: 'eXIf' },
];

// Use the same EXIF-aware source and quarter turns for the preview and the upload.
function drawPhoto(canvas, { image, turns }, scale) {
    const width = Math.max(1, Math.round(image.naturalWidth * scale));
    const height = Math.max(1, Math.round(image.naturalHeight * scale));
    canvas.width = turns % 2 ? height : width;
    canvas.height = turns % 2 ? width : height;

    const context = canvas.getContext('2d');
    context.translate(canvas.width / 2, canvas.height / 2);
    context.rotate(turns * Math.PI / 2);
    context.drawImage(image, -width / 2, -height / 2, width, height);
}

function hasExif(bytes, format) {
    // Leave unedited originals intact unless orientation could depend on metadata.
    const marker = new TextEncoder().encode(format.exif);
    for (let i = bytes.indexOf(marker[0]); i !== -1; i = bytes.indexOf(marker[0], i + 1)) {
        if (marker.every((byte, offset) => bytes[i + offset] === byte)) return true;
    }
    return false;
}

async function uploadPhoto(photo, signal) {
    const { source, image, turns } = photo;
    if (!turns && !photo.hasExif) return source;

    const canvas = document.createElement('canvas');
    // Limit the working canvas on phones, then shrink only if encoding exceeds 4 MB.
    let scale = Math.min(1, 4096 / Math.max(image.naturalWidth, image.naturalHeight));
    try {
        for (let attempt = 0; attempt < 4; attempt++) {
            if (signal.aborted) return null;
            drawPhoto(canvas, photo, scale);
            const blob = await new Promise(resolve => canvas.toBlob(resolve, source.type, 0.94));
            // An in-flight toBlob cannot be interrupted. Discard it before any resize or retry.
            if (signal.aborted) return null;
            if (!blob || blob.type !== source.type) throw new Error('Image encoding failed');
            if (blob.size <= maxBytes) return blob;
            scale *= 0.95 * Math.sqrt(maxBytes / blob.size);
        }
        throw new Error('Encoded photo exceeds the upload limit');
    } finally {
        canvas.width = canvas.height = 0;
    }
}

export default function cardUploader() {
    return {
        photos: { front: null, back: null },
        hasSelection() {
            return Boolean(this.photos.front || this.photos.back);
        },
        canAnalyze() {
            return this.hasSelection() && Object.values(this.photos).every(photo => !photo || photo.image);
        },
        openPicker(side, useCamera = false) {
            if (this.processing) return;
            const input = this.$refs[side + 'Input'];
            if (useCamera) input.setAttribute('capture', 'environment');
            else input.removeAttribute('capture');
            input.click();
        },
        async selectPhoto(side, file) {
            if (!file || this.processing) return;
            this.removePhoto(side);
            this.photos[side] = { name: file.name, turns: 0, image: null, error: '' };
            const photo = this.photos[side];
            if (file.size > maxBytes) {
                photo.error = '1枚につき4MB以内の画像を選択してください。';
                return;
            }

            let url;
            try {
                const bytes = new Uint8Array(await file.arrayBuffer());
                if (this.photos[side] !== photo) return;
                // File.type and the extension can both be wrong. Match the server's extension allowlist separately.
                const format = formats.find(({ signature }) => signature.every((byte, i) => bytes[i] === byte));
                if (!format || !/\.(jpe?g|png)$/i.test(file.name)) {
                    photo.error = 'JPGまたはPNGの画像を選択してください。';
                    return;
                }
                photo.source = new Blob([bytes], { type: format.type });
                photo.uploadName = file.name.replace(/\.[^.]+$/, format.extension);
                photo.hasExif = hasExif(bytes, format);

                const image = new Image();
                url = URL.createObjectURL(photo.source);
                image.src = url;
                await image.decode();
                // A second selection or a clear may have overtaken this decode.
                if (this.photos[side] !== photo) return;
                photo.image = image;
                this.drawPreview(side);
                if (this.isMobile) {
                    await this.$nextTick();
                    requestAnimationFrame(() => {
                        if (this.photos[side] === photo) {
                            this.$refs[side + 'Preview'].parentElement.scrollIntoView({ block: 'nearest' });
                        }
                    });
                }
            } catch {
                photo.image = null;
                photo.error = '画像を読み込めませんでした。別の画像を選択してください。';
            } finally {
                if (url) URL.revokeObjectURL(url);
            }
        },
        drawPreview(side) {
            const photo = this.photos[side];
            const { naturalWidth, naturalHeight } = photo.image;
            drawPhoto(this.$refs[side + 'Preview'], photo, Math.min(1, 1024 / Math.max(naturalWidth, naturalHeight)));
        },
        rotatePhoto(side, direction) {
            const photo = this.photos[side];
            if (!photo?.image || this.processing) return;
            photo.turns = (photo.turns + direction + 4) % 4;
            this.drawPreview(side);
        },
        removePhoto(side) {
            this.photos[side] = null;
            this.$refs[side + 'Input'].value = '';
            const canvas = this.$refs[side + 'Preview'];
            canvas.width = canvas.height = 0;
        },
        clearForm() {
            this.removePhoto('front');
            this.removePhoto('back');
        },
        async appendPhotos(formData, signal) {
            for (const [side, photo] of Object.entries(this.photos)) {
                formData.delete(side);
                if (!photo) continue;
                try {
                    const blob = await uploadPhoto(photo, signal);
                    if (!blob || signal.aborted) return false;
                    formData.set(side, blob, photo.uploadName);
                } catch {
                    if (!signal.aborted) alert('画像の変換に失敗しました。画像を小さくしてから再度お試しください。');
                    return false;
                }
            }
            return true;
        },
    };
}
