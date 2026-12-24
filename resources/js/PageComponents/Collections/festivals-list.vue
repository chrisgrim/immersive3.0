<template>
    <!-- Your festivals, in the Venues page's rows: the whole row opens the
         festival's editor; hovering shows Edit and, once the page is public,
         See it on the site. A page a moderator sent back shows the reason and
         Send again. -->
    <div>
        <div class="relative hidden md:grid gap-8 py-4 md:pr-4 h-36 items-center md:grid-cols-[9.6rem_minmax(0,1.4fr)_minmax(16rem,1fr)_16rem_10.4rem]">
            <h5 class="font-medium">{{ heading }}</h5>
            <div></div>
            <h5 class="font-medium">Status</h5>
            <h5 class="font-medium text-center">{{ heading === 'Festivals' ? 'Kept by' : '' }}</h5>
        </div>

        <div
            v-for="festival in festivals"
            :key="festival.slug"
            class="group/row relative grid gap-6 md:gap-8 items-center rounded-2xl cursor-pointer transition-colors p-4 px-0 md:pr-4 grid-cols-[7rem_minmax(0,1fr)_auto] md:grid-cols-[9.6rem_minmax(0,1.4fr)_minmax(16rem,1fr)_16rem_10.4rem] md:hover:bg-[#f7f7f7]"
            role="button"
            tabindex="0"
            :aria-label="`Open ${festival.name}`"
            :data-festival-row="festival.slug"
            @click="open(festival)"
            @keydown.enter.self="open(festival)"
        >
            <div class="w-[7rem] h-[7rem] md:w-[9.6rem] md:h-[6.4rem] overflow-hidden rounded-2xl bg-gray-300">
                <img v-if="festival.image" :src="`${imageUrl}${festival.image}`" :alt="festival.name" class="h-full w-full object-cover" loading="lazy">
            </div>
            <div class="min-w-0">
                <p class="text-3xl md:text-2xl font-medium text-black break-words hyphens-auto">{{ festival.name }}</p>
                <p class="md:hidden mt-1 flex items-center gap-2 text-[1.3rem] text-gray-500">
                    <span class="w-3 h-3 rounded-full flex-shrink-0" :class="dot(festival)"></span>
                    <span class="truncate">{{ shortStatus(festival) }}{{ festival.editor ? ` · ${festival.editor}` : '' }}</span>
                </p>
            </div>
            <div class="hidden md:flex flex-col justify-center min-w-0">
                <p class="flex flex-row items-center">
                    <span class="w-4 h-4 rounded-full flex-shrink-0" :class="dot(festival)"></span>
                    <span class="text-lg font-medium text-gray-500 ml-4">{{ longStatus(festival) }}</span>
                </p>
                <p v-if="festival.status === 'n' && festival.reason" class="mt-1 ml-8 text-[1.3rem] leading-[1.8rem] text-[#b45309] font-normal line-clamp-2 break-words" data-festival-reason>{{ festival.reason }}</p>
            </div>
            <div class="hidden md:flex justify-center items-center">
                <div v-if="festival.editor" class="bg-gray-100 px-4 py-2 rounded-full font-medium truncate max-w-full">{{ festival.editor }}</div>
                <div v-else-if="heading === 'Festivals'" class="text-gray-400">Staff</div>
            </div>

            <!-- Hovering: Edit, See it on the site once public, Send again when sent back. A phone: an arrow. -->
            <div class="flex items-center justify-end gap-3 md:pr-2">
                <div class="hidden md:group-hover/row:flex md:group-focus-within/row:flex items-center gap-3" data-festival-tools>
                    <button type="button" aria-label="Edit" title="Edit" :class="roundButton" data-festival-edit @click.stop="open(festival)">
                        <svg class="w-[2rem] h-[2rem]" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                    </button>
                    <a v-if="festival.public" :href="festival.show_url" aria-label="See it on the site" title="See it on the site" :class="roundButton" data-festival-view @click.stop>
                        <svg class="w-[2rem] h-[2rem]" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                    </a>
                    <button v-if="festival.submit_url" type="button" :disabled="sending === festival.slug" class="h-[4.4rem] px-[1.6rem] rounded-full bg-[#222222] text-white text-[1.3rem] font-semibold hover:bg-black disabled:opacity-50 whitespace-nowrap" data-festival-submit @click.stop="resend(festival)">{{ sending === festival.slug ? 'Sending…' : 'Send again' }}</button>
                </div>
                <svg class="md:hidden w-[2rem] h-[2rem] text-[#222222]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
            </div>
        </div>

        <p v-if="error" class="mt-6 text-[1.4rem] text-[#c13515]" role="alert">{{ error }}</p>
    </div>
</template>

<script setup>
import { ref } from 'vue';
import axios from 'axios';

const props = defineProps({
    // [{ id, name, slug, image, editor, status, public, reason, open_url, show_url, submit_url }]
    festivals: { type: Array, default: () => [] },
    // "Festivals", or "Collections" on the admins' page of those: the rows are the same.
    heading: { type: String, default: 'Festivals' },
});

const imageUrl = import.meta.env.VITE_IMAGE_URL;
const roundButton = 'flex w-[4.4rem] h-[4.4rem] rounded-full items-center justify-center bg-white border border-[#dddddd] text-[#222222] hover:border-[#222222] hover:shadow-[0_2px_8px_rgba(0,0,0,0.12)] transition';

// r waits, n was sent back, p is approved: live once a published show is in it.
const dot = (festival) => (festival.status === 'r' ? 'bg-yellow-300' : festival.status === 'n' ? 'bg-orange-400' : festival.public ? 'bg-green-500' : 'bg-gray-300');
const shortStatus = (festival) => (festival.status === 'r' ? 'Waiting for a moderator' : festival.status === 'n' ? 'Sent back' : festival.public ? 'Live' : 'No published show yet');
const longStatus = (festival) => (festival.status === 'r' ? 'Waiting for a moderator to approve' : festival.status === 'n' ? 'Sent back: change it, then send again' : festival.public ? 'Live' : `${props.heading === 'Festivals' ? 'Approved: add' : 'Add'} a published show to open it`);

const open = (festival) => { window.location.href = festival.open_url; };

// Send a page that was sent back to the moderators again, then the list afresh.
const sending = ref(null);
const error = ref('');
const resend = async (festival) => {
    if (sending.value) return;
    sending.value = festival.slug;
    error.value = '';
    try {
        await axios.post(festival.submit_url);
        window.location.reload();
    } catch (failure) {
        error.value = failure.response?.data?.message || 'That did not go through. Please try again.';
        sending.value = null;
    }
};
</script>
