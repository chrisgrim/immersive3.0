<template>
    <!-- Festival pages (collections in the code): made here by admins and handed
         to the organizer that keeps them. The page itself is edited at its
         hosting address, like a show run's. -->
    <div class="flex flex-col">
        <h1 class="text-2xl font-bold mb-6">Festivals</h1>
        <div class="flex flex-wrap gap-4 mb-6">
            <input v-model="keywords" name="collection_search" autocomplete="off" placeholder="Search by name..." class="w-auto max-w-[25rem] px-4 py-2 border border-gray-300 rounded-lg" @input="load(1)">
            <button v-if="isAdmin" class="px-4 py-2 bg-blue-500 text-white rounded-lg" @click="creating = !creating; message = ''">{{ creating ? 'Close' : 'New festival' }}</button>
        </div>

        <p v-if="message" class="mb-4 text-red-600">{{ message }}</p>

        <div v-if="creating" class="mb-8 p-6 border border-neutral-200 rounded-xl space-y-4" data-collection-create>
            <h2 class="text-xl font-bold">New festival</h2>
            <label class="block">Name
                <input v-model="draft.name" class="block w-full mt-1 px-4 py-2 border border-gray-300 rounded-lg" placeholder="Kick and Push Festival">
            </label>
            <label class="block">Address <span class="text-gray-500">(optional; made from the name when left empty)</span>
                <input v-model="draft.slug" class="block w-full mt-1 px-4 py-2 border border-gray-300 rounded-lg" placeholder="kick-and-push">
            </label>
            <div>
                Kept by: {{ draft.editor?.name ?? 'nobody yet' }}
                <button v-if="draft.editor" class="ml-2 underline" @click="draft.editor = null">Clear</button>
                <input v-model="draftEditorSearch" placeholder="Find the festival's organizer" class="block w-full mt-1 px-4 py-2 border border-gray-300 rounded-lg" @input="findOrganizers('draft')">
                <div class="flex flex-wrap gap-2 mt-2">
                    <button v-for="organizer in draftEditorResults" :key="organizer.id" class="px-3 py-1 border border-gray-300 rounded-lg" @click="draft.editor = organizer; draftEditorResults = []; draftEditorSearch = ''">{{ organizer.name }}</button>
                </div>
            </div>
            <div class="flex gap-4">
                <button class="px-4 py-2 bg-blue-500 text-white rounded-lg disabled:opacity-50" :disabled="busy || !draft.name.trim()" @click="create">Create</button>
            </div>
        </div>

        <div class="overflow-auto border border-neutral-200 rounded-xl">
            <table class="w-full">
                <thead class="bg-neutral-100">
                    <tr>
                        <th class="px-6 py-3 text-left text-xl font-medium text-gray-500">Festival</th>
                        <th class="px-6 py-3 text-left text-xl font-medium text-gray-500">Kept by</th>
                        <th class="px-6 py-3 text-left text-xl font-medium text-gray-500">Editions</th>
                        <th class="px-6 py-3 text-left text-xl font-medium text-gray-500">Public</th>
                        <th class="px-6 py-3"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="festival in festivals" :key="festival.id" class="border-t border-neutral-200">
                        <td class="px-6 py-3"><a :href="festival.public_url" target="_blank" class="underline">{{ festival.name }}</a></td>
                        <td class="px-6 py-3">{{ festival.editor?.name ?? '—' }}</td>
                        <td class="px-6 py-3">{{ festival.editions_count }}</td>
                        <td class="px-6 py-3">{{ festival.is_public ? 'Yes' : 'Not yet' }}</td>
                        <td class="px-6 py-3 text-right whitespace-nowrap">
                            <a :href="festival.edit_url" target="_blank" class="px-4 py-2 border border-gray-300 rounded-lg mr-2">Page and shows</a>
                            <button v-if="isAdmin" class="px-4 py-2 border border-gray-300 rounded-lg" @click="open(festival)">Edit</button>
                        </td>
                    </tr>
                    <tr v-if="!festivals.length" class="border-t border-neutral-200">
                        <td colspan="5" class="px-6 py-6 text-gray-500">No festivals yet.</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="editing" class="mt-8 p-6 border border-neutral-200 rounded-xl space-y-4" data-collection-editor>
            <h2 class="text-xl font-bold">{{ editing.name }}</h2>

            <label class="block">Name
                <input v-model="form.name" class="block w-full mt-1 px-4 py-2 border border-gray-300 rounded-lg">
            </label>
            <label class="block">Address
                <input v-model="form.slug" class="block w-full mt-1 px-4 py-2 border border-gray-300 rounded-lg">
            </label>
            <div>
                Kept by: {{ form.editor?.name ?? 'nobody' }}
                <button v-if="form.editor" class="ml-2 underline" @click="form.editor = null">Take it back</button>
                <input v-model="editorSearch" placeholder="Find an organizer" class="block w-full mt-1 px-4 py-2 border border-gray-300 rounded-lg" @input="findOrganizers('editor')">
                <div class="flex flex-wrap gap-2 mt-2">
                    <button v-for="organizer in editorResults" :key="organizer.id" class="px-3 py-1 border border-gray-300 rounded-lg" @click="form.editor = organizer; editorResults = []; editorSearch = ''">{{ organizer.name }}</button>
                </div>
            </div>
            <div class="flex gap-4">
                <button class="px-4 py-2 bg-blue-500 text-white rounded-lg" :disabled="busy" @click="save">Save</button>
                <a :href="editing.edit_url" target="_blank" class="px-4 py-2 border border-gray-300 rounded-lg">Page and shows</a>
                <button class="px-4 py-2 border border-gray-300 rounded-lg text-red-700" :disabled="busy" @click="remove">Delete</button>
                <button class="px-4 py-2" @click="editing = null">Close</button>
            </div>
        </div>

        <div v-if="lastPage > 1" class="flex gap-4 mt-6">
            <button :disabled="page <= 1" @click="load(page - 1)">Previous</button>
            <span>{{ page }} / {{ lastPage }}</span>
            <button :disabled="page >= lastPage" @click="load(page + 1)">Next</button>
        </div>
    </div>
