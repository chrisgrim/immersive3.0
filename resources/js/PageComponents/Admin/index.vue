<template>
    <!-- With the menu beside the screen (lg), the two scroll on their own under
         the 8rem nav: the menu is taller than most windows, and scrolling the
         page to reach its end used to carry the open screen off with it. -->
    <div class="relative text-1xl font-medium w-full h-full lg:h-[calc(100vh-8rem)] flex flex-col">
        <!-- Main Content Area -->
        <div class="flex-1 min-h-0 flex overflow-hidden">
            <div class="w-full flex flex-1 flex-col md:flex-row">
                <!-- Navigation Sidebar -->
                <div 
                    class="flex-shrink-0 overflow-y-auto border-r border-gray-200 w-full lg:w-[31rem] lg:block" 
                    :class="{ 'hidden': currentView }">
                    <a href="/" class="flex md:hidden items-center h-28 flex items-center p-10 border-b border-gray-200">
                        <img src="/storage/website-files/Everything_Immersive_logo_Short.png" alt="EI" class="w-12 h-12" />
                    </a>

                    <div class="p-8 space-y-6">
                        <!-- Approval Section -->
                        <div class="nav-section">
                            <h2 class="text-4xl font-medium mb-6">Approval Queue</h2>
                            <ul class="space-y-2">
                                <li>
                                    <a @click="handleNavigation('approve-events')" 
                                       :class="['nav-link', currentView === 'approve-events' ? 'bg-blue-50 text-blue-600' : '']"
                                    >
                                        <div class="flex items-center justify-between">
                                            <span>Events</span>
                                            <span v-if="counts.events > 0" 
                                                  class="bg-red-500 text-white text-sm px-2 py-1 rounded-full">
                                                {{ counts.events }}
                                            </span>
                                        </div>
                                    </a>
                                </li>
                                <li>
                                    <a @click="handleNavigation('approve-organizers')" 
                                       :class="['nav-link', currentView === 'approve-organizers' ? 'bg-blue-50 text-blue-600' : '']"
                                    >
                                        <div class="flex items-center justify-between">
                                            <span>Organizers</span>
                                            <span v-if="counts.organizers > 0" 
                                                  class="bg-red-500 text-white text-sm px-2 py-1 rounded-full">
                                                {{ counts.organizers }}
                                            </span>
                                        </div>
                                    </a>
                                </li>
                                <li>
                                    <a @click="handleNavigation('approve-communities')" 
                                       :class="['nav-link', currentView === 'approve-communities' ? 'bg-blue-50 text-blue-600' : '']"
                                    >
                                        <div class="flex items-center justify-between">
                                            <span>Communities</span>
                                            <span v-if="counts.communities > 0" 
                                                  class="bg-red-500 text-white text-sm px-2 py-1 rounded-full">
                                                {{ counts.communities }}
                                            </span>
                                        </div>
                                    </a>
                                </li>
                                <li>
                                    <a @click="handleNavigation('approve-venues')"
                                       :class="['nav-link', currentView === 'approve-venues' ? 'bg-blue-50 text-blue-600' : '']"
                                    >
                                        <div class="flex items-center justify-between">
                                            <span>Venues</span>
                                            <span v-if="counts.venues > 0"
                                                  class="bg-red-500 text-white text-sm px-2 py-1 rounded-full">
                                                {{ counts.venues }}
                                            </span>
                                        </div>
                                    </a>
                                </li>
                                <li>
                                    <a @click="handleNavigation('approve-collections')"
                                       :class="['nav-link', currentView === 'approve-collections' ? 'bg-blue-50 text-blue-600' : '']"
                                    >
                                        <div class="flex items-center justify-between">
                                            <span>Festivals</span>
                                            <span v-if="counts.collections > 0"
                                                  class="bg-red-500 text-white text-sm px-2 py-1 rounded-full">
                                                {{ counts.collections }}
                                            </span>
                                        </div>
                                    </a>
                                </li>
                                <li>
                                    <a @click="handleNavigation('approve-requests')"
                                       :class="['nav-link', currentView === 'approve-requests' ? 'bg-blue-50 text-blue-600' : '']"
                                    >
                                        <div class="flex items-center justify-between">
                                            <span>Requests</span>
                                            <span v-if="counts.requests > 0"
                                                  class="bg-red-500 text-white text-sm px-2 py-1 rounded-full">
                                                {{ counts.requests }}
                                            </span>
                                        </div>
                                    </a>
                                </li>
                            </ul>
                        </div>

                        <!-- AI crawler: Worker's drafts, waiting for a moderator to check and submit -->
                        <div class="nav-section">
                            <h2 class="text-4xl font-medium mb-6">AI crawler</h2>
                            <ul class="space-y-2">
                                <li>
                                    <a @click="handleNavigation('crawler-events')"
                                       :class="['nav-link', currentView === 'crawler-events' ? 'bg-blue-50 text-blue-600' : '']"
                                    >
                                        <div class="flex items-center justify-between">
                                            <span>Drafts</span>
                                            <span v-if="counts.crawler > 0"
                                                  class="bg-red-500 text-white text-sm px-2 py-1 rounded-full">
                                                {{ counts.crawler }}
                                            </span>
                                        </div>
                                    </a>
                                </li>
                            </ul>
                        </div>

                        <!-- Management Section -->
                        <div class="nav-section">
                            <h2 class="text-4xl font-medium mb-6">Management</h2>
                            <ul class="space-y-2">
                                <li><a @click="handleNavigation('manage-events')" :class="['nav-link', currentView === 'manage-events' ? 'bg-blue-50 text-blue-600' : '']">Events</a></li>
                                <li><a @click="handleNavigation('manage-users')" :class="['nav-link', currentView === 'manage-users' ? 'bg-blue-50 text-blue-600' : '']">Users</a></li>
                                <li><a @click="handleNavigation('manage-organizers')" :class="['nav-link', currentView === 'manage-organizers' ? 'bg-blue-50 text-blue-600' : '']">Organizers</a></li>
                                <li><a @click="handleNavigation('manage-reviews')" :class="['nav-link', currentView === 'manage-reviews' ? 'bg-blue-50 text-blue-600' : '']">Reviews</a></li>
                                <li><a @click="handleNavigation('manage-projects')" :class="['nav-link', currentView === 'manage-projects' ? 'bg-blue-50 text-blue-600' : '']">Show runs</a></li>
                                <li><a @click="handleNavigation('manage-venues')" :class="['nav-link', currentView === 'manage-venues' ? 'bg-blue-50 text-blue-600' : '']">Venues</a></li>
                                <li><a @click="handleNavigation('manage-artists')" :class="['nav-link', currentView === 'manage-artists' ? 'bg-blue-50 text-blue-600' : '']">Artists</a></li>
                                <li><a @click="handleNavigation('manage-docks')" :class="['nav-link', currentView === 'manage-docks' ? 'bg-blue-50 text-blue-600' : '']">Docks</a></li>
                                <li>
                                    <a @click="handleNavigation('manage-suggestions')"
                                       :class="['nav-link', currentView === 'manage-suggestions' ? 'bg-blue-50 text-blue-600' : '']"
                                    >
                                        <div class="flex items-center justify-between">
                                            <span>Suggestions</span>
                                            <span v-if="counts.suggestions > 0"
                                                  class="bg-red-500 text-white text-sm px-2 py-1 rounded-full">
                                                {{ counts.suggestions }}
                                            </span>
                                        </div>
                                    </a>
                                </li>
                            </ul>
                        </div>

                        <!-- Analytics Section -->
                        <div class="nav-section">
                            <h2 class="text-4xl font-medium mb-2">Analytics</h2>
                            <ul class="space-y-2">
                                <li><a @click="handleNavigation('analytics-local')" :class="['nav-link', ['analytics-local', 'manage-analytics'].includes(currentView) ? 'bg-blue-50 text-blue-600' : '']">Local</a></li>
                                <li><a @click="handleNavigation('analytics-search')" :class="['nav-link', currentView === 'analytics-search' ? 'bg-blue-50 text-blue-600' : '']">Search</a></li>
                            </ul>
                        </div>

                        <!-- Settings Section -->
                        <div class="nav-section">
                            <h2 class="text-4xl font-medium mb-2">Settings</h2>
                            <ul class="space-y-2">
                                <li><a @click="handleNavigation('settings-categories')" :class="['nav-link', currentView === 'settings-categories' ? 'bg-blue-50 text-blue-600' : '']">Categories</a></li>
                                <li><a @click="handleNavigation('settings-tags')" :class="['nav-link', currentView === 'settings-tags' ? 'bg-blue-50 text-blue-600' : '']">Tags</a></li>
                                <li><a @click="handleNavigation('settings-advisories')" :class="['nav-link', currentView === 'settings-advisories' ? 'bg-blue-50 text-blue-600' : '']">Advisories</a></li>
                            </ul>
                        </div>

                        <!-- Scraping Section (hidden until ready)
                        <div class="nav-section">
                            <h2 class="text-4xl font-medium mb-2">Scraping</h2>
                            <ul class="space-y-2">
                                <li><a @click="handleNavigation('scraping-scraper')" :class="['nav-link', currentView === 'scraping-scraper' ? 'bg-blue-50 text-blue-600' : '']">Scraper</a></li>
                            </ul>
                        </div>
                        -->
                    </div>
                </div>

                <!-- Main Content Column -->
                <div 
                    class="flex-1 flex flex-col min-w-0 h-full overflow-hidden"
                    :class="currentView ? 'flex' : 'hidden md:flex'">
                    <!-- Mobile back button -->
                    <div 
                        v-if="isMobile && currentView" 
                        class="flex-none relative bg-white px-8 pt-12 pb-4"
                    >
                        <div class="flex items-center gap-4">
                            <button 
                                @click="handleNavigation(null)"
                                class="inline-flex items-center justify-center w-16 h-16 rounded-full bg-gray-100 hover:bg-gray-200 transition-colors"
                            >
                                <svg 
                                    class="w-8 h-8" 
                                    viewBox="0 0 24 24" 
                                    fill="none" 
                                    stroke="currentColor" 
                                    stroke-width="2" 
                                    stroke-linecap="round" 
                                    stroke-linejoin="round"
                                >
                                    <path d="M19 12H5"/>
                                    <path d="M12 19l-7-7 7-7"/>
                                </svg>
                            </button>
                        </div>
                    </div>

                    <!-- Component Content Area -->
                    <div :key="`${currentView}:${remount}`" data-admin-scroll class="flex-1 min-w-0 overflow-y-auto bg-white">
                        <div class="p-8">
                            <component 
                                :is="currentComponent"
                                :key="`${currentView}:${remount}`"
                                :event="selectedEvent"
                                :organizer="selectedOrganizer"
                                :community="selectedCommunity"
                                :venue="selectedVenue"
                                :collection="selectedCollection"
                                @select-event="handleEventSelect"
                                @select-organizer="handleOrganizerSelect"
                                @select-community="handleCommunitySelect"
                                @select-venue="handleVenueSelect"
                                @select-collection="handleCollectionSelect"
                                @approved="clearSelectedEvent"
                                @rejected="clearSelectedEvent"
                                @organizer-approved="clearSelectedOrganizer"
                                @organizer-rejected="clearSelectedOrganizer"
                                @community-approved="clearSelectedCommunity"
                                @community-rejected="clearSelectedCommunity"
                                @update-counts="fetchCounts"
                            ></component>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue'
