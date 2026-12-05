/**
 * The Christmas order favourites: the short list shown first on the order form.
 *
 * A manager adds a row by picking a till product (linked from the start) or by
 * typing a name, sets the unit it is usually ordered in, and moves rows up and
 * down. The whole list posts as one form.
 */
import mix from './mix.js';
import productImages from './product-images.js';
import productTypeahead from './product-typeahead.js';

let nextKey = 0;

const withKey = (row) => ({
    key: `fav-${nextKey++}`,
    section: row.section ?? 'veg',
    name: row.name ?? '',
    product_code: row.product_code ?? '',
    default_unit: row.default_unit ?? 'unit',
});

export default (seed = [], categorySections = {}) => mix(productImages(), productTypeahead(), {
    rows: seed.map(withKey),
    tab: 'veg',
    // The row a picked product should link to, or null to add a new row.
    linking: null,
    root: null,

    init() {
        this.root = this.$el;
    },

    inTab() {
        return this.rows.filter((row) => row.section === this.tab);
    },

    index(row) {
        return this.rows.indexOf(row);
    },

    onPick(product) {
        if (this.linking) {
            this.linking.product_code = product.code;
            this.linking = null;

            return;
        }

        this.rows.push(withKey({
            section: categorySections[product.category_id] ?? this.tab,
            name: product.name,
            product_code: product.code,
        }));
    },

    addTyped() {
        const name = this.query.trim();

        if (name === '') {
            return;
        }

        this.rows.push(withKey({ section: this.tab, name }));
        this.query = '';
        this.results = [];
        this.answered = null;
    },

    /** Search for the till product a named-only favourite stands for. */
    link(row) {
        this.linking = row;
        this.query = row.name;
        this.search();
        this.root?.querySelector('[data-fav-search]')?.focus();
    },

    unlink(row) {
        row.product_code = '';
    },

    remove(row) {
        this.rows.splice(this.rows.indexOf(row), 1);
    },

    /** Swap with the previous or next row of the same section. */
    move(row, step) {
        const peers = this.inTab();
        const other = peers[peers.indexOf(row) + step];

        if (! other) {
            return;
        }

        const a = this.rows.indexOf(row);
        const b = this.rows.indexOf(other);

        [this.rows[a], this.rows[b]] = [this.rows[b], this.rows[a]];
    },
});
