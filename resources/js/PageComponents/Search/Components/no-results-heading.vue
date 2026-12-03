<template>
    <!-- Both empty states (the map page's SimilarResults and the no-map page)
         open with this. When filters or dates narrowed the search, it says so
         plainly and "removing" clears them all in one click; otherwise it names
         the place that came back empty, as before. -->
    <div>
        <template v-if="message">
            <h2 class="text-2.5xl text-black font-medium">{{ message }}</h2>
        </template>

        <template v-else-if="hasAny">
            <h2 class="text-2.5xl text-black font-medium">No exact matches</h2>
            <p class="text-xl text-gray-700 mt-2 leading-tight">
                <template v-if="count">You have {{ count }} {{ count === 1 ? 'filter' : 'filters' }} applied. </template>Try changing or
                <button
                    type="button"
                    @click="clearAll"
                    class="underline underline-offset-4 decoration-gray-400 hover:text-black hover:decoration-current focus-visible:text-black focus-visible:outline-none">removing</button>
                some of your search filters{{ map ? ' or adjusting your search area' : '' }}.
            </p>
        </template>

        <h2 v-else class="text-2.5xl text-black font-medium">
            {{ ['Sorry, we couldn\'t find any events', context].filter(Boolean).join(' ') }}
        </h2>
    </div>
</template>

<script setup>
import { useSearchContext } from '@/composables/useSearchContext'
import { useNoResultsFilters } from '@/composables/useNoResultsFilters'

defineProps({
    // Overrides everything, e.g. "Search is temporarily unavailable…".
    message: { type: String, default: null },
    // A map search, where moving the map is the other way out.
    map: { type: Boolean, default: false },
})

const { context } = useSearchContext()
const { hasAny, count, clearAll } = useNoResultsFilters()
</script>