import ApproveEvents from './Approval/Events.vue'
import EventReview from './Approval/EventReview.vue'
import ManageProjects from './Management/Projects.vue'
import ManageVenues from './Management/Venues.vue'
import ManageArtists from './Management/Artists.vue'
import ApproveOrganizers from './Approval/Organizers.vue'
import OrganizerReview from './Approval/OrganizerReview.vue'
import ApproveCommunities from './Approval/Communities.vue'
import CommunityReview from './Approval/CommunityReview.vue'
import ManageUsers from './Management/Users.vue'
import ManageOrganizers from './Management/Organizers.vue'
import ManageEvents from './Management/Events.vue'
import ManageDocks from './Management/Docks.vue'
import ManageReviews from './Management/Reviews.vue'
import SettingsCategories from './Settings/Categories.vue'
import SettingsTags from './Settings/Tags.vue'
import SettingsAdvisories from './Settings/Advisories.vue'
import ApproveRequests from './Approval/Requests.vue'
import ApproveVenues from './Approval/Venues.vue'
import VenueReview from './Approval/VenueReview.vue'
import ApproveCollections from './Approval/Collections.vue'
import CollectionReview from './Approval/CollectionReview.vue'
import ManageSuggestions from './Management/Suggestions.vue'
import ManageAnalytics from './Management/Analytics.vue'
import AnalyticsSearch from './Management/AnalyticsSearch.vue'
import ScrapingScraper from './Scraping/Scraper.vue'
import CrawlerEvents from './Crawler/Events.vue'
import axios from 'axios'

