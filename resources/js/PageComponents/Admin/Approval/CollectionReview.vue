<template>
    <!-- The venue review screen, for a festival page an invited team added:
         who keeps it, the page so far, its editions, then Reject (with a
         reason, messaged to the team) or Approve. -->
    <div class="flex flex-col md:h-[calc(100vh-12rem)] md:max-h-[calc(100vh-10rem)]">
        <div class="flex-none px-8">
            <h2 class="text-2xl font-bold mb-6">Review Festival</h2>
        </div>

        <div class="flex-1 overflow-auto">
            <div class="max-w-screen-xl mx-auto px-8 pt-8">
                <div class="w-full md:w-[61rem] mx-auto pb-24 space-y-8">
                    <!-- Who keeps it, first so it is seen at a glance. -->
                    <div v-if="props.collection?.kept_by" class="p-8 shadow-custom-1 rounded-3xl" data-kept-by>
                        <h3 class="text-xl font-semibold mb-4">Kept by:</h3>
                        <h4 class="text-4xl font-medium">{{ props.collection.kept_by.organizer?.name }}</h4>
                        <p v-if="props.collection.kept_by.user" class="text-gray-600 text-xl">{{ props.collection.kept_by.user.name }} · {{ props.collection.kept_by.user.email }}</p>
                        <p v-if="props.collection.created_by && props.collection.created_by.email !== props.collection.kept_by.user?.email" class="text-gray-500 text-lg mt-2">Added by {{ props.collection.created_by.name }} · {{ props.collection.created_by.email }}</p>
                    </div>
                    <div v-else class="p-8 shadow-custom-1 rounded-3xl">
                        <h3 class="text-xl font-semibold mb-4">Kept by:</h3>
                        <p class="text-gray-600 text-xl">Nobody yet: staff keep it until an admin hands it to an organizer on the editor.</p>
                    </div>

                    <!-- Photo, name and the core info -->
                    <div class="p-8 shadow-custom-1 rounded-3xl">
                        <div class="mb-8">
                            <div class="w-48 h-64 mx-auto overflow-hidden rounded-3xl bg-gray-200 flex items-center justify-center">
                                <img v-if="props.collection?.image" :src="imageUrl + props.collection.image" :alt="props.collection.name" class="w-full h-full object-cover" />
                                <svg v-else class="w-1/3 h-1/3 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 21V4m0 0h12l-2 4 2 4H5"/></svg>
                            </div>
                        </div>
                        <h3 class="text-5xl leading-tight font-semibold mb-2 break-words hyphens-auto text-center">{{ props.collection?.name }}</h3>
                        <p class="text-gray-500 text-xl text-center">{{ props.collection?.public_url }}</p>
                        <!-- Purified on save (HostCollectionController::update), as a curated blurb is. -->
                        <div v-if="props.collection?.intro" class="mt-8 text-gray-600 text-xl text-center [&_p]:mb-4 [&_a]:underline" v-html="sanitizeBlurb(props.collection.intro)"></div>
                        <p v-else class="mt-8 text-gray-400 text-xl text-center">No info written yet.</p>
                    </div>

                    <!-- Editions so far -->
                    <div class="p-8 shadow-custom-1 rounded-3xl">
                        <h3 class="text-xl font-semibold mb-6">Editions</h3>
                        <p v-if="!props.collection?.editions?.length" class="text-gray-500 text-xl">None yet.</p>
                        <ul v-else class="space-y-3">
                            <li v-for="edition in props.collection.editions" :key="edition.id" class="flex items-center justify-between gap-4 text-xl">
                                <span>{{ edition.name }}<span v-if="edition.current" class="ml-3 text-sm px-3 py-1 rounded-full bg-black text-white align-middle">Current</span></span>
                                <span class="text-gray-500">{{ [edition.dates, `${edition.published_shows} of ${edition.shows} ${edition.shows === 1 ? 'show' : 'shows'} published`].filter(Boolean).join(' · ') }}</span>
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>

        <div class="flex-none flex border-t border-gray-200 bg-white justify-end items-center md:h-32">
            <div class="w-full px-6 py-6 md:px-8 flex flex-col md:flex-row gap-4 md:justify-end md:items-center">
                <p v-if="error && !showRejectModal" class="text-red-600 md:mr-auto" role="alert">{{ error }}</p>
                <a :href="props.collection?.public_url" target="_blank" class="px-6 py-3 rounded-lg transition-colors border border-black bg-white text-black hover:bg-gray-100">
                    <div class="flex items-center justify-center gap-2">Preview the page</div>
                </a>
                <a :href="props.collection?.edit_url" target="_blank" class="px-6 py-3 rounded-lg transition-colors border border-black bg-white text-black hover:bg-gray-100">
                    <div class="flex items-center justify-center gap-2">Open the editor</div>
                </a>

                <button
                    @click="showRejectModal = true"
                    :disabled="processing"
                    class="px-6 py-3 rounded-lg transition-colors border border-red-600 text-red-600 bg-white hover:bg-red-50 disabled:opacity-50"
                    data-collection-reject
                >
                    Reject
                </button>

                <button
                    @click="onApprove"
                    :disabled="processing"
                    class="px-6 py-3 rounded-lg transition-colors"
                    :class="processing ? 'bg-gray-300 text-gray-500 cursor-not-allowed' : 'bg-black text-white hover:bg-gray-800'"
                    data-collection-approve
                >
                    <div class="flex items-center justify-center gap-2">
                        <LoadingSpinner v-if="processing && isApproving" />
                        {{ processing && isApproving ? 'Approving...' : 'Approve' }}
                    </div>
                </button>
            </div>
        </div>

        <teleport to="body">
            <div v-if="showRejectModal" class="fixed inset-0 bg-black bg-opacity-50 flex items-end md:items-center justify-center z-50" data-collection-reject-ask>
                <div class="bg-white w-full md:max-w-2xl md:mx-4 md:rounded-2xl rounded-t-2xl shadow-xl flex flex-col max-h-[90vh]">
                    <div class="p-8 pb-6">
                        <h2 class="text-2xl font-bold mb-2">Send {{ props.collection?.name }} back?</h2>
                        <p class="text-gray-500 font-normal">Whoever runs the team that keeps it gets your reason by message and email. They can change the page and send it for review again.</p>
                    </div>
                    <div class="p-8 pt-0 overflow-y-auto flex-1">
                        <p class="text-gray-500 font-normal mb-4">Why</p>
                        <textarea
                            v-model="reason"
                            class="w-full text-xl border border-neutral-400 focus:border-black focus:shadow-[0_0_0_1.5px_black] rounded-2xl p-4"
                            placeholder="For example: This is a show, not a festival. List it as an event instead."
                            rows="3"
                        ></textarea>
                        <p v-if="error" class="text-red-600 mt-4">{{ error }}</p>
                    </div>
                    <div class="p-8 border-t border-neutral-400">
                        <div class="flex justify-end space-x-4">
                            <button @click="showRejectModal = false; error = ''" class="px-6 py-3 border border-neutral-400 rounded-2xl hover:bg-neutral-50 text-xl">Cancel</button>
                            <button
                                @click="onReject"
                                :disabled="processing || !reason.trim()"
                                class="px-6 py-3 bg-red-600 text-white rounded-2xl hover:bg-red-700 text-xl disabled:opacity-50 disabled:cursor-not-allowed"
                                data-collection-reject-yes
                            >
                                {{ processing ? 'Sending...' : 'Send it back' }}
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>

