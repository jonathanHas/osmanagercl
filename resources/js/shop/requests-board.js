/**
 * The staff customer-requests board: live search over every tab.
 *
 * Every status change is a plain form post. Rows carry their searchable text in
 * a data-text attribute and hide themselves when it does not match; groups hide
 * when none of their rows match.
 *
 * The page holds only the rows of the tab on screen. On the first keystroke the
 * other tabs' rows are fetched once, as ready-made HTML, and dropped into the
 * `others` container, where Alpine wires them up and the same filter applies.
 * So a line that has moved to Put aside is still found from Open.
 *
 * The "New request" sheet has its own tiny Alpine scope in the view, and each row
 * owns the open state of its own actions panel, so none of them interfere.
 */
const SCROLL_KEY = 'shop.requests.scroll';

// `board` is the board's own element. Rows call matches() from their own
// x-data scope, where this.$root is the row, so it is captured once in init().
const closeCache = { key: null, value: false, board: null };

const tokensOf = (q) => q.toLowerCase().split(/\s+/).filter(Boolean);

/** Edits needed to turn a into b, giving up (Infinity) past `max`. */
const distance = (a, b, max) => {
    if (Math.abs(a.length - b.length) > max) {
        return Infinity;
    }

    let previous = Array.from({ length: b.length + 1 }, (_, i) => i);

    for (let i = 1; i <= a.length; i++) {
        const current = [i];

        for (let j = 1; j <= b.length; j++) {
            current[j] = Math.min(
                previous[j] + 1,
                current[j - 1] + 1,
                previous[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1),
            );
        }

        previous = current;
    }

    return previous[b.length] <= max ? previous[b.length] : Infinity;
};

/**
 * Is the token a misspelling of a word in the text, or of the start of one (so
 * it still matches part-way through typing)? Same allowances as the product
 * search: none under 4 letters or for numbers, one slip for 4 to 6 letters,
 * two for longer words.
 */
const nearWord = (token, haystack) => {
    if (token.length < 4 || /^\d+$/.test(token)) {
        return false;
    }

    const max = token.length <= 6 ? 1 : 2;

    return haystack.split(/[^a-z0-9\u00c0-\u024f]+/).some((word) => word.length >= 3
        && (distance(token, word, max) <= max || distance(token, word.slice(0, token.length), max) <= max));
};

export default () => ({
    q: '',

    /** The other tabs' rows: idle | loading | ready | failed. */
    others: 'idle',

    get searching() {
        return this.q.trim() !== '';
    },

    /**
     * A status change reloads the page, which would land back at the top of a
     * long sheet. Remember where the user was when a row's form is submitted
     * and put them back there after the reload.
     *
     * The position is kept only for the same view (URL) and only briefly, so a
     * later, unrelated visit to the board still opens at the top.
     */
    init() {
        closeCache.board = this.$root;
        closeCache.key = null;

        this.$watch('q', () => {
            if (this.searching) {
                this.loadOthers();
            }
        });

        this.restoreScroll();

        this.$root.addEventListener('submit', () => {
            try {
                sessionStorage.setItem(SCROLL_KEY, JSON.stringify({
                    url: location.pathname + location.search,
                    y: window.scrollY,
                    q: this.q,
                    at: Date.now(),
                }));
            } catch (e) {
                // Storage unavailable: the page just reloads at the top as before.
            }
        });
    },

    restoreScroll() {
        let saved = null;

        try {
            saved = JSON.parse(sessionStorage.getItem(SCROLL_KEY));
            sessionStorage.removeItem(SCROLL_KEY);
        } catch (e) {
            return;
        }

        if (! saved || saved.url !== location.pathname + location.search || Date.now() - saved.at > 30000) {
            return;
        }

        // After Alpine has drawn the rows, so the page is its full height. A
        // search in progress is put back too, and its rows from the other tabs
        // have to be there before the position means anything.
        const scroll = () => this.$nextTick(() => window.scrollTo({ top: saved.y, behavior: 'instant' }));

        if ((saved.q ?? '').trim() !== '') {
            this.q = saved.q;
            this.loadOthers().then(scroll);
        } else {
            scroll();
        }
    },

    async loadOthers() {
        if (this.others === 'loading' || this.others === 'ready') {
            return;
        }

        this.others = 'loading';

        try {
            const response = await fetch(this.$root.dataset.othersUrl, {
                headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });

            // A signed-out session gets a 403 here, never the login page.
            if (! response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }

            this.$refs.others.innerHTML = await response.text();
            await this.$nextTick();
            this.others = 'ready';
        } catch (e) {
            this.others = 'failed';
        }
    },

    /**
     * Does a row's text match the search?
     *
     * Every word typed must be in the text, in any order ("syrup aideen" finds
     * Aideen's elderberry syrup). If that finds nothing on any tab, the search
     * is run again forgiving spelling mistakes, the way the product search
     * falls back: `close` is then true and the board says so.
     */
    matches(text) {
        const tokens = tokensOf(this.q);
        const haystack = (text ?? '').toLowerCase();

        if (tokens.length === 0 || tokens.every((t) => haystack.includes(t))) {
            return true;
        }

        return this.close && tokens.every((t) => haystack.includes(t) || nearWord(t, haystack));
    },

    /** True when nothing matches as typed, so near-misses are shown instead. */
    get close() {
        const key = `${this.q}|${this.others}`;

        // Worked out once per keystroke, not once per row. Kept outside Alpine's
        // reactive data: writing state from inside a getter re-triggers it.
        if (closeCache.key !== key) {
            const tokens = tokensOf(this.q);

            closeCache.key = key;
            closeCache.value = tokens.length > 0
                && ! this.rowsIn(closeCache.board).some((row) => tokens.every((t) => row.dataset.text.toLowerCase().includes(t)));
        }

        return closeCache.value;
    },

    /**
     * Does any row inside this group still match?
     *
     * `this.q` and `this.others` are read first on purpose: Alpine tracks the
     * properties an expression touches, and without them this would never re-run
     * on a keystroke, or when the other tabs' rows land, because everything else
     * is plain DOM.
     */
    groupMatches(el) {
        const tracked = [this.q, this.others];

        return tracked && (! this.searching || this.rowsIn(el).some((row) => this.matches(row.dataset.text)));
    },

    anyMatch() {
        const tracked = [this.q, this.others];

        return tracked && this.rowsIn(this.$root).some((row) => this.matches(row.dataset.text));
    },

    rowsIn(el) {
        return el ? Array.from(el.querySelectorAll('[data-text]')) : [];
    },
});
