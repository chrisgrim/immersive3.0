/**
 * Specs for composables/useNearViewport.js, and for the two maps that use it:
 * the event page and venue page maps start (and so count against the Jawg
 * tile quota) only once the visitor scrolls near them.
 */
import { mount } from '@vue/test-utils';
import { defineComponent, h, ref, nextTick } from 'vue';
import { useNearViewport } from '@/composables/useNearViewport';

vi.mock('leaflet', () => ({ default: { divIcon: vi.fn(() => ({})) } }));
vi.mock('leaflet/dist/leaflet.css', () => ({}));
vi.mock('@vue-leaflet/vue-leaflet', () => ({
    LMap: { name: 'LMap', render() { return h('div', { class: 'l-map-stub' }, this.$slots.default?.()); } },
    LTileLayer: { name: 'LTileLayer', render: () => h('div') },
    LMarker: { name: 'LMarker', render: () => h('div') },
    LCircle: { name: 'LCircle', render: () => h('div') },
}));

import ShowMap from '@/PageComponents/EventShow/show-map.vue';
import VenueMap from '@/PageComponents/EventShow/venue-map.vue';

let observers;

class FakeObserver {
    constructor(callback, options) {
        this.callback = callback;
        this.options = options;
        this.observe = vi.fn();
        this.disconnect = vi.fn();
        observers.push(this);
    }
    fire(isIntersecting) {
        this.callback([{ isIntersecting }]);
    }
}

beforeEach(() => {
    observers = [];
    vi.stubGlobal('IntersectionObserver', FakeObserver);
    // A browser that cannot draw the free map: tiles are metered (Jawg), so maps wait for a scroll.
    vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(null);
});

afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

const Probe = defineComponent({
    setup() {
        const box = ref(null);
        const near = useNearViewport(box, 250);
        return () => h('div', { ref: box }, near.value ? 'near' : 'far');
    },
});

describe('useNearViewport', () => {
    it('stays false until the element comes near, then stays true', async () => {
        const wrapper = mount(Probe);
        expect(wrapper.text()).toBe('far');
        expect(observers).toHaveLength(1);
        expect(observers[0].observe).toHaveBeenCalledWith(wrapper.element);
        expect(observers[0].options.rootMargin).toBe('250px 0px');

        observers[0].fire(false);
        await nextTick();
        expect(wrapper.text()).toBe('far');

        observers[0].fire(true);
        await nextTick();
        expect(wrapper.text()).toBe('near');
        expect(observers[0].disconnect).toHaveBeenCalled();
    });

    it('is true at once without IntersectionObserver', async () => {
        vi.stubGlobal('IntersectionObserver', undefined);
        const wrapper = mount(Probe);
        await nextTick();
        expect(wrapper.text()).toBe('near');
    });

    it('looks 200px ahead by default', () => {
        const Default = defineComponent({
            setup() {
                const box = ref(null);
                useNearViewport(box);
                return () => h('div', { ref: box });
            },
        });
        mount(Default);
        expect(observers[0].options.rootMargin).toBe('200px 0px');
    });

    it('is true at once when there is no element to watch', async () => {
        const NoBox = defineComponent({
            setup() {
                const near = useNearViewport(ref(null));
                return () => h('div', near.value ? 'near' : 'far');
            },
        });
        const wrapper = mount(NoBox);
        await nextTick();
        expect(wrapper.text()).toBe('near');
        expect(observers).toHaveLength(0);
    });

    it('is true when the page is printed, so the print is not an empty box', async () => {
        const wrapper = mount(Probe);
        window.dispatchEvent(new Event('beforeprint'));
        await nextTick();
        expect(wrapper.text()).toBe('near');
        expect(observers[0].disconnect).toHaveBeenCalled();
    });

    it('stops watching when the component goes away', () => {
        const wrapper = mount(Probe);
        wrapper.unmount();
        expect(observers[0].disconnect).toHaveBeenCalled();
    });
});

describe('event page map', () => {
    const event = {
        hasLocation: true,
        location_latlon: [40.7, -74.0],
        location: { hiddenLocationToggle: false, city: 'New York', region: 'NY' },
        remotelocations: [],
    };

    it('makes no map and watches nothing for an event without coordinates', async () => {
        const wrapper = mount(ShowMap, { props: { event: { ...event, location_latlon: null } } });
        await nextTick();
        expect(wrapper.find('.l-map-stub').exists()).toBe(false);
        expect(observers).toHaveLength(0);
    });

    it('shows the address at once but starts the map only near the screen', async () => {
        const wrapper = mount(ShowMap, { props: { event } });
        await nextTick();
        expect(wrapper.text()).toContain('New York');
        expect(wrapper.find('.l-map-stub').exists()).toBe(false);
        // The empty box keeps its height, so nothing jumps when the map arrives.
        const box = observers[0].observe.mock.calls[0][0];
        expect(box.className).toContain('h-[50rem]');

        observers[0].fire(true);
        await nextTick();
        expect(wrapper.find('.l-map-stub').exists()).toBe(true);
    });
});

describe('venue page map', () => {
    it('starts the map only near the screen', async () => {
        const wrapper = mount(VenueMap, { props: { venue: { latitude: '40.7', longitude: '-74.0' } } });
        expect(wrapper.find('.l-map-stub').exists()).toBe(false);
        expect(observers[0].observe).toHaveBeenCalledWith(wrapper.element);

        observers[0].fire(true);
        await nextTick();
        expect(wrapper.find('.l-map-stub').exists()).toBe(true);
    });
});
