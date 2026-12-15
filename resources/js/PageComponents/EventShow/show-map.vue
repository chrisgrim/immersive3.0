<template>
    <section
        id="location"
        class="py-16 border-b border-neutral-200">
        <template v-if="event.hasLocation">
            <h2 class="text-4xl font-medium text-black mb-8">Location</h2>
            <div v-if="event.location.hiddenLocationToggle">
                <a 
                    rel="noreferrer" 
                    target="_blank" 
                    class="text-3xl md:text-2xl text-[#222222] hover:text-neutral-700 transition-colors"
                    :href="`http://maps.google.com/maps?q=${location.city?location.city:''},+${location.region?location.region:''}`">
                    <p class="font-medium mb-2 underline" v-if="event.location.venue">{{ event.location.venue }}</p>
                    <p class="mb-2"><span v-if="event.location.city">{{ event.location.city }},</span> <span v-if="event.location.region">{{ event.location.region }}</span></p>
                    <p>{{ event.location.hiddenLocation }}</p>
                </a>
            </div>
            <div v-else>
                <a 
                    rel="noreferrer" 
                    target="_blank" 
                    class="text-3xl md:text-2xl text-[#222222] hover:text-neutral-700 transition-colors"
                    :href="`http://maps.google.com/maps?q=${location.home?location.home:''}+${location.street?location.street:''},+${location.city?location.city:''},+${location.region?location.region:''}`">
                    <p class="font-medium mb-2 underline" v-if="event.location.venue">{{ event.location.venue }}</p>
                    <p class="mb-2">
                        <template v-if="location.home === location.street">
                            {{ location.home }}
                        </template>
                        <template v-else>
                            {{ location.home }} {{ location.street }}
                        </template>
                        {{ location.city }}
                    </p>
                    <p>{{ location.region }} {{ location.country }} {{ location.postal_code }}</p>
                </a>
            </div>
            <div class="mt-8">
                <template v-if="center">
                    <div ref="mapBox" class="w-full h-[50rem] rounded-2xl overflow-hidden bg-neutral-100">
                        <!-- With metered tiles, started only near the screen (composables/mapTiles.js). -->
                        <l-map 
                            v-if="mapNear"
                            :zoom="zoom" 
                            :center="center" 
                            :options="{ scrollWheelZoom: false, zoomControl: true }">
                            <map-tiles />
                            <!-- A secret location gets an area, not a pin on the door. -->
                            <l-circle
                                v-if="event.location.hiddenLocationToggle"
                                :lat-lng="center"
                                :radius="800"
                                color="#222222"
                                fill-color="#222222"
                                :fill-opacity="0.15"
                                :weight="2" />
                            <l-marker 
                                v-else
                                :icon="icon"
                                :lat-lng="center">
                            </l-marker>
                        </l-map>
                    </div>  
                </template>
            </div>
        </template>
        <template v-else>
            <h2 class="text-2xl font-medium text-black mb-8">What you will need</h2>
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-8 mb-8">
                <div 
                    v-for="remote in event.remotelocations"
                    :key="remote.id"
                    class="border-2 border-[#222222] p-6 rounded-2xl hover:bg-neutral-50 transition-all duration-200">
                    <h4 class="text-lg font-medium text-black mb-4">{{ remote.name }}</h4>
                    <p class="text-[#222222]">{{ remote.description }}</p>
                </div>
            </div>
            <div 
                v-if="event.remote_description"
                class="border-2 border-[#222222] p-6 rounded-2xl hover:bg-neutral-50 transition-all duration-200 max-w-3xl">
                <h4 class="text-lg font-medium text-black mb-4">Additional Instructions</h4>
                <p class="text-[#222222] whitespace-pre-wrap">{{ event.remote_description }}</p>
            </div>
        </template>
    </section>
</template>

<script setup>
import 'leaflet/dist/leaflet.css';
import L from 'leaflet';
import { LMap, LMarker, LCircle } from "@vue-leaflet/vue-leaflet";
import MapTiles from '@/GlobalComponents/map-tiles.vue';
import { ref, onMounted } from 'vue';
import { useNearViewport } from '@/composables/useNearViewport';
import { tilesAreMetered } from '@/composables/mapTiles';

const props = defineProps({
    event: {
        type: Object,
        required: true
    }
});

const zoom = ref(13);
const center = ref(props.event.location_latlon);
const location = ref(initializeLocationObject());
const mapBox = ref(null);
// Free tiles load with the page; metered ones (Jawg) wait until the visitor scrolls near.
const mapNear = tilesAreMetered() ? useNearViewport(mapBox) : ref(true);

const icon = L.divIcon({
    className: 'custom-div-icon',
    html: `
        <div style="position: relative; width: 30px; height: 30px;">
            <div style="
                position: absolute;
                top: 50%;
                left: 50%;
                transform: translate(-50%, -50%);
                width: 20px;
                height: 20px;
                background: #222222;
                border: 3.5px solid white;
                border-radius: 50%;
                box-shadow: 0 0 0 5px #222222;
            "></div>
            <div style="
                position: absolute;
                top: 50%;
                left: 50%;
                transform: translate(-50%, -50%);
                width: 40px;
                height: 40px;
                background: rgba(34, 34, 34, 0.35);
                border-radius: 50%;
                animation: markerPulse 2s infinite;
            "></div>
        </div>
        <style>
            @keyframes markerPulse {
                0% {
                    transform: translate(-50%, -50%) scale(1);
                    opacity: 1;
                }
                100% {
                    transform: translate(-50%, -50%) scale(3);
                    opacity: 0;
                }
            }
        </style>
    `,
    iconSize: [30, 30],
    iconAnchor: [15, 15]
});


function initializeLocationObject() {
    return {
        home: '',
        street: '',
        city: '',
        region: '',
        country: '',
        postal_code: ''
    }
}

onMounted(() => {
    Object.assign(location.value, props.event.location);
});
</script>

<style>
.leaflet-left {
    right: 3rem !important;
    left: auto !important;
}
.leaflet-top {
    top: 2rem;
}
.leaflet-bar {
    border: none !important;
    margin: 0 !important;
    border-radius: 1rem;
    overflow: hidden;
    box-shadow: 0 2px 16px rgb(0 0 0 / 12%) !important;
}
.leaflet-touch .leaflet-bar a {
    width: 40px;
    height: 40px;
    line-height: 40px;
}
.leaflet-control-attribution {
    @apply !hidden;
}
.leaflet-container {
    @apply !font-sans;
}
.leaflet-pane {
    z-index: 20 !important;
}
@media (max-width: 768px) {
    .leaflet-control-container {
        display: none !important;
    }
}
</style>