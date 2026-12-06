/**
 * Product image framing modal.
 * Opens a fixed 900x900 frame with 5% guides; the picture is dragged and zoomed under it.
 * ProductImageFrame.open(file) resolves to a 900x900 JPEG File, or null if cancelled.
 * Uses the vendored Cropper.js v2 (cropper.min.js, MIT).
 */
const ProductImageFrame = {
    SIZE: 900,

    /** True when the file is already exactly 900x900 (no framing needed) */
    async isExactSize(file) {
        try {
            const bitmap = await createImageBitmap(file);
            const exact = bitmap.width === this.SIZE && bitmap.height === this.SIZE;
            bitmap.close();
            return exact;
        } catch (e) {
            return false; // Unreadable here: let the server give its own message
        }
    },

    open(file) {
        return new Promise((resolve) => {
            const C = window.Cropper.default;
            const stage = Math.max(240, Math.min(540, window.innerWidth - 72, window.innerHeight - 280));
            const url = URL.createObjectURL(file);
            let cropper = null;
            let result = null;

            const el = document.createElement('div');
            el.className = 'modal fade';
            el.tabIndex = -1;
            el.setAttribute('data-bs-backdrop', 'static');
            el.innerHTML = `
                <div class="modal-dialog modal-dialog-centered" style="max-width:${stage + 48}px">
                    <div class="modal-content">
                        <div class="modal-header"><h5 class="modal-title">Frame image</h5></div>
                        <div class="modal-body">
                            <div class="image-frame-stage" style="position:relative;width:${stage}px;height:${stage}px;margin:0 auto;background:#fff;border:1px solid #d9dee3;overflow:hidden">
                                <div class="image-frame-mount" style="width:${stage}px;height:${stage}px"></div>
                                <div style="position:absolute;inset:5%;border:1px dashed #0d6efd;box-shadow:0 0 0 1px rgba(255,255,255,.8);pointer-events:none"></div>
                                <div style="position:absolute;left:0;right:0;top:50%;height:0;border-top:1px solid rgba(13,110,253,.7);pointer-events:none"></div>
                                <div style="position:absolute;top:0;bottom:0;left:50%;width:0;border-left:1px solid rgba(13,110,253,.7);pointer-events:none"></div>
                            </div>
                            <div class="d-flex justify-content-center gap-2 mt-3">
                                <button type="button" class="btn btn-sm btn-outline-secondary" data-frame="out">Zoom out</button>
                                <button type="button" class="btn btn-sm btn-outline-secondary" data-frame="in">Zoom in</button>
                                <button type="button" class="btn btn-sm btn-outline-secondary" data-frame="fit">Fit</button>
                                <button type="button" class="btn btn-sm btn-outline-secondary" data-frame="fill">Fill</button>
                            </div>
                            <p class="text-muted small text-center mt-2 mb-0">Drag to move, scroll or pinch to zoom. Output is ${this.SIZE}x${this.SIZE}.</p>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-label-secondary" data-frame="cancel">Cancel</button>
                            <button type="button" class="btn btn-primary" data-frame="apply">Use this framing</button>
                        </div>
                    </div>
                </div>`;
            document.body.appendChild(el);
            const modal = new bootstrap.Modal(el);

            const img = new Image();
            img.alt = '';
            let loaded = false;
            let box = null;
            let shown = false;
            // Build the cropper once the picture has loaded AND the modal is visible, so the canvas has a real size to centre in
            const start = () => {
                if (!loaded || !shown || cropper) return;
                cropper = new C(img, {
                    container: el.querySelector('.image-frame-mount'),
                    template: `<cropper-canvas style="width:${stage}px;height:${stage}px" background="false">
                        <cropper-image rotatable="false" scalable translatable action="move"></cropper-image>
                        <cropper-selection aspect-ratio="1" action="move" x="0" y="0" width="${stage}" height="${stage}"></cropper-selection>
                    </cropper-canvas>`,
                });
                cropper.getCropperImage().$ready().then(() => setTimeout(() => this.fit(cropper.getCropperImage(), stage, box), 300));
            };
            img.onload = () => { loaded = true; box = this.contentBounds(img); start(); };
            img.onerror = () => {
                modal.hide();
                adminAlert('That image could not be read.');
            };
            el.addEventListener('shown.bs.modal', () => { shown = true; start(); });
            img.src = url;

            el.addEventListener('click', (e) => {
                const btn = e.target.closest('[data-frame]');
                if (!btn || !cropper) return;
                const image = cropper.getCropperImage();
                switch (btn.dataset.frame) {
                    case 'in': image.$scale(1.1); break;
                    case 'out': image.$scale(0.9); break;
                    case 'fit': this.fit(image, stage, box); break;
                    case 'fill': image.$resetTransform(); image.$center('cover'); break;
                    case 'cancel': modal.hide(); break;
                    case 'apply': this.finish(cropper, file, (f) => { result = f; modal.hide(); }); break;
                }
            });

            el.addEventListener('hidden.bs.modal', () => {
                if (cropper) cropper.destroy();
                URL.revokeObjectURL(url);
                el.remove();
                resolve(result);
            });

            modal.show();
        });
    },

    /**
     * Where the product is: the box around the picture's strong edges (the outline of the product), so it works on a
     * plain white background and on a soft grey studio gradient alike. Returns {x, y, w, h} in picture pixels, or the
     * whole picture when no clear product is found.
     */
    contentBounds(img) {
        const nw = img.naturalWidth;
        const nh = img.naturalHeight;
        const whole = { x: 0, y: 0, w: nw, h: nh };
        const k = Math.min(1, 300 / Math.max(nw, nh));
        const w = Math.max(3, Math.round(nw * k));
        const h = Math.max(3, Math.round(nh * k));
        const canvas = document.createElement('canvas');
        canvas.width = w;
        canvas.height = h;
        const ctx = canvas.getContext('2d', { willReadFrequently: true });
        ctx.fillStyle = '#fff'; // Transparent areas count as the white they will be exported on
        ctx.fillRect(0, 0, w, h);
        ctx.drawImage(img, 0, 0, w, h);
        let data;
        try {
            data = ctx.getImageData(0, 0, w, h).data;
        } catch (e) {
            return whole;
        }

        const grey = new Float32Array(w * h);
        for (let i = 0; i < w * h; i++) grey[i] = data[i * 4] * 0.3 + data[i * 4 + 1] * 0.59 + data[i * 4 + 2] * 0.11;

        // Edge strength: how sharply a pixel differs from its neighbours. A smooth gradient scores low, a product outline high.
        const rows = new Array(h).fill(0);
        const cols = new Array(w).fill(0);
        for (let y = 1; y < h - 1; y++) {
            for (let x = 1; x < w - 1; x++) {
                const i = y * w + x;
                const gx = grey[i + 1] - grey[i - 1];
                const gy = grey[i + w] - grey[i - w];
                if (Math.abs(gx) + Math.abs(gy) > 36) { rows[y]++; cols[x]++; }
            }
        }
        const minRow = Math.max(2, Math.round(w * 0.006));
        const minCol = Math.max(2, Math.round(h * 0.006));
        const first = (arr, min) => arr.findIndex((n) => n >= min);
        const last = (arr, min) => arr.length - 1 - [...arr].reverse().findIndex((n) => n >= min);
        const top = first(rows, minRow);
        const left = first(cols, minCol);
        if (top < 0 || left < 0) return whole;
        const bottom = last(rows, minRow);
        const right = last(cols, minCol);

        const box = { x: left / k, y: top / k, w: (right - left + 1) / k, h: (bottom - top + 1) / k };
        const tiny = box.w * box.h < nw * nh * 0.02; // A tiny box is noise, not a product
        const fullBleed = box.w >= nw * 0.9 && box.h >= nh * 0.9; // Product (or scene) runs to the edges: nothing to trim, keep the whole picture
        return tiny || fullBleed ? whole : box;
    },

    /** The product (or the whole picture when none is found) at 90% of the frame, i.e. filling the 5% guide box, centred */
    fit(image, frame, box) {
        const nw = image.$image.naturalWidth;
        const nh = image.$image.naturalHeight;
        const b = box || { x: 0, y: 0, w: nw, h: nh };
        const scale = 0.9 * frame / Math.max(b.w, b.h);
        const cx = b.x + b.w / 2;
        const cy = b.y + b.h / 2;
        image.$setTransform(scale, 0, 0, scale, (frame - nw) / 2 - (cx - nw / 2) * scale, (frame - nh) / 2 - (cy - nh / 2) * scale); // Scales about the picture's centre
    },

    /** Render the frame to a 900x900 JPEG (white behind any empty area) */
    async finish(cropper, file, done) {
        const size = this.SIZE;
        const canvas = await cropper.getCropperSelection().$toCanvas({
            width: size,
            height: size,
            beforeDraw(ctx) {
                ctx.fillStyle = '#fff';
                ctx.fillRect(0, 0, size, size);
            },
        });
        canvas.toBlob((blob) => {
            if (!blob) {
                adminAlert('Could not frame the image.');
                return;
            }
            const base = (file.name || 'image').replace(/\.[^.]+$/, '');
            done(new File([blob], base + '.jpg', { type: 'image/jpeg' }));
        }, 'image/jpeg', 0.92);
    },
};
