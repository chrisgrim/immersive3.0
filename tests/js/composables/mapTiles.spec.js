/**
 * Specs for composables/mapTiles.js: which map background the site uses, and
 * that the event page map waits for a scroll only when tiles are metered.
 */
import { mount } from '@vue/test-utils';
import { h, nextTick } from 'vue';

const tileLayer = vi.fn((url, options) => ({ kind: 'raster', url, options, addTo: vi.fn(function () { return this; }) }));
vi.mock('leaflet', () => ({ default: {
    divIcon: vi.fn(() => ({})),
    tileLayer,
    Util: { requestAnimFrame: (fn, context) => requestAnimationFrame(fn.bind(context)) },
    DomUtil: { TRANSITION_END: 'transitionend', setTransform() {} },
    DomEvent: { off() {} },
} }));
vi.mock('leaflet/dist/leaflet.css', () => ({}));
vi.mock('maplibre-gl/dist/maplibre-gl.css', () => ({}));
// A stand-in for the plugin's layer class: its onAdd can be made to fail like
// a browser that refuses a WebGL context.
const made = [];
let glFails = false;
class FakeGL {
    constructor(options) { this.options = options; this.kind = 'vector'; made.push(this); }
    onAdd() {
        if (glFails) throw new Error('no WebGL context');
        this._map = {};
        const handlers = {};
        this._glMap = {
            remove: vi.fn(),
            on(name, fn) { (handlers[name] ||= []).push(fn); },
            once(name, fn) { (handlers[name] ||= []).push(fn); },
            fire(name, event) { (handlers[name] || []).forEach((fn) => fn(event)); },
        };
    }
    onRemove() {}
    getEvents() { return { move: () => {} }; }
    _update() {}
    _zoomEnd() {}
    _resizeContainer() {}
    addTo(map) { this.onAdd(map); return this; }
}
FakeGL.extend = (props) => {
    class Sub extends FakeGL {}
    Object.assign(Sub.prototype, props);
    return Sub;
};
vi.mock('@maplibre/maplibre-gl-leaflet', () => ({ MaplibreGL: FakeGL }));
vi.mock('@vue-leaflet/vue-leaflet', () => ({
    LMap: { name: 'LMap', render() { return h('div', { class: 'l-map-stub' }, this.$slots.default?.()); } },
    LMarker: { name: 'LMarker', render: () => h('div') },
    LCircle: { name: 'LCircle', render: () => h('div') },
}));

function browserDraws(yes) {
    vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockImplementation(() => (yes ? { getExtension: () => ({ loseContext() {} }) } : null));
}

async function freshModule() {
    vi.resetModules();
    return import('@/composables/mapTiles');
}

afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    tileLayer.mockClear();
    made.length = 0;
    glFails = false;
});

