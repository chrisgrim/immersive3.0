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

async function mountEmptyState({ suggestions = 1, isRemote = false } = {}) {
    window.axios.get.mockResolvedValue({ data: { events: nearby(suggestions), isRemote } });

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
    // of Finland events, with nothing saying a filter had excluded them.
    describe('when filters or dates narrowed the search', () => {
        it('says there are no exact matches and how to get some', async () => {
            setLocation({ city: 'Finland' });
            window.history.replaceState({}, '', '/index/search?city=Finland&lat=61&lng=25&category=5');
            const text = (await mountEmptyState({ suggestions: 3 })).text();

            expect(text).toContain('No exact matches');
            expect(text).toContain('Try changing or removing some of your search filters or adjusting your search area.');
            expect(text).not.toContain("Sorry, we couldn't find");
        });

        it('counts dates alone as narrowing the search', async () => {
            window.history.replaceState({}, '', '/index/search?city=Los+Angeles&lat=34&lng=-118&start=2026-12-30&end=2027-01-02');
            const text = (await mountEmptyState({ suggestions: 2 })).text();

            expect(text).toContain('No exact matches');
            expect(text).toContain('Other events you might like:');
        });

        it('"removing" clears the filters and dates but keeps the place', async () => {
            window.history.replaceState({}, '', '/index/search?city=Finland&lat=61&lng=25&category=5&category%5B%5D=6&tag%5B0%5D=1&price0=10&start=2026-12-02&end=2026-12-04&page=2');
            setFilters({ categories: [5] });
            const assign = vi.fn();
            const original = window.location;
            Object.defineProperty(window, 'location', { configurable: true, value: { ...original, search: original.search, pathname: original.pathname, assign } });

            const wrapper = await mountEmptyState();
            const link = wrapper.get('button');
            expect(link.text()).toBe('removing');
            await link.trigger('click');

            Object.defineProperty(window, 'location', { configurable: true, value: original });
            expect(assign).toHaveBeenCalledWith('/index/search?city=Finland&lat=61&lng=25&page=1');
        });

        it("keeps saying so while mobile's overlay clears its draft dates", async () => {
            window.history.replaceState({}, '', '/index/search?city=Los+Angeles&lat=34&lng=-118&start=2026-12-30&end=2027-01-02');
            SearchStore.state.dates = { start: null, end: null };
            expect((await mountEmptyState()).text()).toContain('No exact matches');
        });

        it('still fills the column with suggestions rather than leaving it blank', async () => {
            window.history.replaceState({}, '', '/index/search?city=Los+Angeles&lat=34&lng=-118&tag=1');
            const wrapper = await mountEmptyState({ suggestions: 3 });

            expect(wrapper.find('.event-list').exists()).toBe(true);
        });

        it('marks the suggestions as outside the filters, below a clear gap', async () => {
            window.history.replaceState({}, '', '/index/search?city=Los+Angeles&lat=34&lng=-118&tag=1');
            const wrapper = await mountEmptyState({ suggestions: 3 });

            expect(wrapper.text()).toContain('Other events you might like:');
            expect(wrapper.html()).toContain('mt-32');
        });

        // The slider left at its full range puts no price in the address.
        it('counts a real price range but not the default full-range slider', async () => {
            expect((await mountEmptyState()).text()).not.toContain('No exact matches');

            window.history.replaceState({}, '', '/index/search?city=Los+Angeles&lat=34&lng=-118&price0=20&price1=80');
            expect((await mountEmptyState()).text()).toContain('No exact matches');
        });

        // Astra and Fable: the number has to match what "removing" clears.
        it('counts what the server searched: each id once, array forms, a price ceiling alone, and only whole date ranges', async () => {
            window.history.replaceState({}, '', '/index/search?city=Los+Angeles&lat=34&lng=-118&category=7,7&category%5B%5D=8&tag%5B0%5D=3&price1=50&start=2026-12-02&end=2026-12-04');
            setFilters({ categories: [], tags: [], price: [0, 50], maxPrice: 0 });
            // The server reads category[]=8 over the earlier category=7,7, so: one
            // category, one genre, a price, a date range.
            expect((await mountEmptyState()).text()).toContain('You have 4 filters applied.');

            window.history.replaceState({}, '', '/index/search?city=Los+Angeles&lat=34&lng=-118&category%5B%5D=7&category%5B%5D=8&tag=1,2');
            expect((await mountEmptyState()).text()).toContain('You have 4 filters applied.');

            // Astra: an old category[]=7 link with category 8 picked after it searches only 8.
            window.history.replaceState({}, '', '/index/search?city=Los+Angeles&lat=34&lng=-118&category%5B%5D=7&category=8');
            expect((await mountEmptyState()).text()).toContain('You have 1 filter applied.');

            window.history.replaceState({}, '', '/index/search?city=Los+Angeles&lat=34&lng=-118&category=7&start=2026-12-02');
            expect((await mountEmptyState()).text()).toContain('You have 1 filter applied.');
        });
    });

    describe('when nothing is filtered', () => {
        it('offers the nearby events as before, with no "other" and no gap', async () => {
            const wrapper = await mountEmptyState({ suggestions: 3 });

            expect(wrapper.text()).toContain('Nearby events you might like:');
            expect(wrapper.text()).not.toContain('Other events');
            expect(wrapper.find('.event-list').exists()).toBe(true);
        });

        it('leaves the nearby-areas line as plain text, with nothing to click', async () => {
            const wrapper = await mountEmptyState({ suggestions: 3 });
            expect(wrapper.find('button').exists()).toBe(false);
        });

        it('offers online events when the suggestions are remote', async () => {
            const wrapper = await mountEmptyState({ suggestions: 2, isRemote: true });
            expect(wrapper.text()).toContain('Online events you might like:');
        });

        it('still explains itself when there is nothing nearby to suggest', async () => {
            // The blank-page case: no matches, no suggestions, and previously
            // no message either. The intro must not appear over an empty grid.
            const wrapper = await mountEmptyState({ suggestions: 0 });

            expect(wrapper.text()).toContain("Sorry, we couldn't find any events in Los Angeles");
            expect(wrapper.text()).not.toContain('Nearby events');
            expect(wrapper.find('.event-list').exists()).toBe(false);
        });
    });
});
