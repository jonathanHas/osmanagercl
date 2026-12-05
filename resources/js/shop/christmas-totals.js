/**
 * Christmas order totals: matching a line typed by hand to its till product.
 *
 * Tapping Match on a typed item opens a sheet with the product search, started
 * on the typed text. Picking a product posts the page's hidden match form for
 * that item; nothing is saved from JavaScript.
 */
import mix from './mix.js';
import productImages from './product-images.js';
import productTypeahead from './product-typeahead.js';

export default () => mix(productImages(), productTypeahead(), {
    open: false,
    name: '',
    action: '',
    sameText: true,
    root: null,

    init() {
        this.root = this.$el;
    },

    start(name, action) {
        this.name = name;
        this.action = action;
        this.sameText = true;
        this.open = true;
        this.query = name;
        this.search();

        this.$nextTick(() => this.root?.querySelector('[data-match-search]')?.focus());
    },

    close() {
        this.open = false;
        this.query = '';
        this.results = [];
        this.answered = null;
    },

    onPick(product) {
        const form = this.root?.querySelector('[data-match-form]');

        if (! form) {
            return;
        }

        form.action = this.action;
        form.querySelector('[name="product_code"]').value = product.code;
        form.querySelector('[name="same_text"]').value = this.sameText ? '1' : '0';
        form.submit();
    },
});
