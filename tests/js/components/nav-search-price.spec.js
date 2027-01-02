/**
 * Applying a price limit from the filter panel, on both navs.
 *
 * Live report (Chris, Jan 2, 2027): after a city search the first Apply
 * seemed to do nothing. The results were filtered, but the store forgot there
 * was a limit, so the slider went back to the top and nothing said
 * "filtered by price". The second Apply stuck.
 */
import { mount, flushPromises } from '@vue/test-utils';
import { vi } from 'vitest';
import NavSearch from '@/PageComponents/Nav/nav-search.vue';
import NavSearchMobile from '@/PageComponents/Nav/nav-search-mobile.vue';
import SearchStore from '@/Stores/SearchStore.vue';
import axios from 'axios';

vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn(() => Promise.resolve({ data: {} })) } }));
vi.mock('@/composables/useSavedSearches', () => ({ saveSearch: vi.fn(() => Promise.resolve()) }));

const CITY = '?city=San+Francisco%2C+CA&lat=37.77&lng=-122.41&searchType=inPerson&live=false';

let wrapper;
let push;

beforeEach(() => {
    Object.defineProperty(window, 'location', {
        configurable: true,
        writable: true,
        value: { pathname: '/index/search', search: CITY, href: '' },
    });
    push = vi.spyOn(window.history, 'pushState').mockImplementation((state, title, url) => {
        window.location.search = url.slice(url.indexOf('?'));
    });
    axios.get.mockReset();
    axios.get.mockResolvedValue({ data: { data: [], total: 0, city: 'San Francisco, CA', lat: 37.77, lng: -122.41, live: false, maxPrice: 1000 } });
    window.Laravel = { user: null };
});

afterEach(() => {
    wrapper.unmount();
    push.mockRestore();
});

const requested = () => new URLSearchParams(axios.get.mock.calls.at(-1)[0].split('?')[1]);

describe.each([['desktop', NavSearch], ['mobile', NavSearchMobile]])('price filter on the %s nav', (name, Nav) => {
    const apply = async (price) => {
        await wrapper.vm.handleFilterUpdate({ ...SearchStore.state.filters, price, searchingByPrice: true });
        await flushPromises();
    };

    beforeEach(() => {
        wrapper = mount(Nav, {
            props: { maxPrice: 1000 },
            global: { stubs: { SearchLocation: true, SearchEvent: true, SearchAtHome: true, Filters: true, VueDatePicker: true } },
        });
        SearchStore.updateState({ filters: { categories: [], tags: [], price: [0, 1000], maxPrice: 1000, searchingByPrice: false, atHome: false } });
    });

    it('remembers a maximum the first time it is applied', async () => {
        await apply([0, 107]);

        expect(requested().get('price1')).toBe('107');
        expect(SearchStore.state.filters.searchingByPrice).toBe(true);
        expect(SearchStore.state.filters.price).toEqual([0, 107]);
    });

    it('remembers a minimum the first time it is applied', async () => {
        await apply([50, 1000]);

        expect(requested().get('price0')).toBe('50');
        expect(requested().has('price1')).toBe(false);
        expect(SearchStore.state.filters.searchingByPrice).toBe(true);
        expect(SearchStore.state.filters.price[0]).toBe(50);
    });

    it('lets go of the limit when both handles go back to the ends', async () => {
        await apply([20, 107]);
        await apply([0, 1000]);

        expect(requested().has('price0')).toBe(false);
        expect(requested().has('price1')).toBe(false);
        expect(SearchStore.state.filters.searchingByPrice).toBe(false);
        expect(SearchStore.state.filters.price).toEqual([0, 1000]);
    });
});
