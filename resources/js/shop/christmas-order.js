/**
 * The Christmas order form: fruit, veg and cheese listed ready for a quantity.
 *
 * `catalogue` is every row the form lists (favourites first, then what is on
 * the till screen), each `{ section, code, name, unit, favourite }`. A row with
 * a quantity is a line of the order; the rest are just offers.
 *
 * The search box filters those rows as you type and also asks the shop-wide
 * product search (product-typeahead), so anything else on the till can go on
 * the order under "Other". The text can always be added as typed: a line with
 * no product, for someone to match to the exact item later.
 *
 * `seed` is the order's lines on an edit, or the old input after a bounced
 * save. `categorySections` maps a POS category to a section, for products found
 * by the shop-wide search.
 *
 * `options.hamper` turns it into the hamper form: the list is cheese only, rows
 * carry the till price, and the lines are priced and added up against
 * `options.budget` for each of `options.count` hampers.
 */
import cameraScan from './camera-scan.js';
import mix from './mix.js';
import productImages from './product-images.js';
import productTypeahead from './product-typeahead.js';

let nextKey = 0;

/** The same folding the server groups typed lines by. */
const fold = (text) => String(text ?? '')
    .toLowerCase()
    .replace(/[^\p{L}\p{N}\s]+/gu, ' ')
    .replace(/\s+/g, ' ')
    .trim();

/** "1,5" and "1.5" are both one and a half; anything else is nothing. */
const amount = (value) => {
    const number = Number(String(value ?? '').replace(',', '.').trim());

    return Number.isFinite(number) ? number : 0;
};

const makeRow = (row) => ({
    key: `row-${nextKey++}`,
    id: row.id ?? null,
    section: row.section ?? 'other',
    code: row.code ?? '',
    name: row.name ?? '',
    // What the customer asked for in their words; kept when a typed line has
    // since been matched to a product with a different name.
    description: row.description ?? row.name ?? '',
    unit: row.unit ?? 'unit',
    qty: row.qty ?? '',
    note: row.note ?? '',
    image_url: row.image_url ?? null,
    // Till price, VAT included, per kg or each; only the hamper form has it.
    price: row.price ?? null,
    favourite: Boolean(row.favourite),
    // Added on this screen (searched, typed or a second line of a product),
    // as opposed to a row the catalogue always lists.
    added: Boolean(row.added),
    text: `${fold(row.name)} ${row.code ?? ''}`,
});

