/**
 * A phone's camera as the barcode scanner, for a form that already has its own
 * search box (the Christmas and hamper order form).
 *
 * <x-shop.scan-input> is the scanner for screens that are *about* scanning: it
 * keeps its own field focused and catches every keystroke on the page. A form
 * with a dozen other inputs cannot have that, so this is only the camera half:
 * a button opens it, and each code read is handed to the caller's
 * `onScan(code)`, which returns a promise. The decoder is frozen on the frame
 * it read while that runs and for a moment after, so the item still under the
 * lens is not read twice.
 *
 * Composed with mix(). The page needs an element with `:id="cameraId"` inside
 * a `.shop-scan__camera`, shown while `cameraOpen`.
 */
const SAME_CODE_MS = 2500;
const RESUME_MS = 900;

export default () => ({
    cameraOpen: false,
    cameraPaused: false,
    cameraError: null,
    cameraId: 'shop-camera-' + Math.random().toString(36).slice(2),
    lastScan: null,
    lastScanAt: 0,
    scanBusy: false,

    /** Overridden by the form: what a scanned code means. */
    async onScan() {},

    async toggleCamera() {
        const scanner = await import('../barcode-scanner');

        if (this.cameraOpen) {
            try {
                await scanner.stopScanner();
            } catch (e) { /* nothing to stop */ }

            this.cameraOpen = false;
            this.cameraPaused = false;

            return;
        }

        this.cameraError = null;
        this.cameraOpen = true;

        try {
            // The mount must be on screen and sized before the library measures it.
            await this.$nextTick();
            await scanner.startScanner(this.cameraId, (text) => this.cameraRead(text), () => {});
        } catch (e) {
            console.error('Camera scan: camera failed', e);
            this.cameraOpen = false;
            this.cameraError = this.cameraFailureText(e);
        }
    },

    cameraFailureText(e) {
        if (! window.isSecureContext) {
            return 'Scanning with the camera needs HTTPS.';
        }

        switch (e?.name) {
            case 'NotAllowedError': return 'Camera permission was refused.';
            case 'NotFoundError': return 'No camera found.';
            case 'NotReadableError': return 'The camera is in use by another app.';
        }

        return 'The camera could not start: ' + (e?.message ?? String(e));
    },

    /** GS1 identifiers stripped, and an embedded GTIN-14 preferred, as the scan field does. */
    parseBarcode(raw) {
        let text = String(raw ?? '').trim();

        [']C1', ']d2', ']e0'].forEach((prefix) => {
            if (text.startsWith(prefix)) {
                text = text.substring(3);
            }
        });

        text = text.replace(/\x1D/g, '|');

        const gtin14 = text.match(/(?:^|\|)01(\d{14})/);

        return gtin14 ? gtin14[1] : text;
    },

    async cameraRead(text) {
        const now = Date.now();

        // The camera fires many times while a barcode is in frame.
        if (this.scanBusy || (text === this.lastScan && now - this.lastScanAt < SAME_CODE_MS)) {
            return;
        }

        this.lastScan = text;
        this.lastScanAt = now;
        this.scanBusy = true;

        const scanner = await import('../barcode-scanner');
        this.cameraPaused = scanner.pauseScanner();
        this.beep();

        try {
            await this.onScan(this.parseBarcode(text));
        } finally {
            setTimeout(() => {
                // Measured from now, so the same item is not read straight back in.
                this.lastScanAt = Date.now();
                scanner.resumeScanner();
                this.cameraPaused = false;
                this.scanBusy = false;
            }, RESUME_MS);
        }
    },

    beep() {
        try {
            const ctx = new (window.AudioContext || window.webkitAudioContext)();
            const osc = ctx.createOscillator();
            osc.type = 'square';
            osc.frequency.value = 1000;
            osc.connect(ctx.destination);
            osc.start();
            osc.stop(ctx.currentTime + 0.1);
        } catch (e) { /* no audio on this device */ }

        navigator.vibrate?.(100);
    },
});
