/**
 * True once the element comes near the screen, and from then on.
 *
 * For maps far down a page while tiles are metered (Jawg: each map that starts
 * counts against a monthly quota; see composables/mapTiles.js), since most
 * visitors leave an event page before scrolling to its map. The map is started
 * only when the visitor gets close to it.
 * The element must already have its height, so nothing moves when it fills.
 *
 * margin: how far ahead of the screen to start (CSS px), so the tiles are
 * usually in place by the time it scrolls into view.
 * A browser without IntersectionObserver gets the map right away, as before,
 * and so does a page being printed (else the print shows an empty box).
 * The element must be there when the component mounts: one rendered later
 * (behind a v-if that turns on afterwards) gets the map at once.
 */
import { ref, onMounted, onBeforeUnmount } from 'vue';

export function useNearViewport(elRef, margin = 200) {
    const near = ref(false);
    let observer = null;

    function show() {
        near.value = true;
        stop();
    }

    function stop() {
        observer?.disconnect();
        observer = null;
        window.removeEventListener('beforeprint', show);
    }

    onMounted(() => {
        if (typeof IntersectionObserver === 'undefined' || !elRef.value) {
            near.value = true;
            return;
        }
        observer = new IntersectionObserver((entries) => {
            if (entries.some((entry) => entry.isIntersecting)) show();
        }, { rootMargin: `${margin}px 0px` });
        observer.observe(elRef.value);
        window.addEventListener('beforeprint', show);
    });

    onBeforeUnmount(stop);

    return near;
}
