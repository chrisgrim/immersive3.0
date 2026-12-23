<template>
    <div class="grid grid-cols-2 gap-8" 
         :class="{
            'lg:grid-cols-2': columns === 2,
            'md:grid-cols-3': columns === 3,
            'md:grid-cols-3 lg:grid-cols-4': columns === 4,
            'md:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5': columns === 5,
            'md:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 2xl:grid-cols-6': columns === 6
         }">
        <div
            v-for="(card, index) in items"
            :key="card.id"
            class="relative flex flex-col group w-full min-w-0">
            <!-- A show on an organizer's page is a page, not a listing to save. -->
            <favorite-event v-if="!card.show" :user="user" :event="card" />
            <!-- The admin's featured star, top-left (a show card puts its
                 badges there instead). Renders nothing for anyone else. -->
            <featured-star v-if="!card.show" :user="user" :event="card" />
            <a
                :href="getUrl(card)"
                class="block h-full flex flex-col"
                @click="(e) => onCardClick(e, card, index)"
            >
                <!-- A show with several runs: a stack, at most three cards deep -->
                <div class="relative">
                <template v-if="card.show?.depth > 1">
                    <div
                        v-for="layer in card.show.depth - 1"
                        :key="layer"
                        data-stack-layer
                        class="absolute inset-0 rounded-2xl bg-neutral-400 border-2 border-white"
                        :style="{ transform: `translate(${layer * 8}px, ${layer * -8}px)`, zIndex: -layer + 5, opacity: 1 - layer * 0.2 }"
                    ></div>
                </template>
                <!-- Event Image Container with 3:4 aspect ratio -->
                <div class="relative z-[6] overflow-hidden rounded-2xl bg-gray-100 transition-transform duration-200 ease-in-out group-hover:scale-[1.02]">
                    <div class="pb-[133.33%]"></div>
                    <div v-if="card.show" class="absolute top-3 left-3 right-3 z-10 flex flex-wrap gap-2">
                        <span v-if="card.show.original" class="px-3 py-1 rounded-full bg-black text-white text-md font-medium">Original</span>
                        <span v-if="card.show.runs > 1" class="px-3 py-1 rounded-full bg-white text-black text-md font-medium">{{ card.show.runs }} runs</span>
                    </div>
                    <!-- Past Event Banner -->
                    <div v-if="!card.isShowing" 
                         class="absolute bottom-0 left-0 right-0 bg-black text-white py-6 text-center text-lg font-bold z-10">
                        PAST EVENT
                    </div>
                    <picture v-if="card.images?.length" class="absolute inset-0"
                            :class="{ 'opacity-60': !card.isShowing }">
                        <source 
                            type="image/webp" 
                            :srcset="`${imageUrl}${card.images[0].large_image_path}`"
                        > 
                        <img 
                            loading="lazy" 
                            class="h-full w-full object-cover"
                            :src="`${imageUrl}${card.images[0].large_image_path.slice(0, -4)}jpg`" 
                            :alt="`${card.name} Event`"
                        >
                    </picture>
                    <picture v-else-if="card.largeImagePath" class="absolute inset-0"
                            :class="{ 'opacity-60': !card.isShowing }">
                        <source 
                            type="image/webp" 
                            :srcset="`${imageUrl}${card.largeImagePath}`"
                        > 
                        <img 
                            loading="lazy" 
                            class="h-full w-full object-cover"
                            :src="`${imageUrl}${card.largeImagePath.slice(0, -4)}jpg`" 
                            :alt="`${card.name} Event`"
                        >
                    </picture>
                </div>
                </div>

                <!-- Content wrapper -->
                <div class="flex flex-col flex-grow min-h-0"
                     :class="{ 'opacity-75': !card.isShowing }">
                    <!-- Location information -->
                    <p v-if="showLocation" 
                    class="mt-6 uppercase text-md font-medium text-left break-words hyphens-auto w-full block overflow-hidden text-ellipsis">
                        <span v-if="!card.hasLocation">
                            {{ card.remoteLocations?.length ? card.remoteLocations[0].name.charAt(0).toUpperCase() + card.remoteLocations[0].name.slice(1) : 'Remote Event' }}
                        </span>
                        <span v-else-if="card.location">
                            <template v-if="card.location.country === 'United States' || card.location.country === 'US'">
                                {{ card.location.city?.charAt(0).toUpperCase() + card.location.city?.slice(1) }}, {{ card.location.region }}
                            </template>
                            <template v-else>
                                {{ card.location.city?.charAt(0).toUpperCase() + card.location.city?.slice(1) }}, {{ card.location.country_long || card.location.country }}
                            </template>
                        </span>
                    </p>

                    <button 
                        v-if="card.category && !showLocation"
                        @click.stop.prevent="handleCategoryClick(card.category.id)"
                        class="mt-6 uppercase text-md font-light text-left break-words hyphens-auto w-full block overflow-hidden text-ellipsis"
                    >
                        {{ card.category.name }}
                    </button>

                    <h3 class="mt-2 mb-4 text-2.5xl sm:text-3.5xl text-black font-medium"
                        :class="{ 'opacity-60': !card.isShowing }">
                        <span class="line-clamp-2 break-words">{{ card.name }}</span>
                    </h3>
                    
                    <!-- <p v-if="card.tag_line" class="mb-3 text-1xl leading-normal text-gray-600 line-clamp-2">
                        {{ card.tag_line }}
                    </p> -->
                    <!-- Price pushed to bottom -->
                    <p v-if="card.price_range" class="text-2xl text-black font-medium mt-auto">{{ getFixedPrice(card) }}</p>
                </div>
            </a>
        </div>
    </div>
