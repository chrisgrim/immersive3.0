import { computed } from 'vue';
import SearchStore from '@/Stores/SearchStore.vue';
import { useSearchFilters } from '@/composables/useSearchFilters';

/**
 * Whether anything narrowed an empty search, and a way to undo all of it.
 *
 * Wider than useSearchFilters.hasActiveFilters on purpose. That one is the
 * filter PANEL's three (category, genre, price), so the results header never
 * sends someone to the panel to undo a date. Here the question is "why is this
 * empty?", and a date range answers it as often as a category does.
 */
export function useNoResultsFilters() {
    const { hasActiveFilters, hasPriceFilter } = useSearchFilters();

    // Dates from the search that produced these results (its address), not the
    // store: mobile's search overlay clears the store's dates as a draft, before
    // anything is searched. Reading the results ties this to each new search,
    // whose address is written before its results land.
    const searchedDates = computed(() => {
        void SearchStore.state.events;
        return new URLSearchParams(window.location.search).has('start');
    });

    const hasAny = computed(() => hasActiveFilters.value || searchedDates.value);

    // How many things are narrowing it, the way someone would count what they
    // picked: each category, each genre, a price range, a date range.
    const count = computed(() => {
        const f = SearchStore.state.filters;
        return (f.categories?.length || 0) + (f.tags?.length || 0)
            + (hasPriceFilter.value ? 1 : 0) + (searchedDates.value ? 1 : 0);
    });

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