const isMobile = ref(false)
const currentView = ref(null)
const remount = ref(0)
const selectedEvent = ref(null)
const selectedOrganizer = ref(null)
const selectedVenue = ref(null)
const selectedCollection = ref(null)
const selectedCommunity = ref(null)
const counts = ref({
    events: 0,
    organizers: 0,
    communities: 0,
    venues: 0,
    collections: 0,
    requests: 0,
    suggestions: 0,
    crawler: 0
})

const checkMobile = () => {
    isMobile.value = window.innerWidth < 768
}

const handleNavigation = (view) => {
    selectedEvent.value = null
    selectedOrganizer.value = null
    selectedCommunity.value = null
    selectedVenue.value = null
    selectedCollection.value = null
    if (view) {
        const url = new URL(window.location)
        url.searchParams.set('view', view)
        url.searchParams.delete('eventSlug')
        url.searchParams.delete('organizerSlug')
        url.searchParams.delete('communitySlug')
        url.searchParams.delete('venueSlug')
        url.searchParams.delete('collectionSlug')
        url.searchParams.delete('section')
        // A linked-in Users search (?search=, see Users.vue) belongs to that
        // tab only: drop it when leaving, keep it when re-clicking the same
        // tab so the URL still matches what the tab is showing.
        if (view !== currentView.value) {
            url.searchParams.delete('search')
        }
        window.history.pushState({}, '', url)
    } else {
        const url = new URL(window.location)
        url.searchParams.delete('view')
        url.searchParams.delete('eventSlug')
        url.searchParams.delete('organizerSlug')
        url.searchParams.delete('communitySlug')
        url.searchParams.delete('venueSlug')
        url.searchParams.delete('collectionSlug')
        url.searchParams.delete('section')
        window.history.pushState({}, '', url)
    }
    // Re-clicking the open tab starts it afresh (e.g. Analytics back from a
    // section page to its dashboard).
    if (view === currentView.value) remount.value++
    currentView.value = view
}