export default (catalogue = [], seed = [], categorySections = {}, sectionLabels = {}, options = {}) => mix(productImages(), productTypeahead(), cameraScan(), {
    // What the last camera scan did: { ok, text }, shown under the search box.
    scanNote: null,
    rows: [],
    tab: options.hamper ? 'cheese' : 'veg',
    hamper: Boolean(options.hamper),
    hamperCount: String(options.count ?? 1),
    budget: String(options.budget ?? ''),
    tooFew: false,
    root: null,

    /**
     * Rows are keyed by their own key for the picture fallback: a row has no
     * product id, and an unlinked one has no code either.
     */
    key(p) {
        return p?.key ?? p?.id ?? p?.code ?? null;
    },

    init() {
        // Captured here: inside a nested x-data, $root is that element instead.
        this.root = this.$el;
        this.rows = catalogue.map(makeRow);
        seed.forEach((line) => this.place(line));
    },

    /** Put a saved line on its catalogue row, or on a row of its own. */
    place(line) {
        const code = line.product_code ?? '';
        const name = line.product_name || line.description || '';

        const free = this.rows.find((row) => row.qty === '' && ! row.added && (
            code !== '' ? row.code === code : (row.code === '' && fold(row.name) === fold(name))
        ));

        const values = {
            id: line.id ?? null,
            qty: String(line.quantity ?? ''),
            unit: line.unit ?? 'unit',
            note: line.notes ?? '',
            description: line.description || name,
        };

        if (free) {
            Object.assign(free, values);

            return;
        }

        this.rows.push(makeRow({
            ...values,
            section: line.section ?? this.tab,
            code,
            name,
            image_url: line.image_url ?? null,
            price: line.unit_price ?? null,
            added: true,
        }));
    },

    get terms() {
        return fold(this.query).split(' ').filter(Boolean);
    },

    get filtering() {
        return this.terms.length > 0;
    },

    /** The rows on screen: the tab's own, or every section's matches while searching. */
    get visible() {
        if (! this.filtering) {
            return this.rows.filter((row) => row.section === this.tab);
        }

        const terms = this.terms;

        return this.rows.filter((row) => terms.every((term) => row.text.includes(term)));
    },

    /** The order itself: every row with a quantity. */
    get lines() {
        return this.rows.filter((row) => amount(row.qty) > 0);
    },

    count(section) {
        return this.lines.filter((row) => row.section === section).length;
    },

    /**
     * A wide page, so "apple" reaches the juice past every variety of apple.
     * `or_till` keeps till buttons that are not marked as stocked (much of the
     * fruit and veg) and lists till buttons first.
     */
    searchParams(q) {
        return { q, per_page: 50, or_till: 1 };
    },

    /**
     * Shop-wide hits to offer under the listed rows: not the rows themselves,
     * and, while the list has a match, nothing from the list's own categories
     * (varieties that are not on the till screen would bury the other products).
     */
    get elsewhere() {
        const visible = this.visible;
        const listed = new Set(visible.map((row) => row.code).filter(Boolean));

        return this.results
            .filter((p) => ! listed.has(p.code) && ! (visible.length && categorySections[p.category_id]))
            .slice(0, 20);
    },

    isOn(row) {
        return amount(row.qty) > 0;
    },

    /** Under a listed row's name: its section while searching, and what kind of row it is. */
    rowMeta(row) {
        return [
            this.filtering ? (sectionLabels[row.section] ?? '') : '',
            this.priceLabel(row),
            row.favourite && ! this.hamper ? 'Favourite' : '',
            row.code === '' && ! row.favourite ? (this.hamper ? 'Typed' : 'Typed, to match later') : '',
            row.code === '' && row.favourite && this.hamper ? 'No till price yet' : '',
        ].filter(Boolean).join(' · ');
    },

    money(value) {
        return `€${Number(value).toFixed(2)}`;
    },

    /** "€24.50 per kg", from the till. */
    priceLabel(row) {
        const price = this.priceOf(row);

        return price === null ? '' : `${this.money(price)} ${row.unit === 'kg' ? 'per kg' : 'each'}`;
    },

    /**
     * What one comes to: the till price, or on a typed line the price staff
     * gave it (text as it is being typed). Null when there is none.
     */
    priceOf(row) {
        if (row.price === null || row.price === undefined || String(row.price).trim() === '') {
            return null;
        }

        const price = amount(String(row.price).replace('€', ''));

        return price > 0 || row.code !== '' ? price : null;
    },

    /** A hamper line with no till product: staff name it and price it, as on the till. */
    isTyped(row) {
        return this.hamper && row.code === '';
    },

    /** The price as it is posted with a typed line. */
    priceValue(row) {
        const price = this.priceOf(row);

        return price === null ? '' : price.toFixed(2);
    },

    /**
     * What a line comes to: the amount itself when it is taken by value, else
     * quantity times the till price. Null when there is no price to go on.
     */
    lineValue(row) {
        const quantity = amount(row.qty);

        if (quantity <= 0) {
            return null;
        }

        if (row.unit === 'eur') {
            return quantity;
        }

        const price = this.priceOf(row);

        return price === null ? null : quantity * price;
    },

    lineValueLabel(row) {
        const value = this.lineValue(row);

        return value === null ? '' : this.money(value);
    },

    /** One hamper's contents, at till prices. */
    get contentsValue() {
        return this.lines.reduce((sum, row) => sum + (this.lineValue(row) ?? 0), 0);
    },

    /** Lines that could not be priced, so the total is known to be short. */
    get unpriced() {
        return this.lines.filter((row) => this.lineValue(row) === null).length;
    },

    get budgetValue() {
        return amount(String(this.budget).replace('€', ''));
    },

    /** Budget less contents; negative when the hamper is over. */
    get budgetLeft() {
        return this.budgetValue - this.contentsValue;
    },

    get hamperCountValue() {
        return Math.max(1, Math.round(amount(this.hamperCount)) || 1);
    },

    /** "2 bags · Veg" for the order summary. */
    lineMeta(row) {
        const q = this.quantityValue(row);
        const one = amount(row.qty) === 1;

        const quantity = {
            kg: `${q} kg`,
            bag: `${q} ${one ? 'bag' : 'bags'}`,
            bunch: `${q} ${one ? 'bunch' : 'bunches'}`,
            eur: `€${q} worth`,
        }[row.unit] ?? q;

        return [
            quantity,
            this.hamper ? this.lineValueLabel(row) : (sectionLabels[row.section] ?? ''),
            row.code === '' ? (this.hamper ? (this.lineValue(row) === null ? 'no price yet' : 'typed') : 'to match later') : '',
        ].filter(Boolean).join(' · ');
    },

    /**
     * Typing filters what is listed and looks through the rest of the shop, so
     * a product outside veg, fruit and cheese is offered without asking.
     */
    onType() {
        if (this.filtering) {
            this.search();

            return;
        }

        this.searchSeq++;
        this.results = [];
        this.answered = null;
        this.searchError = null;
    },

    /** Enter: the first listed match, or the first shop-wide hit (a scanned barcode). */
    onEnter() {
        if (this.visible.length) {
            this.focusQty(this.visible[0]);

            return;
        }

        this.pickFirst();
    },

    /** A product from the shop-wide search. */
    onPick(product) {
        const existing = this.rows.find((row) => row.code === product.code && row.qty === '');

        if (existing) {
            existing.qty = '1';
            this.tab = existing.section;
            this.focusQty(existing);

            return;
        }

        const section = categorySections[product.category_id] ?? 'other';

        this.add({
            section,
            code: product.code,
            name: product.name,
            image_url: product.image_url ?? null,
            price: this.hamper ? (product.price_with_vat ?? null) : null,
            // Cheese goes by weight; anything else in a hamper by the item.
            unit: this.hamper && section === 'cheese' ? 'kg' : 'unit',
        });
    },

    /**
     * A barcode read by the camera: the product goes on the order with a
     * quantity of 1, a second scan of something sold by the item counts one
     * more, and the search box is left alone. Nothing is focused, so the
     * phone's keyboard does not come up between scans.
     */
    async onScan(code) {
        this.scanNote = null;

        let row = this.rows.find((r) => r.code === code && r.qty !== '') ?? this.rows.find((r) => r.code === code);

        if (! row) {
            const product = await this.lookUp(code);

            if (product === false) {
                this.scanNote = { ok: false, text: this.searchMessage || 'Could not look that barcode up. Try again.' };

                return;
            }

            if (product === null) {
                this.scanNote = { ok: false, text: `Nothing on the till has the barcode ${code}.` };

                return;
            }

            // The search can find a product by a barcode other than its main one.
            row = this.rows.find((r) => r.code === product.code && r.qty !== '') ?? this.rows.find((r) => r.code === product.code);

            if (! row) {
                const section = categorySections[product.category_id] ?? 'other';

                this.add({
                    section,
                    code: product.code,
                    name: product.name,
                    image_url: product.image_url ?? null,
                    price: this.hamper ? (product.price_with_vat ?? null) : null,
                    unit: this.hamper && section === 'cheese' ? 'kg' : 'unit',
                }, null, false);
                this.scanNote = { ok: true, text: `Added ${product.name}.` };

                return;
            }
        }

        if (row.qty === '') {
            row.qty = '1';
            this.scanNote = { ok: true, text: `Added ${row.name}.` };
        } else if (row.unit === 'unit') {
            row.qty = String(amount(row.qty) + 1);
            this.scanNote = { ok: true, text: `${row.name}: now ${row.qty}.` };
        } else {
            this.scanNote = { ok: true, text: `${row.name} is already on. Change its amount in the list.` };
        }
    },

    /**
     * The till product for a scanned code: the product, null when there is
     * none, false when the search itself failed. Uses the search box's own
     * request and puts the box back as it was.
     */
    async lookUp(code) {
        const typed = this.query;

        this.query = code;
        await this.search();

        const hits = this.results;
        const failed = this.searchError !== null;

        this.query = typed;
        this.results = [];
        this.answered = null;
        this.onType();

        if (failed) {
            return false;
        }

        return hits.find((p) => p.code === code) ?? (hits.length === 1 ? hits[0] : null);
    },

    /** What was typed, as a line of its own in the tab that is open. */
    addTyped() {
        const name = this.query.trim();

        if (name === '') {
            return;
        }

        this.query = '';
        this.onType();
        this.add({ section: this.tab, name });
    },

    /** A second line of the same item, for another unit or another size of piece. */
    again(row) {
        this.add({ section: row.section, code: row.code, name: row.name, unit: row.unit, image_url: row.image_url, price: row.price }, row);
    },

    add(values, after = null, focus = true) {
        const row = makeRow({ ...values, qty: '1', added: true });
        const index = after ? this.rows.indexOf(after) : -1;

        if (index === -1) {
            this.rows.push(row);
        } else {
            this.rows.splice(index + 1, 0, row);
        }

        // Show the tab the new line is in, or it would be added out of sight.
        if (! this.filtering) {
            this.tab = row.section;
        }

        if (focus) {
            this.focusQty(row);
        }
    },

    /** Take a line off the order. A row the catalogue lists stays, emptied. */
    clear(row) {
        if (row.added) {
            this.rows.splice(this.rows.indexOf(row), 1);

            return;
        }

        row.qty = '';
        row.note = '';
        row.id = null;
    },

    focusQty(row) {
        this.$nextTick(() => {
            const input = this.root?.querySelector(`[data-qty="${row.key}"]`);

            input?.focus();
            input?.select();
        });
    },

    /** Enter in a quantity box moves to the next one rather than saving the order. */
    nextQty(event) {
        const inputs = [...(this.root?.querySelectorAll('[data-qty]') ?? [])];
        const next = inputs[inputs.indexOf(event.target) + 1];

        next?.focus();
        next?.select();
    },

    quantityValue(row) {
        return String(row.qty).replace(',', '.').trim();
    },

    submitGuard(event) {
        // A hamper can be ordered on its description alone.
        if (this.lines.length === 0 && ! this.hamper) {
            event.preventDefault();
            this.tooFew = true;
        }
    },
});
