<template>
    <!-- The heading used to hang off similarEvents.length, so a search that
         matched nothing AND had no nearby events to suggest rendered a blank
         page — no explanation at all. It is unconditional now; only the
         suggestions below depend on there being suggestions. -->
    <div class="mt-8">
        <NoResultsHeading map />

        <!-- The suggestions show either way. They are fetched on location
             alone, ignoring the filters and dates, so under "No exact
             matches" they need the clear gap and their own heading rather
             than sitting directly beneath it as an apparent answer to it. -->
        <div v-if="similarEvents.length" :class="hasAny ? 'mt-24' : 'mt-2'">
            <p class="text-xl text-gray-700 leading-tight mb-6">
                {{ suggestionsIntro }}
            </p>

            <EventList
                :show-location="true"
                :items="similarEvents"
                :columns="columns"
                :user="user"
            />
        </div>
    </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'
import EventList from '@/GlobalComponents/Grid/event-grid.vue'
import NoResultsHeading from './no-results-heading.vue'
import { useNoResultsFilters } from '@/composables/useNoResultsFilters'

// Anything that narrowed the search, dates included: the suggestions below
// ignore all of it, so with any on they are "outside your filters".
const { hasAny } = useNoResultsFilters()

// "other … outside your filters" once "No exact matches" is above it; the
// plain version when this heading is the first thing after the apology.
const suggestionsIntro = computed(() => {
  if (isRemote.value) {
    return hasAny.value
      ? 'Here are some other online events outside your filters you might be interested in:'
      : 'Here are some online events you might be interested in:'
  }

  return hasAny.value
    ? 'Here are some other events outside your filters you might be interested in:'
    : 'Here are some events in nearby areas you might be interested in:'
})

const props = defineProps({
  user: {
    type: Object,
    default: null
  },
  columns: {
    type: Number,
    default: 4
  }
})

const similarEvents = ref([])
const isLoading = ref(false)
const error = ref(null)
const isRemote = ref(false)
// Fetch similar events based on location
onMounted(async () => {
  isLoading.value = true
  
  try {
    // Get search parameters from URL
    const params = new URLSearchParams(window.location.search);
    const lat = params.get('lat');
    const lng = params.get('lng');
    
    // Call the similar-by-location endpoint
    const response = await axios.get(`/api/events/similar-by-location?lat=${lat}&lng=${lng}`);
    
    if (response?.data?.events) {
      similarEvents.value = response.data.events;
      
      // Set isRemote flag based on API response
      isRemote.value = response.data.isRemote || false;
    }
  } catch (err) {
    console.error(`Error fetching events:`, err);
    error.value = 'Could not load events';
  } finally {
    isLoading.value = false;
  }
});
</script>
