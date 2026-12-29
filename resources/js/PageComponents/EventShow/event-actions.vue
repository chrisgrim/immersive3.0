<template>
    <div class="relative flex items-center gap-8">
        <button
            type="button"
            class="flex items-center gap-2 text-lg font-medium text-black hover:underline"
            @click="$emit('share')"
        >
            <component :is="RiShareBoxLine" class="w-8 h-8 md:w-6 md:h-6" />
            <span class="hidden md:inline">Share</span>
        </button>

        <button
            type="button"
            :aria-pressed="favorited"
            :disabled="pending"
            class="flex items-center gap-2 text-lg font-medium text-black hover:underline"
            @click="onLikeClick"
        >
            <component :is="favorited ? RiHeart3Fill : RiHeart3Line" class="w-8 h-8 md:w-6 md:h-6" :class="favorited && 'text-default-red'" />
            <span class="hidden md:inline">{{ favorited ? 'Saved' : 'Save' }}</span>
        </button>

        <!-- Admins only: the event's featured rank on What's New
             (config/featured.php). The arrow shows the current rank; the
             pop-up sets any rank, say 3 to drop it or 5 to restart the clock. -->
        <div v-if="isAdmin" class="relative" data-featured-control>
            <button
                type="button"
                :aria-expanded="showFeaturedMenu"
                aria-haspopup="dialog"
                :disabled="featuredPending"
                class="flex items-center gap-2 text-lg font-medium text-black hover:underline"
                @click="toggleFeaturedMenu"
            >
                <up-arrow-icon class="w-8 h-8 md:w-6 md:h-6 stroke-[2.7px]" :class="featuredRank > 0 ? 'fill-yellow-500 stroke-yellow-500' : 'fill-none stroke-black'" />
                <span class="hidden md:inline">{{ featuredRank > 0 ? `Featured ${featuredRank}` : 'Feature' }}</span>
            </button>

            <div
                v-if="showFeaturedMenu"
                v-click-outside="closeFeaturedMenu"
                role="dialog"
                aria-label="Feature"
                class="absolute right-0 top-full mt-2 w-[28rem] max-w-[90vw] bg-white border border-neutral-200 rounded-3xl shadow-custom-1 p-8 z-50"
            >
                <p class="text-2.5xl md:text-2xl font-semibold">Feature</p>
                <p class="text-xl md:text-lg leading-snug text-neutral-500 mt-1">
                    Higher numbers show up first, with {{ maxRank }} at the top. The number drops by 1 every {{ decayDays }} days until it's off. Picking a number again restarts the {{ decayDays }} days.
                </p>
                <!-- Embargoed or still in review: the server keeps the rank
                     and starts the clock at publication (SetFeaturedRank). -->
                <p v-if="event.status !== 'p'" data-featured-waiting class="text-xl md:text-lg leading-snug text-neutral-500 mt-2">
                    Not public yet. Any number you pick stays put until the event goes live.
                </p>
                <div class="flex flex-wrap gap-3 mt-6">
                    <button
                        v-for="n in ranks"
                        :key="n"
                        type="button"
                        :aria-pressed="n === featuredRank"
                        :aria-label="n === 0 ? 'Not featured' : `Rank ${n}`"
                        :disabled="featuredPending"
                        class="min-w-14 h-14 md:min-w-12 md:h-12 px-3 rounded-full border text-xl md:text-lg font-medium transition-colors"
                        :class="n === featuredRank ? 'bg-black text-white border-black' : 'bg-white text-black border-neutral-300 hover:bg-neutral-100'"
                        @click="chooseFeaturedRank(n)"
                    >
                        {{ n === 0 ? 'Off' : n }}
                    </button>
                </div>
                <p v-if="featuredError" class="text-lg text-red-600 mt-4">{{ featuredError }}</p>
            </div>
        </div>

        <!-- "Show has been liked!" confirmation + get-updates toggle — only
             shown right after a fresh like, not on every subsequent visit
             (matches Airbnb's Save/Unsave being a silent toggle otherwise). -->
        <div
            v-if="showLikedModal"
            v-click-outside="closeLikedModal"
            class="absolute right-0 top-full mt-2 w-[32rem] max-w-[90vw] bg-white border border-neutral-200 rounded-3xl shadow-custom-1 p-8 z-50"
        >
            <button
                type="button"
                aria-label="Close"
                class="absolute top-4 right-4 p-2 rounded-full hover:bg-neutral-100"
                @click="closeLikedModal"
            >
                <component :is="RiCloseLine" class="w-6 h-6" />
            </button>

            <p class="text-3xl md:text-2.5xl font-semibold">Show has been liked!</p>

            <div v-if="event.organizer" class="flex items-center justify-between gap-4 mt-6">
                <div>
                    <p class="text-2.5xl md:text-2xl font-semibold">Get updates</p>
                    <p class="text-2xl md:text-1xl leading-snug text-neutral-500">New events from {{ event.organizer.name }}, or new dates for this event</p>
                </div>
                <preference-toggle
                    class="flex-shrink-0"
                    :aria-label="`Get updates for ${event.name}`"
                    :checked="notifyOn"
                    :disabled="notifyPending"
                    @change="toggleNotify"
                />
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, computed, watch } from 'vue';
import { RiShareBoxLine, RiHeart3Line, RiHeart3Fill, RiCloseLine } from '@remixicon/vue';
import UpArrowIcon from '@/GlobalComponents/up-arrow-icon.vue';
import PreferenceToggle from '@/GlobalComponents/preference-toggle.vue';
import { useFeaturedRank } from '@/composables/useFeaturedRank';