</template>

<script setup>
import { defineProps, defineEmits, computed } from 'vue'
import FavoriteEvent from '@/GlobalComponents/favorite-event.vue'
import FeaturedStar from '@/GlobalComponents/featured-star.vue'
import { trackSearchClick } from '@/composables/useAnalytics'

const props = defineProps({
    items: {
        type: Array,
        required: true
    },
    user: {
        type: Object,
        default: () => ({})
    },
    columns: {
        type: Number,
        default: 3,
        validator: (value) => [2, 3, 4, 5, 6].includes(value)
    },
    hasClickListener: {
        type: Boolean,
        default: false
    },
    showLocation: {
        type: Boolean,
        default: false
    },
    // Set on search results only: the search these cards answer, so a
    // click can say which result (and how far down) was picked.
    searchId: {
        type: String,
        default: null
    }
})

const emit = defineEmits(['click:item'])

const onCardClick = (event, card, index) => {
    if (props.searchId) trackSearchClick(props.searchId, card.id, index + 1)
    if (props.hasClickListener) handleClick(event, card)
}

const handleClick = (event, card) => {
    event.preventDefault()
    emit('click:item', card)
}

const imageUrl = computed(() => import.meta.env.VITE_IMAGE_URL)

const getUrl = (card) => {
    return card.public_url || `/events/${card.slug}`
}

const getEventTags = (item) => {
    return item.genres?.slice(0, 3) || []
}

const getFixedPrice = (event) => {
    if (!event.price_range) return ''
    return event.price_range.replace(/(\d[\d,]*)\.\d{1,2}/g, '$1')
}

const handleCategoryClick = (categoryId) => {
    // What's New is never filtered either: a category opens the search page.
    if (['/', '/index', '/whatsnew'].includes(window.location.pathname)) {
        window.location.href = `/index/search?category=${categoryId}&searchType=allEvents`
        return
    }
    
    const params = new URLSearchParams(window.location.search)
    params.set('category', categoryId)
    window.history.pushState({}, '', `${window.location.pathname}?${params.toString()}`)
    
    window.dispatchEvent(new CustomEvent('filter-update', {
        detail: {
            type: 'category',
            value: [categoryId]
        }
    }))

    window.dispatchEvent(new CustomEvent('category-update', {
        detail: categoryId
    }))
}
</script>