const handlePopState = () => {
    const urlParams = new URLSearchParams(window.location.search)
    const view = urlParams.get('view')
    currentView.value = view || null
    
    const eventSlug = urlParams.get('eventSlug')
    const organizerSlug = urlParams.get('organizerSlug')
    const communitySlug = urlParams.get('communitySlug')

    if (eventSlug) {
        fetchEvent(eventSlug)
    } else if (organizerSlug) {
        fetchOrganizer(organizerSlug)
    } else if (communitySlug) {
        fetchCommunity(communitySlug)
    } else if (urlParams.get('venueSlug')) {
        fetchVenue(urlParams.get('venueSlug'))
    } else if (urlParams.get('collectionSlug')) {
        fetchCollection(urlParams.get('collectionSlug'))
    } else {
        selectedEvent.value = null
        selectedOrganizer.value = null
        selectedCommunity.value = null
        selectedVenue.value = null
        selectedCollection.value = null
    }
}

const handleEventSelect = (event) => {
    if (!event?.slug) {
        console.error('Cannot select event without a slug', event)
        return
    }
    selectedEvent.value = event
    const url = new URL(window.location)
    url.searchParams.set('eventSlug', event.slug)
    window.history.pushState({}, '', url)
}

const handleOrganizerSelect = (organizer) => {
    // Deep-links are keyed by slug (the admin show routes bind by slug), and a
    // missing slug is exactly what produced the old `organizerId=undefined` blank
    // screen — so bail rather than push a URL the dashboard can't recover from.
    if (!organizer?.slug) {
        console.error('Cannot select organizer without a slug', organizer)
        return
    }
    selectedOrganizer.value = organizer
    const url = new URL(window.location)
    url.searchParams.set('organizerSlug', organizer.slug)
    window.history.pushState({}, '', url)
}

