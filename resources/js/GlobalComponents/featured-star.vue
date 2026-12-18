<template>
    <!-- Admins only, on published cards only (an under-review card in the
         approval list, a draft, has no place on What's New yet): the
         publisher's star. Top-left; the heart (favorite-event.vue) has the
         top-right corner. Renders nothing otherwise, so the grid can always
         include it. -->
    <div v-if="isAdmin && isPublished" class="absolute left-0 top-0 z-20 flex items-center justify-center w-16 h-16">
        <button
            type="button"
            :aria-label="featured ? `Featured at rank ${rank}. Remove from featured` : 'Feature this event'"
            :title="featured ? `Featured (${rank}). Click to unfeature.` : 'Feature on What\'s New'"
            :aria-pressed="featured"
            :disabled="pending"
            class="border-none p-4"
            @click.stop.prevent="onClick"
        >
            <!-- Drawn like the heart beside it (favorite-event.vue): white
                 with a black outline on desktop, see-through dark with a
                 white outline on phones, and filled when on. Round joins
                 soften the five tips. -->
            <svg
                viewBox="0 0 32 32"
                stroke-linejoin="round"
                stroke-linecap="round"
                :class="[
                    'w-12 h-12 stroke-[2px] overflow-visible transition-transform hover:scale-125 md:w-10 md:h-10',
                    featured ? 'fill-yellow-400 stroke-yellow-400' : 'fill-[#0000006e] stroke-white md:fill-white md:stroke-black',
                ]"
            >
                <path d="M16 2.48L20.56 11.92L30.88 13.28L23.36 20.48L25.25 30.72L16 25.76L6.75 30.72L8.64 20.48L1.12 13.28L11.44 11.92Z" />
            </svg>
        </button>
    </div>
</template>

<script setup>
import { ref, watch, computed } from 'vue';
import { useFeaturedRank } from '@/composables/useFeaturedRank';

const props = defineProps({
    user: { type: Object, default: null },
    event: { type: Object, required: true },
});

const emit = defineEmits(['change']);

// Same fallback as favorite-event.vue: not every page threads a `user` prop
// down to its cards, so read the site-wide window.Laravel.user when it does not.
const currentUser = computed(() => (props.user?.id ? props.user : window.Laravel?.user) ?? null);
const isAdmin = computed(() => !!currentUser.value?.isAdmin);
const isPublished = computed(() => props.event.status === 'p');

const { maxRank, setRank } = useFeaturedRank();

// Local optimistic copy of the rank, like the heart: the star fills at once
// and goes back if the request fails.
const rank = ref(Number(props.event.featured_rank) || 0);
const pending = ref(false);
const featured = computed(() => rank.value > 0);

watch(() => props.event.featured_rank, (value) => {
    if (!pending.value) {
        rank.value = Number(value) || 0;
    }
});

const onClick = async () => {
    if (pending.value) return;

    const previous = rank.value;
    // Unfeatured: feature at the top rank. Featured at any rank: unfeature,
    // and the event drops back to its approval spot (fine if it leaves the
    // screen; Noah said so).
    const next = featured.value ? 0 : maxRank.value;
    rank.value = next; // optimistic
    pending.value = true;

    try {
        rank.value = await setRank(props.event.slug, next);
        emit('change', rank.value);
    } catch (error) {
        rank.value = previous; // revert on failure (network error, 403, 419, etc.)
        console.error('[featured-star] failed to update featured rank', error);
    } finally {
        pending.value = false;
    }
};
</script>
