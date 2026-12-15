<!--
    The map background for an <l-map>, in place of <l-tile-layer>: free vector
    tiles or Jawg, as composables/mapTiles.js chooses. Renders nothing itself.
-->
<script setup>
import { inject, onMounted, onBeforeUnmount } from 'vue';
import { InjectionKeys } from '@vue-leaflet/vue-leaflet';
import { createBaseTiles } from '@/composables/mapTiles';

const addLayer = inject(InjectionKeys.AddLayerInjection);
const removeLayer = inject(InjectionKeys.RemoveLayerInjection);

let layer = null;
let gone = false;

onMounted(async () => {
    const made = await createBaseTiles();
    if (gone) return;
    layer = { leafletObject: made };
    addLayer(layer);
});

onBeforeUnmount(() => {
    gone = true;
    if (layer) removeLayer(layer);
});
</script>

<template>
    <span style="display: none"></span>
</template>