const handleVenueSelect = (venue) => {
    if (!venue?.slug) {
        console.error('Cannot select venue without a slug', venue)
        return
    }
    selectedVenue.value = venue
    const url = new URL(window.location)
    url.searchParams.set('venueSlug', venue.slug)
    window.history.pushState({}, '', url)
}

const fetchVenue = async (venueSlug) => {
    try {
        const response = await axios.get(`/api/admin/venues/${venueSlug}`)
        selectedVenue.value = response.data
    } catch (error) {
        console.error('Error fetching venue:', error)
    }
}

// Festival pages (collections in the code) waiting in the queue.
const handleCollectionSelect = (collection) => {
    if (!collection?.slug) {
        console.error('Cannot select festival without a slug', collection)
        return
    }
    selectedCollection.value = collection
    const url = new URL(window.location)
    url.searchParams.set('collectionSlug', collection.slug)
    window.history.pushState({}, '', url)
}

const fetchCollection = async (collectionSlug) => {
    try {
        const response = await axios.get(`/api/admin/collections/${collectionSlug}`)
        selectedCollection.value = response.data
    } catch (error) {
        console.error('Error fetching festival:', error)
    }
}

const handleCommunitySelect = (community) => {
    if (!community?.slug) {
        console.error('Cannot select community without a slug', community)
        return
    }
    selectedCommunity.value = community
    const url = new URL(window.location)
    url.searchParams.set('communitySlug', community.slug)
    window.history.pushState({}, '', url)
}

const clearSelectedEvent = () => {
    selectedEvent.value = null
    const url = new URL(window.location)
    url.searchParams.delete('eventSlug')
    window.history.pushState({}, '', url)
}

const clearSelectedOrganizer = () => {
    selectedOrganizer.value = null
    const url = new URL(window.location)
    url.searchParams.delete('organizerSlug')
    window.history.pushState({}, '', url)
}

const clearSelectedCommunity = () => {
    selectedCommunity.value = null
    const url = new URL(window.location)
    url.searchParams.delete('communitySlug')
    window.history.pushState({}, '', url)
}

const fetchEvent = async (eventSlug) => {
    try {
        // Route binds by slug; show() returns the event directly, with
        // duplicateEvents as an attribute on it (not wrapped in { event }).
        const response = await axios.get(`/api/admin/events/${eventSlug}`);
        selectedEvent.value = response.data;
    } catch (error) {
        console.error('Error fetching event:', error);
    }
};

