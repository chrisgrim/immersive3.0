<template>
    <!-- Add a festival: the venue steps' look (the logo and "Festival", a
         Questions? button, Back / Create at the bottom), one step: the name
         and which organizer runs it. Made, it opens its editor, where the
         words, photo, editions and shows are added. An invited team's page
         waits for a moderator; an admin's is published at once. A collection
         (setup.kind, admins only) is the same step with no organizer. -->
    <div class="relative w-full h-screen flex flex-col font-medium">
        <div class="h-24 md:h-[8.8rem] flex-none bg-white z-[1000]">
            <div class="px-8 md:px-[2.6rem] h-full flex justify-between items-center">
                <a :href="pagesUrl" :aria-label="isCollection ? 'Collections' : 'Your festivals'" class="flex items-center gap-3 md:gap-4 flex-shrink-0">
                    <img src="/storage/website-files/Everything_Immersive_logo_Short.png" alt="EI" class="w-12 h-12">
                    <span class="hidden sm:block h-[2.6rem] w-px bg-[#dddddd] translate-y-[0.2rem]" aria-hidden="true"></span>
                    <span class="hidden sm:block text-[1.6rem] leading-none font-semibold text-[#222222] translate-y-[0.8rem]">{{ isCollection ? 'Collection' : 'Festival' }}</span>
                </a>
                <div class="flex items-center gap-2 md:gap-3">
                    <a :href="`mailto:support@everythingimmersive.com?subject=Adding a ${noun}`" class="inline-flex items-center h-[3.6rem] md:h-[4rem] px-[1.3rem] md:px-[1.7rem] rounded-full border border-[#dddddd] hover:border-[#222222] bg-white text-[1.3rem] md:text-[1.4rem] font-semibold text-[#222222]">Questions?</a>
                    <a :href="pagesUrl" class="inline-flex items-center h-[3.6rem] md:h-[4rem] px-[1.3rem] md:px-[1.7rem] rounded-full border border-[#dddddd] hover:border-[#222222] bg-white text-[1.3rem] md:text-[1.4rem] font-semibold text-[#222222] whitespace-nowrap">Exit</a>
                </div>
            </div>
        </div>

        <div class="flex-1 overflow-y-auto pb-40 md:pb-20">
            <div class="w-full max-w-[64rem] mx-auto px-8 pt-16 md:py-16 md:min-h-full md:flex md:flex-col md:justify-center">
                <p v-if="error" class="mb-6 px-[1.6rem] py-[1.2rem] rounded-[1.2rem] bg-[#fff1f0] text-[#c13515] text-[1.4rem]" role="alert" data-step-error>{{ error }}</p>

                <main>
                    <h2 class="text-black">What is the {{ noun }} called?</h2>
                    <input v-model="name" type="text" autocomplete="off" maxlength="255" :placeholder="isCollection ? 'TERPECA 2026' : 'Kick and Push Festival'" class="mt-8 w-full p-6 text-[2.4rem] rounded-[1.2rem] border border-[#dddddd] focus:border-[#222222] focus:shadow-focus-black focus:outline-none" data-festival-name>
                    <p class="mt-3 text-[1.4rem] text-[#6a6a6a] font-normal">Its page address is made from the name{{ setup.admin ? '; you can change it on the editor' : '' }}.</p>

                    <p v-if="isCollection" class="mt-8 text-[1.5rem] text-[#6a6a6a] font-normal" data-collection-note>Only admins can make or edit a collection. It opens to visitors once a published show is in it.</p>
                    <h3 v-else class="mt-12 text-[1.8rem] font-medium text-[#222222]">Who runs it?</h3>

                    <!-- An invited team: the organizers of theirs that may add one. -->
                    <template v-if="!isCollection && !setup.admin">
                        <p v-if="!setup.organizers.length" class="mt-3 text-[1.5rem] text-[#6a6a6a] font-normal">None of your organizations has been invited to add festival pages yet.</p>
                        <div v-else class="mt-4 divide-y divide-[#ebebeb] rounded-[1.2rem] border border-[#dddddd]" data-festival-organizers>
                            <label v-for="organizer in setup.organizers" :key="organizer.id" class="flex items-center gap-4 px-[2rem] py-[1.6rem] cursor-pointer">
                                <input v-model="organizerId" type="radio" name="organizer" :value="organizer.id" class="w-[2rem] h-[2rem] accent-[#222222]">
                                <span class="text-[1.6rem] text-[#222222]">{{ organizer.name }}</span>
                            </label>
                        </div>
                    </template>

                    <!-- An admin: any organizer on EI. -->
                    <template v-else-if="!isCollection">
                        <div v-if="chosen" class="mt-4 flex items-center justify-between gap-4 px-[2rem] py-[1.6rem] rounded-[1.2rem] border border-[#222222]" data-festival-chosen>
                            <span class="text-[1.6rem] text-[#222222] truncate">{{ chosen.name }}</span>
                            <button type="button" class="flex-shrink-0 text-[1.4rem] font-semibold underline" @click="chosen = null">Change</button>
                        </div>
                        <template v-else>
                            <input v-model="search" type="search" autocomplete="off" placeholder="Find the organizer by name" class="mt-4 w-full p-4 text-[1.6rem] font-normal rounded-[1.2rem] border border-[#dddddd] focus:border-[#222222] focus:outline-none" data-festival-organizer-search @input="find">
                            <div v-if="results.length" class="mt-2 divide-y divide-[#ebebeb] rounded-[1.2rem] border border-[#dddddd] max-h-[24rem] overflow-y-auto" data-festival-organizer-results>
                                <button v-for="organizer in results" :key="organizer.id" type="button" class="w-full text-left px-[2rem] py-[1.4rem] text-[1.5rem] text-[#222222] hover:bg-[#f7f7f7]" @click="chosen = organizer; results = []; search = ''">{{ organizer.name }}</button>
                            </div>
                            <p v-else-if="searching" class="mt-3 text-[1.4rem] text-[#6a6a6a] font-normal">Searching…</p>
                        </template>
                    </template>
                </main>
            </div>
        </div>

        <div class="fixed md:relative bottom-0 left-0 right-0 w-full flex-none bg-white z-[1000]">
            <div class="w-full h-[0.6rem] bg-[#222222]"></div>
            <div class="flex justify-between items-center gap-4 px-6 py-6 md:px-[2.6rem] md:py-[1.6rem]">
                <a :href="pagesUrl" class="px-[1rem] py-[1rem] -ml-[1rem] rounded-lg text-[1.6rem] font-semibold text-[#222222] hover:underline hover:bg-[#f7f7f7]">Back</a>
                <button type="button" :disabled="busy || !canCreate" class="h-[4.8rem] px-[3.8rem] rounded-[0.8rem] text-[1.6rem] font-semibold text-white transition-colors" :class="busy || !canCreate ? 'bg-[#dddddd]' : 'bg-[#222222] hover:bg-black'" data-create @click="create">
                    {{ busy ? 'Creating…' : `Create ${noun}` }}
                </button>
            </div>
        </div>
    </div>
