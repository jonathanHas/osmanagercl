/**
 * Shop > Coffee stock: note what is taken off the shelves for the coffee bar.
 *
 * Every write answers with the whole screen's state (products with their till
 * stock, today's entries), so the page never works a stock figure out itself.
 * URLs arrive as data-* attributes on the page root; `__ID__` in a URL is
 * replaced with the row's id. Adding a product (managers) uses the shared
 * product typeahead.
 */
import mix from './mix';
import productImages from './product-images.js';
import productTypeahead from './product-typeahead';

export default () => mix(productTypeahead(), productImages(), {
    products: [],
    log: [],
    totalToday: 0,
    loaded: false,
    loadError: '',
    busy: false,
    fix: null,
    fixValue: '',
    adding: false,
    toast: null,
    toastTimer: null,
    root: null,

    init() {
        // Kept, because $root inside a method called from an x-for row is not
        // reliably this element.
        this.root = this.$el;
        this.load();
    },

    get searchUrl() {
        return this.root.dataset.searchUrl;
    },

    get csrf() {
        return document.querySelector('meta[name="csrf-token"]')?.content ?? '';
    },

    /** The count typed in the sheet as a number, or null while it is not one. */
    get fixCount() {
        const text = String(this.fixValue).trim().replace(',', '.');

        if (! /^\d{1,4}(\.\d{1,3})?$/.test(text)) {
            return null;
        }

        return Number(text);
    },

    get fixNote() {
        if (! this.fix || this.fixCount === null) {
            return 'Type the number counted.';
        }

        const diff = Math.round((this.fixCount - this.fix.stock) * 1000) / 1000;

        if (diff === 0) {
            return 'Same as the till: saving records that it was counted.';
        }

        return diff > 0 ? `Adds ${this.fmt(diff)} to the till stock.` : `Takes ${this.fmt(-diff)} off the till stock.`;
    },

    fmt(n) {
        return String(Math.round(Number(n) * 1000) / 1000);
    },

    meta(p) {
        return p.stock < 0 ? 'Till stock is below zero: check the count' : p.counted;
    },

    async load() {
        const data = await this.send('GET', this.root.dataset.stateUrl);

        if (data) {
            this.loadError = '';
        } else {
            this.loadError = 'Could not load the coffee stock. Check the connection and reload.';
        }

        this.loaded = true;
    },

    async take(product, quantity) {
        const data = await this.send('POST', this.root.dataset.takeUrl, { product_id: product.id, quantity });

        if (data?.ok) {
            const now = this.products.find((p) => p.id === product.id);
            this.showToast('ok', `Took ${this.fmt(quantity)} ${product.name}` + (now ? `, till stock is now ${this.fmt(now.stock)}` : ''));
        }
    },

    /** A scan takes one of that product, if it is on the list. */
    async takeCode(code) {
        const data = await this.send('POST', this.root.dataset.takeUrl, { code, quantity: 1 }, true);

        if (data?.ok) {
            const product = this.products.find((p) => p.code === code);
            this.showToast('ok', product ? `Took 1 ${product.name}, till stock is now ${this.fmt(product.stock)}` : 'Taken');
            window.dispatchEvent(new CustomEvent('shop-scan-done'));
        } else {
            window.dispatchEvent(new CustomEvent('shop-scan-error', { detail: data?.message || 'Could not take that' }));
        }
    },

    async undo(row) {
        const data = await this.send('POST', this.root.dataset.undoUrl.replace('__ID__', row.id));

        if (data?.ok) {
            this.showToast('ok', `Put back ${this.fmt(row.quantity)} ${row.name}`);
        }
    },

    openFix(product) {
        this.fix = product;
        this.fixValue = this.fmt(Math.max(product.stock, 0));
        this.$nextTick(() => this.$refs.fixInput?.select());
    },

    closeFix() {
        this.fix = null;
    },

    stepFix(n) {
        this.fixValue = this.fmt(Math.max(0, (this.fixCount ?? 0) + n));
    },

    async saveFix() {
        if (! this.fix || this.fixCount === null) {
            return;
        }

        const name = this.fix.name;
        const count = this.fixCount;
        const data = await this.send('POST', this.root.dataset.countUrl, { product_id: this.fix.id, count });

        if (data?.ok) {
            this.fix = null;
            this.showToast('ok', `${name} set to ${this.fmt(count)}`);
        }
    },

    async removeFromList() {
        if (! this.fix) {
            return;
        }

        const name = this.fix.name;
        const data = await this.send('DELETE', this.root.dataset.removeUrl.replace('__ID__', encodeURIComponent(this.fix.id)));

        if (data?.ok) {
            this.fix = null;
            this.showToast('ok', `${name} taken off the coffee list`);
        }
    },

    openAdd() {
        this.adding = true;
        this.$nextTick(() => this.$refs.addSearch?.focus());
    },

    closeAdd() {
        this.adding = false;
        this.query = '';
        this.results = [];
    },

    /** The typeahead's hook: a picked product goes on the list. */
    async onPick(product) {
        const data = await this.send('POST', this.root.dataset.addUrl, { code: product.code });

        if (data?.ok) {
            this.showToast('ok', `${product.name} added to the coffee list`);
        }
    },

    /**
     * One request; the answer's state replaces the screen's. Returns the body
     * with `ok` set, or null when there was no usable answer. A refusal (422)
     * still carries the state, and its message is shown unless `quiet`.
     */
    async send(method, url, body = null, quiet = false) {
        this.busy = true;

        try {
            const response = await fetch(url, {
                method,
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': this.csrf,
                },
                credentials: 'same-origin',
                body: body ? JSON.stringify(body) : null,
            });

            if ([401, 419].includes(response.status)) {
                this.showToast('bad', 'You have been signed out. Reload the page to sign in.');

                return null;
            }

            const data = await response.json();
            data.ok = response.ok;

            if (Array.isArray(data.products)) {
                this.products = data.products;
                this.log = data.log ?? [];
                this.totalToday = data.total_today ?? 0;

                if (this.fix) {
                    this.fix = this.products.find((p) => p.id === this.fix.id) ?? null;
                }
            }

            if (! response.ok && ! quiet) {
                this.showToast('bad', data.message || 'Could not save');
            }

            return data;
        } catch (e) {
            if (! quiet) {
                this.showToast('bad', 'Could not reach the server');
            }

            return null;
        } finally {
            this.busy = false;
        }
    },

    showToast(tone, text) {
        this.toast = { tone, text };
        clearTimeout(this.toastTimer);
        this.toastTimer = setTimeout(() => { this.toast = null; }, 3500);
    },
});
