/**
 * Shop mode find product page.
 *
 * Read-only: it calls the canonical product search endpoint
 * (`api.products.search`, whose URL arrives as a data-* attribute on the page
 * root so no Blade leaks into this file) and shows price and stock. Nothing
 * here creates, edits, adjusts or prints; the API's edit link is ignored.
 *
 * Search runs as the user types, debounced, with a minimum query length. Every
 * request carries a sequence number so a slow earlier response can never
 * overwrite a newer one; this mirrors the office component's request counter.
 */
import mix from './mix.js';
import productImages from './product-images.js';
import productPeek from './product-peek.js';

const DEBOUNCE_MS = 300;
const MIN_CHARS = 2;
const PER_PAGE = 20;

export default () => {
    // Built per component, not at module scope, so each screen gets its own
    // `failed` map.
    const base = productImages();

    // The hover panel (peek, peekAt, unpeek, canHover, …) is the shared part.
    return mix(base, productPeek(), {
        q: '',
        stocked: true,
        results: [],
        meta: null,
        page: 1,
        loading: false,
        selected: null,
        error: null,
        enlarged: false,
        seq: 0,
        timer: null,

        init() {
            this.$refs.input?.focus();
            this.watchPeekScroll();
        },

        /**
         * Alpine calls this when the component's element leaves the DOM. This screen
         * lives as long as the page, but a window listener that cannot be removed is
         * a leak waiting for the next module to copy it.
         */
        destroy() {
            this.unwatchPeekScroll();
        },

        get searchUrl() {
            return this.$root.dataset.searchUrl;
        },

        get hasMore() {
            return !! this.meta && this.meta.page < this.meta.last_page;
        },

        get correctedQuery() {
            return this.meta?.corrected_query ?? null;
        },

        /**
         * A scanned barcode is simply a long digit token; a single hit for one is
         * almost certainly the product the user is holding, so it opens itself.
         */
        get isBarcodeQuery() {
            return /^\d{8,}$/.test(this.q.trim());
        },

        onInput() {
            clearTimeout(this.timer);

            if (this.q.trim().length < MIN_CHARS) {
                this.results = [];
                this.meta = null;
                this.selected = null;

                return;
            }

            this.timer = setTimeout(() => this.search(), DEBOUNCE_MS);
        },

        onEnter() {
            clearTimeout(this.timer);

            if (this.q.trim().length < MIN_CHARS) {
                return;
            }

            this.search({ autoSelect: true });
        },

        setStocked(value) {
            this.stocked = value;

            if (this.q.trim().length >= MIN_CHARS) {
                this.search();
            }
        },

        async search({ append = false, autoSelect = false } = {}) {
            const mine = ++this.seq;

            this.loading = true;
            this.page = append ? this.page + 1 : 1;

            if (! append) {
                this.failed = {};
                this.unpeek();
            }

            const params = new URLSearchParams({
                q: this.q.trim(),
                stocked: this.stocked ? 1 : 0,
                page: this.page,
                per_page: PER_PAGE,
                with_incoming: 1,
            });

            try {
                const response = await fetch(`${this.searchUrl}?${params}`, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                });

                const data = await response.json();

                // A newer search has started; this answer is stale.
                if (mine !== this.seq) {
                    return;
                }

                this.results = append ? [...this.results, ...data.data] : data.data;
                this.meta = data.meta;
                this.error = null;

                if (! append) {
                    this.selected = null;

                    if (autoSelect && this.isBarcodeQuery && this.results.length === 1) {
                        this.select(this.results[0]);
                    }
                }
            } catch (e) {
                if (mine !== this.seq) {
                    return;
                }

                this.results = [];
                this.meta = null;
                this.error = 'Search failed';
            } finally {
                if (mine === this.seq) {
                    this.loading = false;
                }
            }
        },

        more() {
            this.search({ append: true });
        },

        select(p) {
            // A new product always opens small, whatever the last one was showing.
            this.enlarged = false;
            this.unpeek();
            this.selected = p;
            // The card renders above the list, so a nearest-edge nudge is enough.
            this.$nextTick(() => this.$refs.card?.scrollIntoView({ block: 'nearest' }));
        },

        close() {
            this.enlarged = false;
            this.unpeek();
            this.selected = null;
            this.$refs.input?.focus();
        },

        toggleImage() {
            this.enlarged = ! this.enlarged;
        },

        /**
         * `hasImage()` and the `failed` map come from productImages(). This screen
         * extends the failure handler, because an image that dies while it is
         * enlarged or being previewed must take those states down with it.
         */
        imageFailed(p) {
            base.imageFailed.call(this, p);

            // An image that fails while enlarged would leave a full-width empty button.
            if (p?.id === this.selected?.id) {
                this.enlarged = false;
            }

            if (this.peek?.product.id === p?.id) {
                this.unpeek();
            }
        },

        price(p) {
            return '€' + Number(p.price_with_vat).toFixed(2);
        },

        /**
         * Whole units only, as the office page shows them. Weighed goods floor, so
         * 2.5 reads as 2 rather than "0.5 in stock".
         */
        units(p) {
            return Math.floor(Number(p.stock_units));
        },

        stockLabel(p) {
            const n = this.units(p);

            return n > 0 ? `${n} in stock` : 'Out of stock';
        },

        stockTone(p) {
            return this.units(p) > 0 ? 'shop-pill--ok' : 'shop-pill--bad';
        },

        /**
         * Units on delivery dockets that Receiving has not completed yet. Whole
         * units, like stock; a weighed line of 2.5 kg still reads as 2.
         */
        incomingUnits(p) {
            return Math.floor(Number(p?.incoming?.units ?? 0));
        },

        /**
         * The day to quote: the earliest arrival day typed on a docket (Udea's
         * docket date is days before the lorry), or null when none has one.
         */
        incomingDue(p) {
            const dates = (p?.incoming?.dockets ?? []).map((d) => d.expected_date).filter(Boolean).sort();

            return dates.length ? dates[0] : null;
        },

        incomingLabel(p) {
            const due = this.incomingDue(p);

            return `+${this.incomingUnits(p)} due ` + (due ? this.dueDay(due) : 'in');
        },

        /** "24 units · due Mon 21 Dec", or without an arrival day "24 units · docket 18 Dec". */
        incomingDetail(p) {
            const dockets = p?.incoming?.dockets ?? [];
            const n = this.incomingUnits(p);
            const qty = `${n} ${n === 1 ? 'unit' : 'units'}`;
            const due = this.incomingDue(p);
            const count = dockets.length > 1 ? ` · ${dockets.length} dockets` : '';

            if (due) {
                return `${qty} · due ${this.dueDay(due)}${count}`;
            }

            const dates = dockets.map((d) => d.delivery_date).filter(Boolean).sort();
            const latest = dates.length ? this.shortDate(dates[dates.length - 1]) : null;

            if (dockets.length > 1) {
                return qty + count + (latest ? `, latest ${latest}` : '');
            }

            return latest ? `${qty} · docket ${latest}` : qty;
        },

        /** "today", "tomorrow" or "Mon 21 Dec". */
        dueDay(iso) {
            const [y, m, d] = iso.split('-').map(Number);
            const day = new Date(y, m - 1, d);
            const today = new Date();
            today.setHours(0, 0, 0, 0);
            const diff = Math.round((day - today) / 86400000);

            if (diff === 0) return 'today';
            if (diff === 1) return 'tomorrow';

            return day.toLocaleDateString('en-IE', { weekday: 'short', day: 'numeric', month: 'short' });
        },

        shortDate(iso) {
            const [y, m, d] = iso.split('-').map(Number);

            return new Date(y, m - 1, d).toLocaleDateString('en-IE', { day: 'numeric', month: 'short' });
        },

        rowMeta(p) {
            return [p.category_name, p.code].filter(Boolean).join(' · ');
        },

        supplierLabel(p) {
            if (! p.supplier) {
                return '—';
            }

            return p.supplier.code ? `${p.supplier.name} · ${p.supplier.code}` : p.supplier.name;
        },
    });
};