const fetchOrganizer = async (organizerSlug) => {
    try {
        // Route binds by slug; show() returns the organizer directly (not wrapped).
        const response = await axios.get(`/api/admin/organizers/${organizerSlug}`);
        selectedOrganizer.value = response.data;
    } catch (error) {
        console.error('Error fetching organizer:', error);
    }
};

const fetchCommunity = async (communitySlug) => {
    try {
        // Route binds by slug; show() wraps the payload as { community }.
        const response = await axios.get(`/api/admin/communities/${communitySlug}`);
        selectedCommunity.value = response.data.community;
    } catch (error) {
        console.error('Error fetching community:', error);
    }
};

const fetchCounts = async () => {
    try {
        const response = await axios.get('/api/admin/approval-counts')
        counts.value = response.data
    } catch (error) {
        console.error('Error fetching approval counts:', error)
    }
}

onMounted(() => {
    checkMobile()
    window.addEventListener('resize', checkMobile)
    window.addEventListener('popstate', handlePopState)
    
    const urlParams = new URLSearchParams(window.location.search)
    const view = urlParams.get('view')
    if (view) {
        currentView.value = view
    }
    
    const eventSlug = urlParams.get('eventSlug')
    const organizerSlug = urlParams.get('organizerSlug')
    const communitySlug = urlParams.get('communitySlug')
    if (eventSlug) {
        fetchEvent(eventSlug)
    } else if (organizerSlug) {
        fetchOrganizer(organizerSlug)
    } else if (communitySlug) {
        fetchCommunity(communitySlug)
    } else if (urlParams.get('venueSlug')) {
        fetchVenue(urlParams.get('venueSlug'))
    } else if (urlParams.get('collectionSlug')) {
        fetchCollection(urlParams.get('collectionSlug'))
    }

    fetchCounts()
    const countInterval = setInterval(fetchCounts, 60000)
    onUnmounted(() => {
        clearInterval(countInterval)
    })
})

onUnmounted(() => {
    window.removeEventListener('resize', checkMobile)
    window.removeEventListener('popstate', handlePopState)
})

const currentComponent = computed(() => {
    if (selectedEvent.value) {
        return EventReview
    }
    if (selectedOrganizer.value) {
        return OrganizerReview
    }
    if (selectedCommunity.value) {
        return CommunityReview
    }
    if (selectedVenue.value) {
        return VenueReview
    }
    if (selectedCollection.value) {
        return CollectionReview
    }

    const components = {
        'approve-events': ApproveEvents,
        'approve-organizers': ApproveOrganizers,
        'approve-communities': ApproveCommunities,
        'approve-requests': ApproveRequests,
        'approve-venues': ApproveVenues,
        'approve-collections': ApproveCollections,
        'manage-users': ManageUsers,
        'manage-organizers': ManageOrganizers,
        'manage-events': ManageEvents,
        'manage-reviews': ManageReviews,
        'manage-docks': ManageDocks,
        'manage-projects': ManageProjects,
        'manage-venues': ManageVenues,
        'manage-artists': ManageArtists,
        'manage-suggestions': ManageSuggestions,
        // 'manage-analytics' is the old address of Local; links to it still work.
        'manage-analytics': ManageAnalytics,
        'analytics-local': ManageAnalytics,
        'analytics-search': AnalyticsSearch,
        'settings-categories': SettingsCategories,
        'settings-tags': SettingsTags,
        'settings-advisories': SettingsAdvisories,
        'scraping-scraper': ScrapingScraper,
        'crawler-events': CrawlerEvents,
    }
    return components[currentView.value]
})
</script>

<style scoped>
.nav-link {
    @apply text-3xl md:text-2xl block px-4 py-6 text-gray-600 hover:bg-gray-100 rounded-lg transition-colors duration-200 cursor-pointer;
}

.nav-section {
    @apply pb-4 border-b border-gray-200 last:border-0;
}
</style>