</template>

<script setup>
import { computed, ref } from 'vue';
import axios from 'axios';

const props = defineProps({
    // { kind, pages_url, admin: bool, organizers: [{ id, name }] } (an invited team's organizers; empty for an admin)
    setup: { type: Object, default: () => ({ admin: false, organizers: [] }) },
});

const noun = computed(() => props.setup.kind ?? 'festival');
const isCollection = computed(() => noun.value === 'collection');
const pagesUrl = computed(() => props.setup.pages_url ?? '/hosting/festivals');

const name = ref('');
// An invited team picks one of theirs (the only one is picked already); an admin searches.
const organizerId = ref(props.setup.organizers?.length === 1 ? props.setup.organizers[0].id : null);
const chosen = ref(null);
const search = ref('');
const results = ref([]);
const searching = ref(false);
const busy = ref(false);
const error = ref('');

const canCreate = computed(() => name.value.trim().length > 0 && (isCollection.value || (props.setup.admin ? chosen.value !== null : organizerId.value !== null)));

let timer = null;
const find = () => {
    clearTimeout(timer);
    const term = search.value.trim();
    if (!term) {
        results.value = [];
        searching.value = false;
        return;
    }
    searching.value = true;
    timer = setTimeout(async () => {
        try {
            const response = await axios.get('/api/admin/manage/organizers', { params: { search: term } });
            if (search.value.trim() === term) results.value = (response.data.data ?? []).map((organizer) => ({ id: organizer.id, name: organizer.name }));
        } catch {
            results.value = [];
        } finally {
            searching.value = false;
        }
    }, 250);
};

const create = async () => {
    if (busy.value || !canCreate.value) return;
    busy.value = true;
    error.value = '';
    try {
        const response = await axios.post(pagesUrl.value, {
            name: name.value.trim(),
            ...(isCollection.value ? {} : { organizer_id: props.setup.admin ? chosen.value.id : organizerId.value }),
        });
        window.location.href = response.data.collection.open_url;
    } catch (failure) {
        error.value = Object.values(failure.response?.data?.errors ?? {}).flat()[0]
            ?? failure.response?.data?.message
            ?? 'That did not work. Please try again.';
        busy.value = false;
    }
};
</script>
