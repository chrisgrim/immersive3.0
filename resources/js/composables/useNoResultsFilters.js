import { isPriceLimit, priceParam } from '@/composables/priceFilter';
import { computed } from 'vue';
import SearchStore from '@/Stores/SearchStore.vue';

/**
 * Whether anything narrowed an empty search, and a way to undo all of it.
 *
 * Wider than useSearchFilters.hasActiveFilters on purpose. That one is the
 * filter PANEL's three (category, genre, price), so the results header never
 * sends someone to the panel to undo a date. Here the question is "why is this
 * empty?", and a date range answers it as often as a category does.
 */
export function useNoResultsFilters() {
    // Everything is read from the search that produced these results (its
    // address), the same place clearAll removes things from, so the number and
    // the "removing" link always agree. Not the store: mobile's search overlay
    // clears the store's dates as a draft before anything is searched, the
    // store's price test depends on the result's own price ceiling (0 when
    // nothing matched), and a cold load doesn't fill it from the array forms.
    // Reading the results ties this to each new search, whose address is
    // written before its results land.
    const searched = computed(() => {
        void SearchStore.state.events;
        return new URLSearchParams(window.location.search);
    });

    // How many things are narrowing it, the way someone would count what they
    // picked: each category, each genre, a price range, a date range.
    const count = computed(() => {
        const params = searched.value;
        // Each picked id once, from category=1,2 or category[]=1&category[]=2,
        // read the way PHP reads it: a plain category= replaces whatever came
        // before it, an array form after a plain one replaces that, and only the
        // plain form splits on commas.
        const picked = (name) => {
            let values = [];
            let form = null;
            for (const [key, value] of params) {
                const base = key.replace(/\[.*$/, '');
                if (base !== name) continue;
                const isArray = key !== base;
                if (!isArray || form !== 'array') values = [];
                form = isArray ? 'array' : 'plain';
                values.push(...(isArray ? [value] : value.split(',')));
            }
            return new Set(values.map((v) => v.trim()).filter(Boolean)).size;
        };
        const priced = priceParam(params.get('price0')) > 0 || isPriceLimit(priceParam(params.get('price1')));
        // The server only narrows by dates when it has both ends.
        const dated = Boolean(params.get('start')) && Boolean(params.get('end'));
        return picked('category') + picked('tag') + (priced ? 1 : 0) + (dated ? 1 : 0);
    });

    const hasAny = computed(() => count.value > 0);

    // Back to the same place with nothing narrowing it. A fresh load rather than
    // reaching into the search bar's state: desktop and mobile each keep their
    // own, and the page builds itself from the address either way.
    const clearAll = () => {
        const params = new URLSearchParams(window.location.search);
        // Also the array forms the server accepts (category[]=5, tag[0]=1).
        const narrowing = ['category', 'tag', 'price0', 'price1', 'start', 'end'];
        [...params.keys()].filter((k) => narrowing.includes(k.replace(/\[.*$/, ''))).forEach((k) => params.delete(k));
        params.set('page', 1);
        window.location.assign(`${window.location.pathname}?${params.toString()}`);
    };

    return { hasAny, count, clearAll };
}
