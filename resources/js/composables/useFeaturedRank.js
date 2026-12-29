/**
 * An admin's featured rank on an event (config/featured.php on the server),
 * shared by the up arrow on a card (featured-arrow.vue) and the control on the
 * event page (event-actions.vue). The range comes from window.Laravel.featured
 * (the master layout), so tuning the config reaches both without a build; the
 * fallbacks are the config's own defaults.
 */
import { computed } from 'vue';

export const DEFAULT_MAX_RANK = 5;
export const DEFAULT_DECAY_DAYS = 3;

export function useFeaturedRank() {
    const maxRank = computed(() => {
        const value = Number(window.Laravel?.featured?.maxRank);
        return Number.isInteger(value) && value > 0 ? value : DEFAULT_MAX_RANK;
    });

    const decayDays = computed(() => {
        const value = Number(window.Laravel?.featured?.decayDays);
        return Number.isInteger(value) && value > 0 ? value : DEFAULT_DECAY_DAYS;
    });

    /** 0, 1, …, maxRank, for a picker. */
    const ranks = computed(() => Array.from({ length: maxRank.value + 1 }, (_, i) => i));

    /**
     * Save a rank (0 unfeatures). Resolves to the rank the server kept, so a
     * caller's optimistic copy ends on the truth. Rejects on any failure.
     */
    const setRank = async (slug, rank) => {
        const { data } = await axios.patch(`/api/admin/events/${slug}/featured`, { rank });
        const saved = Number(data?.featured_rank);

        return Number.isInteger(saved) ? saved : rank;
    };

    return { maxRank, decayDays, ranks, setRank };
}