describe('mapTiles', () => {
    it('uses the free vector tiles in our own style when the browser can draw', async () => {
        browserDraws(true);
        const tiles = await freshModule();
        expect(tiles.MAP_TILES).toBe('openfreemap');
        expect(tiles.tilesAreMetered()).toBe(false);

        const layer = await tiles.createBaseTiles();
        expect(layer.kind).toBe('vector');
        const { style, maxZoom } = made[0].options;
        expect(style.sources.openmaptiles.url).toBe('https://tiles.openfreemap.org/planet');
        expect(style.layers.find((l) => l.id === 'background').paint['background-color']).toBe('#f8f4f0');
        // Asked for: no road number signs, no dotted county lines.
        expect(style.layers.some((l) => /shield/.test(l.id) || l.id === 'boundary_3')).toBe(false);
        expect(maxZoom).toBe(18);
        expect(tileLayer).not.toHaveBeenCalled();
    });

    it('gives the map the same zoom limit picture tiles had', async () => {
        browserDraws(true);
        const tiles = await freshModule();
        const map = { _mapPane: {}, _addZoomLimit: vi.fn(), _removeZoomLimit: vi.fn() };
        const layer = await tiles.addBaseTiles(map);
        expect(map._addZoomLimit).toHaveBeenCalledWith(layer);
        layer.onRemove(map);
        expect(map._removeZoomLimit).toHaveBeenCalledWith(layer);
    });

    it('puts Jawg in its place when the free map cannot start on this map', async () => {
        browserDraws(true);
        glFails = true;
        const tiles = await freshModule();
        const map = { _mapPane: {}, _addZoomLimit: vi.fn(), removeLayer: vi.fn(), off: vi.fn() };
        const layer = await tiles.addBaseTiles(map);
        expect(tileLayer.mock.calls[0][0]).toContain('tile.jawg.io');
        const fallback = tileLayer.mock.results[0].value;
        expect(fallback.addTo).toHaveBeenCalledWith(map);
        // Leaflet hooks the handlers up before onAdd; the failed layer takes them off again.
        expect(map.off).toHaveBeenCalledWith(expect.objectContaining({ move: expect.any(Function) }), layer);
        layer.onRemove(map);
        expect(map.removeLayer).toHaveBeenCalledWith(fallback);
    });

    it('puts Jawg in its place when the free map cannot be downloaded', async () => {
        vi.spyOn(console, 'warn').mockImplementation(() => {});
        browserDraws(true);
        const tiles = await freshModule();
        const map = { _mapPane: {}, _addZoomLimit: vi.fn(), _removeZoomLimit: vi.fn(), off: vi.fn() };
        const layer = await tiles.addBaseTiles(map);
        layer._map = map;
        const glMap = layer._glMap;

        glMap.fire('error', { error: new Error('tiles.openfreemap.org: 503') });
        // MapLibre counts a failed download as loaded: the 'load' that follows must not cancel the switch.
        glMap.fire('load');
        glMap.fire('error', { error: new Error('again') });
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(tileLayer).toHaveBeenCalledTimes(1);

        expect(glMap.remove).toHaveBeenCalled();
        expect(map._removeZoomLimit).toHaveBeenCalledWith(layer);
        expect(tileLayer.mock.results[0].value.addTo).toHaveBeenCalledWith(map);
    });

    it('keeps the free map for a single failed tile after it has drawn', async () => {
        browserDraws(true);
        const tiles = await freshModule();
        const map = { _mapPane: {}, _addZoomLimit: vi.fn(), off: vi.fn() };
        const layer = await tiles.addBaseTiles(map);
        layer._map = map;
        layer._glMap.fire('load');
        layer._glMap.fire('error', { error: new Error('one tile 404') });
        await new Promise((resolve) => setTimeout(resolve, 0));
        expect(tileLayer).not.toHaveBeenCalled();
        expect(layer._glMap).not.toBeNull();
    });

    it('ignores updates that arrive after the map is gone', async () => {
        browserDraws(true);
        const tiles = await freshModule();
        const layer = await tiles.createBaseTiles();
        const update = vi.spyOn(FakeGL.prototype, '_update');
        layer._map = null;
        layer._update();
        layer._zoomEnd();
        expect(update).not.toHaveBeenCalled();

        // A zoom or resize that ends just as the map is taken down: its next-frame work does nothing.
        const frames = [];
        vi.stubGlobal('requestAnimationFrame', (fn) => frames.push(fn));
        layer._resize();
        expect(() => frames.forEach((fn) => fn())).not.toThrow();
    });

    it('uses Jawg when the free map code will not load', async () => {
        browserDraws(true);
        vi.resetModules();
        vi.doMock('@maplibre/maplibre-gl-leaflet', () => { throw new Error('chunk gone'); });
        try {
            const tiles = await import('@/composables/mapTiles');
            const layer = await tiles.createBaseTiles();
            expect(layer.kind).toBe('raster');
        } finally {
            // Back to the stand-in for the tests after this one.
            vi.doMock('@maplibre/maplibre-gl-leaflet', () => ({ MaplibreGL: FakeGL }));
        }
    });

    it('falls back to Jawg, metered, when the browser cannot draw', async () => {
        browserDraws(false);
        const tiles = await freshModule();
        expect(tiles.tilesAreMetered()).toBe(true);
        const layer = await tiles.createBaseTiles();
        expect(layer.kind).toBe('raster');
        expect(tileLayer.mock.calls[0][0]).toContain('tile.jawg.io/jawg-sunny');
        expect(tileLayer.mock.calls[0][1].maxZoom).toBe(18);
        expect(made).toHaveLength(0);
    });

    it('adds the background to a live map, and not to one already taken down', async () => {
        browserDraws(true);
        const tiles = await freshModule();
        const live = { _mapPane: {}, _addZoomLimit: vi.fn() };
        const layer = await tiles.addBaseTiles(live);
        expect(layer).toBe(made[0]);
        expect(live._addZoomLimit).toHaveBeenCalledWith(layer);

        expect(await tiles.addBaseTiles({})).toBeNull();
    });
});

describe('event page map with free tiles', () => {
    it('starts with the page, without waiting for a scroll', async () => {
        browserDraws(true);
        vi.resetModules();
        const observe = vi.fn();
        vi.stubGlobal('IntersectionObserver', class { observe = observe; disconnect() {} });
        const { default: ShowMap } = await import('@/PageComponents/EventShow/show-map.vue');
        const wrapper = mount(ShowMap, { props: { event: {
            hasLocation: true,
            location_latlon: [40.7, -74.0],
            location: { hiddenLocationToggle: false, city: 'New York' },
            remotelocations: [],
        } } });
        await nextTick();
        expect(wrapper.find('.l-map-stub').exists()).toBe(true);
        expect(observe).not.toHaveBeenCalled();
    });
});
