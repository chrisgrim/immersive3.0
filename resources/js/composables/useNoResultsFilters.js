import { computed, ref, watchEffect } from 'vue';
import axios from 'axios';
import SearchStore from '@/Stores/SearchStore.vue';
import { useSearchFilters } from '@/composables/useSearchFilters';

/**
 * What an empty search was narrowed by, spelled out for the empty state:
 * "Categories: Experiential Museum, Immersive Theatre", "Dates: December 2–4, 2026".
 *
 * Wider than useSearchFilters on purpose. That one is the filter PANEL's three
 * (category, genre, price), so the header never sends someone to the panel to
 * undo a date. Here the question is "why is this empty?", and a date range
 * answers it as often as a category does, so dates count too.
 *
 * The store keeps category and genre ids; their names come from the same
 * cached lists the filter panel loads, fetched once per page.
 */
// Seeded from the page (the names of whatever the address searched for, which
// the server resolves anyway, closed categories included); a filter applied
// later without a reload is always one the panel offered, so the active lists
// cover it.
const names = ref({ categories: {}, tags: {} });
let loading = null;

// Read each time it is asked for, not when this file loads, so the page script that
// writes window.Laravel.page has certainly run.
function seedNames() {
    const seed = window.Laravel?.page?.filterNames || {};
    names.value = {
        categories: { ...(seed.categories || {}), ...names.value.categories },
        tags: { ...(seed.tags || {}), ...names.value.tags },
    };
}

function loadMissing(categoryIds, tagIds) {
    const missing = (ids, kind) => (ids || []).some((id) => !(id in names.value[kind]));
    if (loading || (!missing(categoryIds, 'categories') && !missing(tagIds, 'tags'))) return;

    // The page's shared client (window.axios, set up in bootstrap) when there is one.
    const http = window.axios || axios;
    const byId = (list) => Object.fromEntries((Array.isArray(list) ? list : []).map((x) => [x.id, x.name]));
    loading = Promise.all([
        http.get('/api/categories/active/cached'),
        http.get('/api/genres/active/cached'),
    ]).then(([c, g]) => {
        names.value = {
            categories: { ...byId(c.data), ...names.value.categories },
            tags: { ...byId(g.data), ...names.value.tags },
        };
    }).catch(() => {}).finally(() => {
        // A failed or partial answer may be tried again, once a few seconds on.
        setTimeout(() => { loading = null; }, 3000);
    });
}

// "2026-12-02" (or a full timestamp) as a plain calendar date, never shifted by
// the viewer's timezone.
function calendarDate(value) {
    const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(value || ''));
    return m ? { y: +m[1], m: +m[2] - 1, d: +m[3] } : null;
}

const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July',
    'August', 'September', 'October', 'November', 'December'];

// December 2, 2026 · December 2–4, 2026 · December 30 – January 2, 2027 ·
// December 30, 2026 – January 2, 2027 when the years differ.
export function formatDateRange(start, end) {
    const a = calendarDate(start);
    const b = calendarDate(end) || a;
    if (!a) return null;
    if (a.y === b.y && a.m === b.m && a.d === b.d) return `${MONTHS[a.m]} ${a.d}, ${a.y}`;
    if (a.y === b.y && a.m === b.m) return `${MONTHS[a.m]} ${a.d}–${b.d}, ${a.y}`;
    if (a.y === b.y) return `${MONTHS[a.m]} ${a.d} – ${MONTHS[b.m]} ${b.d}, ${a.y}`;
    return `${MONTHS[a.m]} ${a.d}, ${a.y} – ${MONTHS[b.m]} ${b.d}, ${b.y}`;
}

const money = (v) => `$${String(v).replace(/\B(?=(\d{3})+(?!\d))/g, ',')}`;

export function useNoResultsFilters() {
    seedNames();
    const filters = computed(() => SearchStore.state.filters);
    const dates = computed(() => SearchStore.state.dates);
    const { filterDimensions } = useSearchFilters();

    // Names for any id the page wasn't given. Only the empty state's heading
    // asks (it is mounted only when a search came back empty), so a page with
    // results never fetches the lists.
    const loadNames = () => watchEffect(() => loadMissing(filters.value.categories, filters.value.tags));

    const named = (ids, kind) => (ids || []).map((id) => names.value[kind][id]).filter(Boolean);

    const lines = computed(() => {
        const out = [];
        const cats = filters.value.categories || [];
        const tags = filters.value.tags || [];
        if (cats.length) {
            const n = named(cats, 'categories');
            out.push({ label: cats.length === 1 ? 'Category' : 'Categories', value: n.length === cats.length ? n.join(', ') : null });
        }
        if (tags.length) {
            const n = named(tags, 'tags');
            out.push({ label: tags.length === 1 ? 'Genre' : 'Genres', value: n.length === tags.length ? n.join(', ') : null });
        }
        if (filterDimensions.value.includes('price')) {
            const [lo, hi] = filters.value.price || [];
            const max = filters.value.maxPrice;
            const top = hi !== undefined && hi !== null && !(max && hi >= max);
            out.push({ label: 'Price', value: lo > 0 && top ? `${money(lo)} – ${money(hi)}` : (top ? `up to ${money(hi)}` : `${money(lo)} and up`) });
        }
        const when = formatDateRange(dates.value.start, dates.value.end);
        if (when) out.push({ label: 'Dates', value: when });

        return out;
    });

    const hasAny = computed(() => lines.value.length > 0);

    // Back to the same place with nothing narrowing it. A fresh load rather than
    // reaching into the search bar's state: desktop and mobile each keep their
    // own, and the page builds itself from the address either way.
    const clearAll = () => {
        const params = new URLSearchParams(window.location.search);
        ['category', 'tag', 'price0', 'price1', 'start', 'end'].forEach((k) => params.delete(k));
        params.set('page', 1);
        window.location.assign(`${window.location.pathname}?${params.toString()}`);
    };

    return { lines, hasAny, clearAll, loadNames };
}
