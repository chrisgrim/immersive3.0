/**
 * Specs for PageComponents/Search/Components/similar-results.vue
 *
 * The empty state said "Sorry, we couldn't find any events in Los Angeles /
 * Here are some events in nearby areas you might be interested in:" — which
 * never mentioned that the search had filters on it, and that the filters
 * were almost certainly the reason nothing matched.
 *
 * Also covers the blank-page bug this sat on: the whole block, heading
 * included, used to render only when there were nearby events to suggest, so
 * a search with no matches AND nothing nearby explained nothing at all.
 */
import { mount, flushPromises } from '@vue/test-utils';
import SimilarResults from '@/PageComponents/Search/Components/similar-results.vue';
import SearchStore from '@/Stores/SearchStore.vue';

// tests/js/setup.js installs a fully-mocked window.axios and rebuilds it
// before every test, so drive it through that rather than stubbing over it.
// The heading now names the place through useSearchContext, i.e. from the
// store — the same source the results header reads, so the two can no longer
// print the city differently.
function setLocation(location = {}) {
    SearchStore.state.location = { city: 'Los Angeles', lat: 34, lng: -118, live: false, ...location };
}

function setFilters(filters = {}) {
    SearchStore.state.filters = {
        categories: [],
        tags: [],
        price: [0, null],
        maxPrice: null,
        searchingByPrice: false,
        atHome: false,
        remoteLocation: null,
        ...filters,
    };
}

function nearby(count) {
    return Array.from({ length: count }, (_, i) => ({
        id: i + 1,
        slug: `nearby-${i + 1}`,
        name: `Nearby Event ${i + 1}`,
        images: [],
    }));
}

const CATEGORIES = [{ id: 5, name: 'Experiential Museum' }, { id: 1, name: 'Immersive Theatre' }];
const GENRES = [{ id: 1, name: 'Horror' }];

async function mountEmptyState({ suggestions = 1, isRemote = false } = {}) {
    window.axios.get.mockImplementation(async (url) => {
        if (url.startsWith('/api/categories/')) return { data: CATEGORIES };
        if (url.startsWith('/api/genres/')) return { data: GENRES };
        return { data: { events: nearby(suggestions), isRemote } };
    });

    const wrapper = mount(SimilarResults, {
        props: { columns: 4 },
        global: { stubs: { EventList: { template: '<div class="event-list" />' } } },
    });

    await flushPromises();
    return wrapper;
}