const props = defineProps({
    event: { type: Object, required: true },
    user: { type: Object, default: null },
});

// Same window.Laravel fallback convention as favorite-event.vue — the show
// page's `user` prop isn't guaranteed to be populated for every viewer.
const currentUser = computed(() => (props.user?.id ? props.user : window.Laravel?.user) ?? null);

const favorited = ref(!!props.event.isFavorited);
const pending = ref(false);
const showLikedModal = ref(false);
// Starts OFF, and the server agrees: these notifications are OPT-IN. A
// fresh favorite row is created with notify_new_dates = null, and null is
// read as "do not email" everywhere (FavoriteController::mapEvent,
// SavedEventNewDatesNotification::via()). Saving an event is not by itself a
// request to be emailed about it — someone has to actively turn this on.
//
// Worth stating because the pairing is the whole point: this switch and that
// server-side default have to move together. It previously read off while
// the server treated null as "notify", so the user was already subscribed
// and the single click meant to opt OUT sent `enabled: true` — subscribing
// them harder and following the organizer too (UpdateFavoriteNotifyAction).
// Flipping only one side reintroduces exactly that.
const notifyOn = ref(false);
const notifyPending = ref(false);

const closeLikedModal = () => {
    showLikedModal.value = false;
};

const onLikeClick = async () => {
    if (pending.value) return;

    if (!currentUser.value?.id) {
        window.dispatchEvent(new CustomEvent('open-login-modal'));
        return;
    }

    const next = !favorited.value;
    favorited.value = next; // optimistic
    pending.value = true;

    try {
        if (next) {
            await axios.post(`/api/events/${props.event.slug}/favorite`);
            // Fresh like only — unliking just toggles the heart back, no modal.
            // Reset to the server's default for the row just created
            // (null -> not subscribed) — see notifyOn above.
            notifyOn.value = false;
            showLikedModal.value = true;
        } else {
            await axios.delete(`/api/events/${props.event.slug}/favorite`);
            showLikedModal.value = false;
        }
    } catch (error) {
        favorited.value = !next; // revert
        console.error('[event-actions] failed to update favorite state', error);
    } finally {
        pending.value = false;
    }
};

// ----- Featured rank (admins) -----
const isAdmin = computed(() => !!currentUser.value?.isAdmin);
const { ranks, maxRank, decayDays, setRank } = useFeaturedRank();

const featuredRank = ref(Number(props.event.featured_rank) || 0);
const featuredPending = ref(false);
const featuredError = ref(null);
const showFeaturedMenu = ref(false);

watch(() => props.event.featured_rank, (value) => {
    if (!featuredPending.value) {
        featuredRank.value = Number(value) || 0;
    }
});

const toggleFeaturedMenu = () => {
    showFeaturedMenu.value = !showFeaturedMenu.value;
    featuredError.value = null;
};

const closeFeaturedMenu = () => {
    showFeaturedMenu.value = false;
};

const chooseFeaturedRank = async (rank) => {
    if (featuredPending.value) return;

    const previous = featuredRank.value;
    featuredRank.value = rank; // optimistic
    featuredPending.value = true;
    featuredError.value = null;

    try {
        featuredRank.value = await setRank(props.event.slug, rank);
        closeFeaturedMenu();
    } catch (error) {
        featuredRank.value = previous; // revert
        featuredError.value = error.response?.data?.message || 'Could not save the rank. Please try again.';
        console.error('[event-actions] failed to update featured rank', error);
    } finally {
        featuredPending.value = false;
    }
};

const toggleNotify = async () => {
    if (notifyPending.value) return;

    const next = !notifyOn.value;
    notifyOn.value = next; // optimistic
    notifyPending.value = true;

    try {
        // Requires the favorite row created by onLikeClick() above to
        // already exist — see FavoriteController::updateNotify().
        await axios.patch(`/api/hub/events/${props.event.slug}/notify-updates`, { enabled: next });
    } catch (error) {
        notifyOn.value = !next; // revert
        console.error('[event-actions] failed to update notification preferences', error);
    } finally {
        notifyPending.value = false;
    }
};
</script>
