<template>
    <div class="max-w-screen-5xl mx-auto px-10 md:px-32 py-16">
        <!-- Active Filters -->
        <!-- v-if on hasEvents, not on total: the two disagree when a page
             number outruns the results (a real total, an empty page), and
             the header would then count events beside "we couldn't find
             any". The empty state below owns that case. -->
        <p v-if="hasEvents && events.search_unavailable" class="text-lg text-gray-700 mb-4">Some search features (prices, map pins) are temporarily unavailable.</p>
        <results-header v-if="hasEvents" :total="events.total" :initial-remote-location="searchedRemoteLocation" />

        <!-- Main Content -->
        <event-grid
            v-if="hasEvents"
            :items="events.data"
            :search-id="events.search_id"
            :columns="6"
            :show-location="true"
        />

        <!-- Empty state — this page has no map to fall back to (unlike
             location.vue's SimilarResults), so "here's what's out there
             instead" is just the latest remote/At-Home events, unfiltered
             by whatever this search's own filters were.

             Same shape as SimilarResults so the two empty states read alike:
             name the place, list what narrowed it (and offer to clear
             it), then the suggestions below a clear gap. The old heading
             was a flat "No events match your filters", which was simply
             untrue when no filters were on. -->
        <div v-else class="py-8">
            <NoResultsHeading :message="events.search_unavailable ? 'Search is temporarily unavailable. Please try again in a minute.' : null" />

            <!-- Fetched unfiltered, so under "No exact matches"
                 they need the gap and the "other" wording rather than reading
                 as an answer to it. -->
            <div v-if="fallbackEvents.length" :class="filtered ? 'mt-12' : 'mt-2'">
                <p class="text-xl text-gray-700 leading-tight mb-6">
                    {{ filtered ? 'Here are some other events outside your filters you might be interested in:' : 'Here are some events you might like:' }}
                </p>

                <event-grid
                    :items="fallbackEvents"
                    :columns="6"
                    :show-location="true"
                />
            </div>
        </div>

        <ShowMoreResults
            v-if="hasEvents || events.has_more"
            class="mt-6"
            :shown="events.data.length"
            :total="events.total"
            :has-more="events.has_more"
            :limit-reached="events.limit_reached"
            :loading="loading"
            @more="handleShowMore"
        />
    </div>
</template>

<script setup>
import { ref, computed, watch } from 'vue'
import axios from 'axios'
import EventGrid from '@/GlobalComponents/Grid/event-grid.vue'
import ShowMoreResults from './Components/show-more-results.vue'
import NoResultsHeading from './Components/no-results-heading.vue'
import { useNoResultsFilters } from '@/composables/useNoResultsFilters'
import { useSearchResults } from '@/composables/useSearchResults'
import ResultsHeader from './Components/results-header.vue'

// Shared with the map page's empty state (SimilarResults): whether anything,
// dates included, narrowed this search, so the suggestions can say they're
// outside it.
const { hasAny } = useNoResultsFilters()
// "No exact matches" isn't shown under "search is unavailable", so neither is
// "outside your filters".
const filtered = computed(() => hasAny.value && !events.value?.search_unavailable)

const props = defineProps({
    searchedEvents: {
        type: Object,
        required: true
    },
    // Server-resolved { id, name, slug } for the URL's remoteLocation slug
    // (see ListingsController::buildSearchFilters) — passed straight through
    // to results-header.vue so it can skip its own resolution fetch. See
    // that component for the full reasoning.
    searchedRemoteLocation: {
        type: Object,
        default: null
    }
})

// No map on this page, so no pins to seed.
const { events, loading, hasEvents, handleShowMore } = useSearchResults({
    searchedEvents: props.searchedEvents,
})

const fallbackEvents = ref([])
const imageUrl = computed(() => import.meta.env.VITE_IMAGE_URL)

// Empty-state fallback — "no events match your filters, here's what's out
// there instead." watch (not a one-off onMounted check) so this also covers
// a filter change or page change that lands on zero results after the
// initial load, not just a cold visit that started empty. Fetched once per
// empty spell (guarded so switching between two different empty results —
// e.g. paginating — doesn't refetch the exact same fallback list).
let fallbackFetched = false
watch(hasEvents, (has) => {
    if (has) {
        fallbackFetched = false
        return
    }
    if (fallbackFetched) return
    fallbackFetched = true

    axios.get('/api/events/latest-remote')
        .then((response) => {
            fallbackEvents.value = response.data?.events || []
        })
        .catch((error) => {
            console.error('[search] failed to load fallback events', error)
        })
}, { immediate: true })
</script>