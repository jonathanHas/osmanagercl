/**
 * Shop mode Till screen: build a basket and send it to the till's pinned tickets.
 *
 * The server owns the basket. Every action posts to a shop.till.* endpoint and
 * the answer carries the basket as it now stands (lines at the till's prices,
 * total, where its ticket is), which replaces what is on screen. URLs and the
 * opening data arrive as data-* attributes on the page root.
 *
 * A basket does not exist until the first thing goes on it: the scan endpoint
 * opens one, and its id is then kept in the address so a reload comes back to it.
 *
 * The number pad has two jobs: the weight of a weighed product just scanned or
 * tapped (`prompt.type === 'weigh'`), or a new quantity for the selected line.
 */
import mix from './mix.js';
import productImages from './product-images.js';
import productTypeahead from './product-typeahead.js';
import { parseQuantity, quantityText } from './quantity.js';

const TOAST_MS = 5000;
const PILLS = { building: 'shop-pill--muted', pinned: 'shop-pill--warn', open: 'shop-pill--sage', sold: 'shop-pill--ok', removed: 'shop-pill--muted' };

export default () => mix(productImages(), productTypeahead(), {
    basket: null,
    categories: [],
    today: [],
    label: '',
    busy: false,
    toast: null,
    toastTimer: null,
    // null, or { type: 'weigh' | 'unknown' | 'case', … } waiting on the person.
    prompt: null,
    finding: false,
    browsing: false,
    selected: null,
    pad: '',
    padOpen: false,
    // Category buttons: the chain of categories opened, and the one whose products show.
    path: [],
    category: null,
    products: [],
    loadingProducts: false,
    productSeq: 0,

    init() {
        const data = this.$root.dataset;

        this.basket = JSON.parse(data.basket || 'null');
        this.categories = JSON.parse(data.categories || '[]');
        this.today = JSON.parse(data.today || '[]');
        this.label = this.basket?.label ?? '';

        if (this.categories.length) {
            this.openCategory(this.categories[0], false);
        }
    },

    get lines() {
        return this.basket?.lines ?? [];
    },

    get state() {
        return this.basket?.state ?? 'building';
    },

    /** Baskets still in play: a sold one is finished, so it leaves the strip and stays in the list below. */
    get live() {
        return this.today.filter((b) => b.state !== 'sold');
    },

    get sent() {
        return this.state !== 'building';
    },

    /** A sold basket is a record; nothing on it changes. */
    get locked() {
        return this.state === 'sold';
    },

    get sentMeta() {
        const sent = this.basket?.sent;

        if (! sent) {
            return '';
        }

        // The ticket's name already says who sent it and when.
        return [sent.name, sent.payment].filter(Boolean).join(' · ');
    },

    get selectedLine() {
        return this.lines.find((l) => l.id === this.selected) ?? null;
    },

    get weighing() {
        return this.prompt?.type === 'weigh' ? this.prompt.product : null;
    },

    get padLabel() {
        if (this.weighing) {
            return `Weight in kg · ${this.weighing.name}`;
        }

        const line = this.selectedLine;

        if (line && ! line.unknown) {
            return `${line.by_weight ? 'Weight in kg' : 'Quantity'} · ${line.name}`;
        }

        return 'Tap a line to change its quantity';
    },

    /** The price of the weight being typed, where the unit price is known. */
    get padHint() {
        const n = parseQuantity(this.pad);
        const price = this.weighing?.price ?? (this.selectedLine?.by_weight ? this.selectedLine.price : null);

        if (n === null || price === null || price === undefined) {
            return this.weighing || this.selectedLine?.by_weight ? 'kg' : '';
        }

        return `kg · ${this.money(n * price)}`;
    },

    get padAction() {
        return this.weighing ? 'Add' : 'Set';
    },

    get padReady() {
        const n = parseQuantity(this.pad);

        if (n === null) {
            return false;
        }

        if (this.weighing) {
            return true;
        }

        const line = this.selectedLine;

        return !! line && ! line.unknown && (line.by_weight || Number.isInteger(n));
    },

    get shownCategories() {
        return this.path.length ? this.path[this.path.length - 1].children : this.categories;
    },

    get csrf() {
        return document.querySelector('meta[name="csrf-token"]')?.content ?? '';
    },

    basketUrl(suffix = '') {
        return this.$root.dataset.basketUrl.replace('__B__', this.basket.id) + suffix;
    },

    basketLink(b) {
        return `${this.$root.dataset.indexUrl}?basket=${b.id}`;
    },

    /** Switch to another of today's baskets where the person stands: no reload. */
    async open(b) {
        if (b.id === this.basket?.id) {
            this.showTicket();

            return;
        }

        const data = await this.call('GET', this.$root.dataset.basketUrl.replace('__B__', b.id));

        if (! data) {
            return;
        }

        this.reset();
        this.basket = null;
        this.take(data);
        this.label = data.basket.label ?? '';
        this.showTicket();
    },

    /** Start an empty basket, leaving the current one as it is. */
    fresh() {
        this.reset();
        this.basket = null;
        this.label = '';
        window.history.replaceState(null, '', this.$root.dataset.indexUrl);
        this.showTicket();
    },

    /** Drop whatever was half done on the basket being left. */
    reset() {
        this.prompt = null;
        this.finding = false;
        this.selected = null;
        this.pad = '';
        this.padOpen = false;
    },

    /** Bring the ticket into view, only when it is off the screen (the list sits below it on a phone). */
    showTicket() {
        const top = this.$root.getBoundingClientRect().top;

        if (top < 0) {
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }
    },

    /**
     * One request. Resolves to the answer, or null after telling the person why
     * not: the server's own sentence for a refusal, a plain one otherwise.
     */
    async call(method, url, body = null) {
        this.busy = true;

        try {
            const response = await fetch(url, {
                method,
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': this.csrf },
                credentials: 'same-origin',
                body: body === null ? undefined : JSON.stringify(body),
            });

            if ([401, 419].includes(response.status)) {
                this.say('You have been signed out. Reload the page to sign in.');

                return null;
            }

            const data = await response.json();

            if (! response.ok) {
                this.say(data.message || 'That did not work. Try again.');

                return null;
            }

            return data;
        } catch (e) {
            this.say('Could not reach the server. Check the connection and try again.');

            return null;
        } finally {
            this.busy = false;
        }
    },

    /** Keep today's list in step with a basket the server did not send the list for. */
    listed(basket) {
        const at = this.today.findIndex((b) => b.id === basket.id);
        const was = at < 0 ? null : this.today[at];
        const row = {
            time: new Date().toLocaleTimeString('en-IE', { hour: '2-digit', minute: '2-digit', hour12: false }),
            total: null,
            payment: null,
            mine: true,
            ...was,
            id: basket.id,
            number: basket.number,
            label: basket.label,
            state: basket.state,
            state_label: basket.state_label,
            lines: basket.count,
        };

        if (! was && ! row.lines) {
            return;
        }

        this.today = was ? this.today.map((b, i) => (i === at ? row : b)) : [row, ...this.today];
    },

    /** Take the server's picture of the basket (and of today, when it sends one). */
    take(data) {
        if (data.basket) {
            const first = ! this.basket;

            this.basket = data.basket;
            this.label = data.basket.label ?? this.label;

            if (first) {
                window.history.replaceState(null, '', this.basketLink(data.basket));
            }
        }

        if (data.today) {
            this.today = data.today;
        } else if (data.basket) {
            this.listed(data.basket);
        }

        if (! this.lines.some((l) => l.id === this.selected)) {
            this.selected = null;
        }
    },

    // --- Adding -----------------------------------------------------------

    async onScan(code) {
        this.prompt = null;
        await this.add(code, null, true);
    },

    /** A product button, or a search result. */
    tap(p) {
        if (p.by_weight) {
            this.askWeight(p);

            return;
        }

        this.add(p.code);
    },

    onPick(p) {
        this.finding = false;
        this.add(p.code);
    },

    async add(code, quantity = null, scanned = false) {
        const data = await this.call('POST', this.$root.dataset.scanUrl, {
            basket: this.basket?.id ?? null,
            code,
            quantity,
            label: this.label || null,
        });

        if (! data) {
            if (scanned) {
                window.dispatchEvent(new CustomEvent('shop-scan-error', { detail: 'Not added' }));
            }

            return;
        }

        window.dispatchEvent(new CustomEvent('shop-scan-done'));

        switch (data.result) {
            case 'added':
                this.take(data);
                this.selected = data.line;
                this.prompt = null;
                this.clearPad();
                this.padOpen = false;
                window.dispatchEvent(new CustomEvent('shop-scan-saved'));
                break;
            case 'weigh':
                this.askWeight(data.product);
                break;
            case 'case':
                this.prompt = { type: 'case', product: data.product, case_units: data.case_units };
                break;
            default:
                this.prompt = { type: 'unknown', code: data.code };
        }
    },

    askWeight(product) {
        this.prompt = { type: 'weigh', product };
        this.pad = '';
        this.padOpen = true;
    },

    async addCase(units) {
        const product = this.prompt.product;

        if (product.by_weight) {
            this.askWeight(product);

            return;
        }

        await this.add(product.code, units);
    },

    async keepUnknown() {
        const data = await this.call('POST', this.$root.dataset.unknownUrl, {
            basket: this.basket?.id ?? null,
            barcode: this.prompt.code,
            label: this.label || null,
        });

        if (data) {
            this.take(data);
            this.closePrompt();
        }
    },

    closePrompt() {
        this.prompt = null;
        this.padOpen = false;
        this.clearPad();
        window.dispatchEvent(new CustomEvent('shop-scan-saved'));
    },

    openFind() {
        this.prompt = null;
        this.finding = true;
        this.$nextTick(() => this.$refs.find?.focus());
    },

    closeFind() {
        this.finding = false;
        this.query = '';
        this.results = [];
    },

    // --- The ticket -------------------------------------------------------

    select(line) {
        if (this.locked) {
            return;
        }

        this.prompt = this.prompt?.type === 'weigh' ? null : this.prompt;
        this.selected = this.selected === line.id ? null : line.id;
        this.pad = '';
    },

    /** The quantity itself was tapped: select the line and bring the pad up. */
    editQuantity(line) {
        this.prompt = null;
        this.selected = line.id;
        this.pad = '';
        this.padOpen = true;
    },

    async step(line, by) {
        this.selected = line.id;
        await this.setQuantity(line, line.quantity + by);
    },

    async setQuantity(line, quantity) {
        const data = await this.call('PATCH', this.basketUrl(`/lines/${line.id}`), { quantity });

        if (data) {
            this.take(data);
        }

        return !! data;
    },

    async removeLine(line) {
        const data = await this.call('DELETE', this.basketUrl(`/lines/${line.id}`));

        if (data) {
            this.take(data);
        }
    },

    async rename() {
        if (! this.basket) {
            return; // Sent with the first thing added.
        }

        const data = await this.call('PATCH', this.basketUrl(), { label: this.label || null });

        if (data) {
            this.take(data);
        }
    },

    // --- Number pad -------------------------------------------------------

    key(k) {
        if (k === 'backspace') {
            this.pad = this.pad.slice(0, -1);

            return;
        }

        if (k === '.' && (this.pad.includes('.') || ! (this.weighing || this.selectedLine?.by_weight))) {
            return;
        }

        const next = this.pad + k;

        // The shape parseQuantity accepts: four whole digits, three decimals.
        if (/^\d{0,4}(\.\d{0,3})?$/.test(next)) {
            this.pad = next;
        }
    },

    clearPad() {
        this.pad = '';
    },

    closePad() {
        this.padOpen = false;
        this.clearPad();

        if (this.prompt?.type === 'weigh') {
            this.closePrompt();
        }
    },

    async padOk() {
        const n = parseQuantity(this.pad);

        if (n === null) {
            return;
        }

        if (this.weighing) {
            await this.add(this.weighing.code, n);

            return;
        }

        if (this.selectedLine && await this.setQuantity(this.selectedLine, n)) {
            this.clearPad();
            this.padOpen = false;
        }
    },

    // --- Sending ----------------------------------------------------------

    async send() {
        const data = await this.call('POST', this.basketUrl('/send'));

        if (data) {
            this.take(data);
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }
    },

    async updateTicket() {
        const data = await this.call('POST', this.basketUrl('/update'));

        if (data) {
            this.take(data);
        }
    },

    async takeBack() {
        const data = await this.call('POST', this.basketUrl('/take-back'));

        if (data) {
            this.take(data);
        }
    },

    async abandon() {
        const data = await this.call('POST', this.basketUrl('/abandon'));

        if (data) {
            this.fresh();
            this.take(data);
        }
    },

    // --- Till buttons -----------------------------------------------------

    /** A category with categories inside opens them; its own buttons show either way. */
    async openCategory(c, descend = true) {
        if (descend && c.children.length) {
            this.path = [...this.path, c];
        }

        this.category = c;
        this.products = [];

        if (! c.products) {
            return;
        }

        const seq = ++this.productSeq;
        this.loadingProducts = true;

        try {
            const response = await fetch(`${this.$root.dataset.productsUrl}?${new URLSearchParams({ category: c.id })}`, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            const data = response.ok ? await response.json() : { products: [] };

            if (seq === this.productSeq) {
                this.products = data.products ?? [];
            }
        } catch (e) {
            if (seq === this.productSeq) {
                this.products = [];
            }
        } finally {
            if (seq === this.productSeq) {
                this.loadingProducts = false;
            }
        }
    },

    up() {
        this.path = this.path.slice(0, -1);
        this.category = null;
        this.products = [];
        this.productSeq++;
        this.loadingProducts = false;
    },

    // --- Words ------------------------------------------------------------

    quantityLabel(line) {
        return line.by_weight ? `${quantityText(line.quantity)} kg` : `×${quantityText(line.quantity)}`;
    },

    lineMeta(line) {
        if (line.unknown) {
            return 'Not found at the till. Goes on the ticket at €0.00 to be rung up there.';
        }

        if (line.problem) {
            return `Left off the ticket: ${line.problem}`;
        }

        const each = line.price === null ? '' : `${this.money(line.price)}${line.by_weight ? ' /kg' : ' each'}`;
        const deposit = line.deposit ? ` · + ${line.deposit.name} ${this.money(line.deposit.value)}` : '';

        return each + deposit;
    },

    pillClass(state) {
        return PILLS[state] ?? 'shop-pill--muted';
    },

    money(value) {
        return '€' + Number(value ?? 0).toFixed(2);
    },

    plural(n, one, many = one + 's') {
        return `${n} ${n === 1 ? one : many}`;
    },

    say(text, tone = 'bad') {
        this.toast = { tone, text };
        clearTimeout(this.toastTimer);
        this.toastTimer = setTimeout(() => { this.toast = null; }, TOAST_MS);
    },
});
