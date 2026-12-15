/**
 * The map background (streets, water, parks) under every Leaflet map on the site.
 *
 * MAP_TILES picks where it comes from:
 * - 'openfreemap': OpenFreeMap vector tiles, free with no monthly limit, drawn
 *   by the browser (MapLibre) in our own style (resources/data/map-style.json,
 *   their 'liberty' style recoloured to look like Jawg Sunny).
 * - 'jawg': Jawg Sunny picture tiles, the look we had until 2026-12-14; each map
 *   counts against a monthly quota (75% used in Nov/Dec 2026 as traffic doubled).
 * To switch back, set it to 'jawg' and deploy. A browser that cannot draw
 * (no WebGL), or where loading or starting the free map fails, gets Jawg.
 */
import L from 'leaflet';

export const MAP_TILES = 'openfreemap';

// Leaflet takes a map's zoom limit from its tile layer (18 by default for
// picture tiles), and the maps here set none of their own: the free layer
// carries the same limit, or + never stops and fitBounds on two pins at one
// address zooms to Infinity.
const MAX_ZOOM = 18;

const JAWG_URL = 'https://{s}.tile.jawg.io/jawg-sunny/{z}/{x}/{y}{r}.png?access-token=5Pwt4rF8iefMU4hIcRqZJ0GXPqWi5l4NVjEn4owEBKOdGyuJVARXbYTBDO2or3cU';
const JAWG_ATTRIBUTION = '<a href="http://jawg.io" title="Tiles Courtesy of Jawg Maps" target="_blank">&copy; <b>Jawg</b>Maps</a> &copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors';

let canDraw = null;
let VectorLayer = null;

function report(error) {
    window.Sentry?.captureException?.(error);
}

function browserCanDraw() {
    if (canDraw === null) {
        try {
            const canvas = document.createElement('canvas');
            const gl = canvas.getContext('webgl2') || canvas.getContext('webgl');
            canDraw = !!gl;
            // Give the test context back at once: browsers allow only a few.
            gl?.getExtension('WEBGL_lose_context')?.loseContext();
        } catch {
            canDraw = false;
        }
    }
    return canDraw;
}

function source() {
    return MAP_TILES === 'openfreemap' && browserCanDraw() ? 'openfreemap' : 'jawg';
}

function jawgLayer() {
    return L.tileLayer(JAWG_URL, { attribution: JAWG_ATTRIBUTION, maxZoom: MAX_ZOOM });
}

/**
 * The plugin's layer, made safe for this site:
 * - if MapLibre cannot start on this map (no WebGL context after all), or the
 *   free map cannot be downloaded before it first draws, Jawg is put in its
 *   place instead of a blank grey box;
 * - it measures itself again whenever Leaflet's map is resized;
 * - its frame-later updates do nothing once the map is gone (a map taken down
 *   right after a zoom or resize, as the search page does when swapping views,
 *   would otherwise read a removed map: the same kind of error as EI-VUE-1M).
 */
function vectorLayerClass(MaplibreGL) {
    const base = MaplibreGL.prototype;
    const live = (layer) => !!(layer._map && layer._glMap);
    return MaplibreGL.extend({
        onAdd(map) {
            try {
                base.onAdd.call(this, map);
                // Leaflet reads a zoom limit only from picture tile layers by itself.
                map._addZoomLimit(this);
            } catch (error) {
                report(error);
                this._fallBack(map);
                return;
            }
            // OpenFreeMap down or blocked: MapLibre starts fine, then reports the failed
            // download as an event. Anything failing before the first full drawing
            // means a blank map, so Jawg takes over. Later single-tile hiccups are left
            // alone. Not sent to Sentry: an outage would send one per page view.
            const glMap = this._glMap;
            glMap.once('load', () => { this._drawn = true; });
            glMap.on('error', (event) => {
                if (this._drawn || this._failing) return;
                // Decided now: MapLibre counts a failed download as loaded, so a 'load'
                // that follows must not cancel this.
                this._failing = true;
                console.warn('Free map failed to load; using Jawg instead.', event?.error);
                // Not from inside MapLibre's own event: take it down a moment later.
                setTimeout(() => {
                    if (this._map === map && this._glMap === glMap) this._fallBack(map);
                }, 0);
            });
        },
        /** Puts Jawg where the free map could not start or load, and frees what the free map holds. */
        _fallBack(map) {
            // Leaflet hooked the layer's zoom and move handlers up before onAdd; take them off.
            map.off(base.getEvents.call(this), this);
            if (map._proxy) L.DomEvent.off(map._proxy, L.DomUtil.TRANSITION_END, this._transitionEnd, this);
            map._removeZoomLimit?.(this);
            try {
                this._glMap?.remove();
            } catch {
                // Already broken; nothing more to free.
            }
            this._glMap = null;
            this._container?.remove();
            this._container = null;
            this._fallback = jawgLayer().addTo(map);
        },
        onRemove(map) {
            if (this._fallback) {
                map.removeLayer(this._fallback);
                this._fallback = null;
                return;
            }
            map._removeZoomLimit(this);
            if (this._glMap) base.onRemove.call(this, map);
        },
        _update(e) {
            if (live(this)) base._update.call(this, e);
        },
        _zoomEnd(e) {
            if (live(this)) base._zoomEnd.call(this, e);
        },
        _resize(e) {
            this._sizeChanged = true;
            this._transitionEnd(e);
        },
        _transitionEnd(e) {
            L.Util.requestAnimFrame(() => {
                if (!live(this)) return;
                const map = this._map;
                const zoom = map.getZoom();
                const center = map.getCenter();
                const offset = map.latLngToContainerPoint(map.getBounds().getNorthWest());
                this._resizeContainer();
                // The plugin leaves the size to MapLibre's own watcher, which skips its
                // first call and is late: a map shown after starting hidden, or resized,
                // kept a stale canvas size. Measure now (after a resize only, not every zoom).
                if (this._sizeChanged) {
                    this._sizeChanged = false;
                    this._glMap.resize();
                }
                L.DomUtil.setTransform(this._glMap._actualCanvas, offset, 1);
                this._glMap.once('moveend', () => this._zoomEnd());
                this._glMap.jumpTo({ center, zoom: zoom - 1 });
            });
        },
    });
}

/** True when each map started costs quota, so a map far down a page should wait to be scrolled near. */
export function tilesAreMetered() {
    return source() === 'jawg';
}

/** The background layer, ready to add to a Leaflet map. Loads MapLibre only when it is used. */
export async function createBaseTiles() {
    if (source() === 'jawg') return jawgLayer();
    try {
        const [{ MaplibreGL }, { default: style }] = await Promise.all([
            import('@maplibre/maplibre-gl-leaflet'),
            import('../../data/map-style.json'),
            import('maplibre-gl/dist/maplibre-gl.css'),
        ]);
        VectorLayer ??= vectorLayerClass(MaplibreGL);
        // Attribution comes from the tiles' own description (OpenFreeMap, OpenMapTiles, OpenStreetMap).
        return new VectorLayer({ style, maxZoom: MAX_ZOOM });
    } catch (error) {
        // The free map's code would not load (offline, or an old page after a deploy).
        report(error);
        return jawgLayer();
    }
}

/**
 * Adds the background to a map made in code (L.map). Returns the layer, or
 * null when the map was taken down while MapLibre was still loading. Never throws.
 */
export async function addBaseTiles(map) {
    const layer = await createBaseTiles();
    if (!map || !map._mapPane) return null;
    return layer.addTo(map);
}
