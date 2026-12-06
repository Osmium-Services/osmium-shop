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
                cropper.getCropperImage().$ready().then(() => setTimeout(() => this.fit(cropper.getCropperImage(), stage), 300));
            };
            img.onload = () => { loaded = true; start(); };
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
                    case 'fit': this.fit(image, stage); break;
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

    /** Whole picture inside the 5% guide box, centred */
    fit(image, frame) {
        const w = image.$image.naturalWidth;
        const h = image.$image.naturalHeight;
        const scale = 0.9 * Math.min(frame / w, frame / h);
        image.$setTransform(scale, 0, 0, scale, (frame - w) / 2, (frame - h) / 2); // Scales about the picture's centre, so this centres it in the frame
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