describe('similar-results.vue', () => {
    beforeEach(() => {
        setFilters();
        setLocation();
        SearchStore.state.dates = { start: null, end: null };
        window.history.replaceState({}, '', '/index/search?city=Los+Angeles&lat=34&lng=-118');
    });

    it('names the city that came back empty', async () => {
        const wrapper = await mountEmptyState();
        expect(wrapper.text()).toContain("Sorry, we couldn't find any events in Los Angeles");
    });

    it('names the place from the same source the results header uses', async () => {
        // These read the city from different places before — the URL here, the
        // store there — and disagreed on how much of it to print.
        setLocation({ city: 'New York' });
        expect((await mountEmptyState()).text()).toContain("any events in New York");

        setLocation({ city: 'New York', live: true });
        expect((await mountEmptyState()).text()).toContain('any events in the map area');
    });

    // Kathryn's report: "we didn't find any events in Finland" sat over a row
    // of Finland events, and nothing said a category had excluded them.
    describe('when filters or dates narrowed the search', () => {
        it('says the filters are the reason and lists them by name', async () => {
            setLocation({ city: 'Finland' });
            setFilters({ categories: [5] });
            const text = (await mountEmptyState({ suggestions: 3 })).text();

            expect(text).toContain("We didn't find any events in Finland matching your filters:");
            expect(text).toContain('Category: Experiential Museum');
            expect(text).toContain('Clear all filters?');
            expect(text).not.toContain("Sorry, we couldn't find");
        });

        it('lists several categories and the dates, one line each', async () => {
            setLocation({ city: 'Finland' });
            setFilters({ categories: [5, 1] });
            SearchStore.state.dates = { start: '2026-12-02', end: '2026-12-04' };
            const text = (await mountEmptyState()).text();

            expect(text).toContain('Categories: Experiential Museum, Immersive Theatre');
            expect(text).toContain('Dates: December 2–4, 2026');
        });

        it('counts dates alone as narrowing the search', async () => {
            SearchStore.state.dates = { start: '2026-12-30', end: '2027-01-02' };
            const text = (await mountEmptyState({ suggestions: 2 })).text();

            expect(text).toContain('matching your filters:');
            expect(text).toContain('Dates: December 30, 2026 – January 2, 2027');
            expect(text).toContain('Here are some other events outside your filters you might be interested in:');
        });

        it('clears filters and dates but keeps the place', async () => {
            window.history.replaceState({}, '', '/index/search?city=Finland&lat=61&lng=25&category=5&tag=1&price0=10&start=2026-12-02&end=2026-12-04&page=2');
            setFilters({ categories: [5] });
            const assign = vi.fn();
            const original = window.location;
            Object.defineProperty(window, 'location', { configurable: true, value: { ...original, search: original.search, pathname: original.pathname, assign } });

            const wrapper = await mountEmptyState();
            await wrapper.get('button').trigger('click');

            Object.defineProperty(window, 'location', { configurable: true, value: original });
            expect(assign).toHaveBeenCalledWith('/index/search?city=Finland&lat=61&lng=25&page=1');
        });

        it('names a category the active list leaves out, from what the page was given', async () => {
            // A saved search or old link to a category with no running events:
            // the active list the page could fetch doesn't have it.
            window.Laravel = { ...(window.Laravel || {}), page: { filterNames: { categories: { 99: 'Closed Category' }, tags: {} } } };
            setFilters({ categories: [99] });
            const text = (await mountEmptyState()).text();
            window.Laravel.page = {};

            expect(text).toContain('Category: Closed Category');
        });

        it('still fills the column with suggestions rather than leaving it blank', async () => {
            setFilters({ tags: [1] });
            const wrapper = await mountEmptyState({ suggestions: 3 });

            expect(wrapper.text()).toContain('Genre: Horror');
            expect(wrapper.find('.event-list').exists()).toBe(true);
        });

        it('marks the suggestions as outside the filters, below a clear gap', async () => {
            setFilters({ tags: [1] });
            const wrapper = await mountEmptyState({ suggestions: 3 });

            expect(wrapper.text()).toContain('Here are some other events outside your filters you might be interested in:');
            expect(wrapper.html()).toContain('mt-12');
        });

        it('counts a real price range but not the default full-range slider', async () => {
            setFilters({ price: [0, 200], maxPrice: 200 });
            expect((await mountEmptyState()).text()).not.toContain('matching your filters');

            setFilters({ price: [20, 80], maxPrice: 200 });
            expect((await mountEmptyState()).text()).toContain('Price: $20 – $80');
        });
    });

    describe('when nothing is filtered', () => {
        it('offers the nearby events as before, with no "other" and no gap', async () => {
            const wrapper = await mountEmptyState({ suggestions: 3 });

            expect(wrapper.text()).toContain('Here are some events in nearby areas');
            expect(wrapper.text()).not.toContain('some other events');
            expect(wrapper.find('.event-list').exists()).toBe(true);
        });

        it('leaves the nearby-areas line as plain text, with nothing to click', async () => {
            const wrapper = await mountEmptyState({ suggestions: 3 });
            expect(wrapper.find('button').exists()).toBe(false);
        });

        it('offers online events when the suggestions are remote', async () => {
            const wrapper = await mountEmptyState({ suggestions: 2, isRemote: true });
            expect(wrapper.text()).toContain('Here are some online events');
        });

        it('still explains itself when there is nothing nearby to suggest', async () => {
            // The blank-page case: no matches, no suggestions, and previously
            // no message either. The intro must not appear over an empty grid.
            const wrapper = await mountEmptyState({ suggestions: 0 });

            expect(wrapper.text()).toContain("Sorry, we couldn't find any events in Los Angeles");
            expect(wrapper.text()).not.toContain('nearby areas');
            expect(wrapper.find('.event-list').exists()).toBe(false);
        });
    });
});