<script setup>
import { ref } from 'vue';
import axios from 'axios';
import { sanitizeBlurb } from '@/composables/useSanitize';
import LoadingSpinner from '@/GlobalComponents/loading-spinner.vue';

const props = defineProps({
    collection: { type: Object, required: true },
});

const imageUrl = import.meta.env.VITE_IMAGE_URL;
const error = ref('');
const processing = ref(false);
const isApproving = ref(false);
const showRejectModal = ref(false);
const reason = ref('');

const backToQueue = () => { window.location.href = '/admin/dashboard?view=approve-collections'; };

const onApprove = async () => {
    if (processing.value) return;
    try {
        processing.value = true;
        isApproving.value = true;
        await axios.post(`/api/admin/approve/collections/${props.collection.slug}/approve`);
        backToQueue();
    } catch (failure) {
        error.value = failure.response?.data?.message || 'That did not go through.';
        processing.value = false;
        isApproving.value = false;
    }
};

const onReject = async () => {
    if (processing.value || !reason.value.trim()) return;
    try {
        processing.value = true;
        error.value = '';
        await axios.post(`/api/admin/approve/collections/${props.collection.slug}/reject`, { reason: reason.value });
        backToQueue();
    } catch (failure) {
        error.value = failure.response?.data?.message || 'That did not go through.';
        processing.value = false;
    }
};
</script>