</template>

<script setup>
import { onMounted, reactive, ref } from 'vue';
import axios from 'axios';

const isAdmin = window.Laravel?.user?.isAdmin ?? false;

const festivals = ref([]);
const keywords = ref('');
const page = ref(1);
const lastPage = ref(1);
const editing = ref(null);
const creating = ref(false);
const busy = ref(false);
const message = ref('');
const form = reactive({ name: '', slug: '', editor: null });
const draft = reactive({ name: '', slug: '', editor: null });
const editorSearch = ref('');
const editorResults = ref([]);
const draftEditorSearch = ref('');
const draftEditorResults = ref([]);

const reason = (failure) => Object.values(failure.response?.data?.errors ?? {}).flat()[0]
    ?? failure.response?.data?.message
    ?? 'That did not work.';

const load = async (to = 1) => {
    const response = await axios.get('/api/admin/collections', { params: { page: to, keywords: keywords.value } });
    festivals.value = response.data.data;
    page.value = response.data.current_page;
    lastPage.value = response.data.last_page;
};

const open = (festival) => {
    editing.value = festival;
    message.value = '';
    Object.assign(form, { name: festival.name, slug: festival.slug, editor: festival.editor });
};

const findOrganizers = async (which) => {
    const term = which === 'editor' ? editorSearch.value : draftEditorSearch.value;
    const results = term.trim() ? (await axios.get('/api/admin/manage/organizers', { params: { search: term } })).data.data : [];
    (which === 'editor' ? editorResults : draftEditorResults).value = results;
};

const act = async (call) => {
    busy.value = true;
    message.value = '';
    try {
        await call();
        editing.value = null;
        await load(page.value);
    } catch (failure) {
        message.value = reason(failure);
    } finally {
        busy.value = false;
    }
};

const create = () => act(async () => {
    await axios.post('/api/admin/collections', {
        name: draft.name,
        slug: draft.slug.trim() || null,
        editor_organizer_id: draft.editor?.id ?? null,
    });
    Object.assign(draft, { name: '', slug: '', editor: null });
    creating.value = false;
});

const save = () => act(() => axios.patch(`/api/admin/collections/${editing.value.slug}`, {
    name: form.name,
    slug: form.slug,
    editor_organizer_id: form.editor?.id ?? null,
}));

const remove = () => {
    if (confirm(`Delete ${editing.value.name}? Its page goes off the site.`)) {
        act(() => axios.delete(`/api/admin/collections/${editing.value.slug}`));
    }
};

onMounted(load);
</script>
