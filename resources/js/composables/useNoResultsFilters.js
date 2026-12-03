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
    const dates = computed(() => SearchStore.state.dates);
    const { hasActiveFilters } = useSearchFilters();

    const hasAny = computed(() => hasActiveFilters.value || Boolean(dates.value?.start));

    // Back to the same place with nothing narrowing it. A fresh load rather than
    // reaching into the search bar's state: desktop and mobile each keep their
    // own, and the page builds itself from the address either way.
    const clearAll = () => {
        const params = new URLSearchParams(window.location.search);
        ['category', 'tag', 'price0', 'price1', 'start', 'end'].forEach((k) => params.delete(k));
        params.set('page', 1);
        window.location.assign(`${window.location.pathname}?${params.toString()}`);
    };

    return { hasAny, clearAll };
}
