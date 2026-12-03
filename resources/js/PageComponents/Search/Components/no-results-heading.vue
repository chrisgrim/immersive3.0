<template>
    <!-- Both empty states (the map page's SimilarResults and the no-map page)
         open with this, so they say the same thing the same way. When
         something narrowed the search, it says what, so the suggestions below
         can't be mistaken for an answer to it (Kathryn's report: "we didn't
         find any events in Finland" over a row of Finland events, with the
         category that excluded them never mentioned). -->
    <div>
        <h2 class="text-2.5xl text-black font-medium">
            {{ heading }}
        </h2>

        <template v-if="hasAny && !message">
            <div class="mt-3">
                <p v-for="line in lines" :key="line.label" class="text-xl text-gray-700 leading-snug">
                    {{ line.label }}: <span class="text-black">{{ line.value || '…' }}</span>
                </p>
            </div>
            <button
                type="button"
                @click="clearAll"
                class="text-xl text-gray-700 mt-3 leading-tight underline underline-offset-4 decoration-gray-400 hover:text-black hover:decoration-current focus-visible:text-black focus-visible:outline-none">
                Clear all filters?
            </button>
        </template>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import { useSearchContext } from '@/composables/useSearchContext'
import { useNoResultsFilters } from '@/composables/useNoResultsFilters'

const props = defineProps({
    // Overrides the sentence, e.g. "Search is temporarily unavailable…".
    message: { type: String, default: null },
})

const { context } = useSearchContext()
const { lines, hasAny, clearAll, loadNames } = useNoResultsFilters()
loadNames()

const heading = computed(() => {
    if (props.message) return props.message
    const where = context.value ? ` ${context.value}` : ''
    return hasAny.value
        ? `We didn't find any events${where} matching your filters:`
        : `Sorry, we couldn't find any events${where}`
})
</script>
