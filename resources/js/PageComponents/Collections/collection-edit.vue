<template>
    <!-- The show run editor's layout (project-edit.vue): section cards on the
         left, the chosen section on the right, Update pinned to the bottom.
         A festival's editor, and a collection's (isCollection, admins only):
         its parts are lists in an order, with no dates and none leading. -->
    <div class="relative text-1xl font-medium w-full min-h-[calc(100vh-8rem)] md:h-[calc(100vh-8rem)] flex flex-col">
        <div class="flex-1 md:flex md:h-full">
            <div class="mx-auto flex flex-1 md:min-w-0 flex-col md:flex-row">
                <!-- Section cards -->
                <div
                    class="flex-shrink-0 overflow-y-auto border-r border-gray-200 w-full md:w-[32rem] lg-air:w-[40rem] xl-air:w-[56rem] lg-air:block"
                    :class="{ 'hidden': currentSection }">
                    <div class="flex items-center justify-center">
                        <nav class="relative flex flex-col items-center flex-shrink-0 w-full mx-auto pt-12">
                            <div class="w-full flex items-center gap-4 py-8 z-50 bg-white p-10 lg-air:max-w-[40rem]">
                                <button
                                    @click="goBack"
                                    aria-label="Go back"
                                    class="inline-flex items-center justify-center w-16 h-16 rounded-full bg-neutral-100 hover:bg-neutral-200 transition-colors flex-shrink-0"
                                >
                                    <svg class="w-8 h-8" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M19 12H5"/>
                                        <path d="M12 19l-7-7 7-7"/>
                                    </svg>
                                </button>
                                <a :href="page.public_url" class="ml-4 text-3xl md:text-5xl font-semibold truncate hover:underline">{{ isCollection ? 'Collection' : 'Festival' }}</a>
                            </div>

                            <div class="w-full flex flex-col md:items-center overflow-y-auto max-h-[calc(100vh-11rem)] md:max-h-[calc(100vh-20rem)]">
                                <div class="w-full space-y-10 lg-air:max-w-[40rem] p-10 mb-20">
                                    <!-- Not open to visitors yet: why (in review, sent back, no published show). -->
                                    <div v-if="page.status_note" class="p-6 rounded-2xl text-xl font-normal" :class="page.status === 'n' ? 'bg-[#fff1f0] text-[#b45309]' : 'bg-neutral-100 text-neutral-700'" data-status-note>
                                        <p>{{ page.status_note }}</p>
                                        <p v-if="page.status === 'n' && page.rejection_reason" class="mt-2 text-neutral-700">Reason: {{ page.rejection_reason }}</p>
                                        <button v-if="page.status === 'n'" type="button" :disabled="busy" class="mt-4 px-6 py-3 rounded-lg bg-black text-white hover:bg-gray-800 disabled:opacity-50" data-send-again @click="sendAgain">Send again</button>
                                    </div>

                                    <button @click="handleNavigation('Name')" :class="cardClass('Name')">
                                        <h3 class="text-xl font-semibold mb-4 text-black">Name and info</h3>
                                        <p class="text-4xl text-neutral-600 mb-4 break-words hyphens-auto overflow-hidden">{{ page.name || 'No name set' }}</p>
                                        <p class="text-neutral-500 text-2xl line-clamp-3 leading-tight break-words hyphens-auto overflow-hidden">{{ introPreview || 'No info yet' }}</p>
                                    </button>

                                    <button @click="handleNavigation('Photos')" :class="cardClass('Photos')">
                                        <h3 class="text-xl font-semibold mb-4 text-black">Photo</h3>
                                        <div class="flex justify-center mb-8">
                                            <img v-if="page.photos[0]" :src="`${imageUrl}${page.photos[0].url}`" class="w-32 h-40 rounded-2xl object-cover" alt="Main photo" />
                                            <div v-else class="w-32 h-40 rounded-2xl bg-neutral-200 flex items-center justify-center text-neutral-400 text-center">No photo</div>
                                        </div>
                                    </button>

                                    <button @click="handleNavigation('Editions')" :class="cardClass('Editions')">
                                        <h3 class="text-xl font-semibold mb-4 text-black">{{ isCollection ? 'Lists and shows' : 'Editions and shows' }}</h3>
                                        <p class="text-4xl text-neutral-600">{{ page.editions.length }}</p>
                                        <p class="text-neutral-500 text-2xl">{{ part }}{{ page.editions.length === 1 ? '' : 's' }}<span v-if="currentEdition"> · {{ currentEdition.name }} is current, {{ currentEdition.events.length }} {{ currentEdition.events.length === 1 ? 'show' : 'shows' }}</span></p>
                                    </button>

                                    <!-- Admins only: the address, who keeps the page, and taking it down. -->
                                    <button v-if="page.manage" @click="handleNavigation('Settings')" :class="cardClass('Settings')" data-settings-card>
                                        <h3 class="text-xl font-semibold mb-4 text-black">Settings <span class="ml-2 text-lg font-medium px-3 py-1 rounded-full bg-neutral-200 text-neutral-700 align-middle">Admin</span></h3>
                                        <p class="text-2xl text-neutral-600 break-all">{{ page.public_url }}</p>
                                        <p class="text-neutral-500 text-2xl">{{ isCollection ? 'Admins only' : `Kept by ${page.editor?.name ?? 'nobody yet (staff)'}` }}</p>
                                    </button>
                                </div>
                            </div>
                        </nav>
                    </div>
                </div>

                <!-- The chosen section -->
                <div
                    class="md:flex-1 md:min-w-0 flex-col md:h-full w-full md:w-auto transition-all duration-300"
                    :class="currentSection ? 'flex' : 'hidden md:flex'">
                    <div v-if="isMobile && currentSection" class="relative bg-white px-8 pt-12 pb-4">
                        <button
                            @click="handleNavigation(null)"
                            aria-label="Back to sections"
                            class="inline-flex items-center justify-center w-16 h-16 rounded-full bg-gray-100 hover:bg-gray-200 transition-colors"
                        >
                            <svg class="w-8 h-8" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M19 12H5"/>
                                <path d="M12 19l-7-7 7-7"/>
                            </svg>
                        </button>
                    </div>

                    <div class="flex-1 md:overflow-y-auto">
                        <div class="w-full xl:w-2/3 mx-auto" :class="currentSection ? 'pt-4 pb-40 md:pt-40 md:pb-40' : 'pt-20 md:pt-40 md:pb-40'">
                            <div class="p-8">
                                <!-- Kept mounted so unsaved photo changes survive switching sections. -->
                                <main v-show="currentStep === 'Photos'" class="w-full min-h-fit">
                                    <PhotoGalleryEdit ref="gallery" :photos="page.photos" :max="page.max_photos" shape="portrait" :noun="noun" />
                                </main>

                                <main v-if="currentStep === 'Name'" class="w-full min-h-fit">
                                    <h2>What's the {{ noun }} called?</h2>
                                    <textarea
                                        v-model="form.name"
                                        rows="2"
                                        maxlength="255"
                                        :placeholder="`Enter the ${noun}'s name`"
                                        class="text-4xl p-4 border rounded-2xl mt-6 block w-full border-[#222222] focus:border-black focus:shadow-focus-black"
                                    />
                                    <p class="text-black font-medium mt-10 mb-2">About the {{ noun }}</p>
                                    <p class="text-gray-500 mb-4">{{ isCollection ? 'The words at the top of the page: what this collection is and how its shows were picked.' : 'The core info at the top of the page: what it is, where and when it happens, how tickets work, who runs it.' }}</p>
                                    <RichText v-model="form.intro" />
                                </main>

                                <main v-else-if="currentStep === 'Editions'" class="w-full min-h-fit">
                                    <h2>{{ isCollection ? 'Lists' : 'Editions' }}</h2>
                                    <p v-if="isCollection" class="text-gray-500 mt-4">Split the collection into lists ("Winners", "Finalists"), or keep just one. They all show on the page, in this order, and each has its own link.</p>
                                    <p v-else class="text-gray-500 mt-4">Name each edition by its year ("2027", or "2027 Winter" when a year has two). A new edition leads the page; every older one folds into Past editions.</p>

                                    <!-- New edition -->
                                    <form class="mt-8 p-6 border border-neutral-200 rounded-2xl flex flex-wrap items-end gap-4" @submit.prevent="addEdition">
                                        <label class="flex-1 min-w-[12rem]">
                                            <span class="block text-neutral-500 mb-1">{{ isCollection ? 'List' : 'Edition' }}</span>
                                            <input v-model="newEdition.name" type="text" maxlength="60" :placeholder="isCollection ? 'Winners' : '2027'" class="w-full p-3 border rounded-xl border-[#222222]" required />
                                        </label>
                                        <label v-if="!isCollection">
                                            <span class="block text-neutral-500 mb-1">Starts</span>
                                            <input v-model="newEdition.starts_on" type="date" class="p-3 border rounded-xl border-[#222222]" />
                                        </label>
                                        <label v-if="!isCollection">
                                            <span class="block text-neutral-500 mb-1">Ends</span>
                                            <input v-model="newEdition.ends_on" type="date" class="p-3 border rounded-xl border-[#222222]" />
                                        </label>
                                        <button type="submit" class="px-6 py-3 rounded-lg bg-black text-white hover:bg-gray-800 disabled:opacity-50" :disabled="busy || !newEdition.name.trim()">Add {{ part }}</button>
                                    </form>

                                    <!-- Each edition -->
                                    <div class="mt-8 space-y-6">
                                        <div v-for="(edition, index) in page.editions" :key="edition.id" class="p-6 border rounded-2xl" :class="edition.current ? 'border-[#222222]' : 'border-neutral-200'" :data-edition="edition.id">
                                            <div class="flex flex-wrap items-start justify-between gap-4">
                                                <div class="min-w-0">
                                                    <p class="text-2xl text-black">{{ edition.name }} <template v-if="!isCollection"><span v-if="edition.current" class="ml-2 text-lg font-medium px-3 py-1 rounded-full bg-[#222222] text-white align-middle">Current</span><span v-else class="ml-2 text-lg text-neutral-500 align-middle">Past</span></template></p>
                                                    <p class="text-neutral-500"><template v-if="!isCollection">{{ edition.dates || 'No dates set' }} · </template>{{ edition.events.length }} {{ edition.events.length === 1 ? 'show' : 'shows' }}</p>
                                                </div>
                                                <div class="flex flex-wrap gap-3">
                                                    <button v-if="isCollection && index > 0" type="button" class="px-4 py-2 rounded-lg border border-black hover:bg-gray-100 disabled:opacity-50" :disabled="busy" data-move-up @click="moveUp(index)">Move up</button>
                                                    <button v-if="!isCollection && !edition.current" type="button" class="px-4 py-2 rounded-lg border border-black hover:bg-gray-100 disabled:opacity-50" :disabled="busy" @click="makeCurrent(edition)">Make current</button>
                                                    <button type="button" class="px-4 py-2 rounded-lg border border-neutral-300 hover:bg-gray-100" @click="editing === edition.id ? (editing = null) : openEdition(edition)">{{ editing === edition.id ? 'Close' : (isCollection ? 'Rename' : 'Name and dates') }}</button>
                                                    <button type="button" class="px-4 py-2 rounded-lg text-red-700 hover:bg-red-50 disabled:opacity-50" :disabled="busy" @click="removeEdition(edition)">Delete</button>
                                                </div>
                                            </div>

                                            <!-- Name and dates -->
                                            <form v-if="editing === edition.id" class="mt-6 p-4 bg-neutral-50 rounded-xl flex flex-wrap items-end gap-4" @submit.prevent="saveEdition(edition)">
                                                <label class="flex-1 min-w-[12rem]">
                                                    <span class="block text-neutral-500 mb-1">{{ isCollection ? 'List' : 'Edition' }}</span>
                                                    <input v-model="editionForm.name" type="text" maxlength="60" class="w-full p-3 border rounded-xl border-[#222222]" required />
                                                </label>
                                                <label v-if="!isCollection">
                                                    <span class="block text-neutral-500 mb-1">Starts</span>
                                                    <input v-model="editionForm.starts_on" type="date" class="p-3 border rounded-xl border-[#222222]" />
                                                </label>
                                                <label v-if="!isCollection">
                                                    <span class="block text-neutral-500 mb-1">Ends</span>
                                                    <input v-model="editionForm.ends_on" type="date" class="p-3 border rounded-xl border-[#222222]" />
                                                </label>
                                                <button type="submit" class="px-6 py-3 rounded-lg bg-black text-white hover:bg-gray-800 disabled:opacity-50" :disabled="busy">Save</button>
                                            </form>

                                            <!-- The shows, in order: drag to reorder, the cross removes. -->
                                            <draggable
                                                v-if="edition.events.length"
                                                :list="edition.events"
                                                item-key="id"
                                                handle="[data-handle]"
                                                class="mt-6 space-y-3"
                                                :animation="200"
                                                ghost-class="opacity-40"
                                                @start="holdOrder(edition)"
                                                @end="reorder(edition)"
                                            >
                                                <template #item="{ element }">
                                                    <div class="flex items-center gap-4 p-3 border border-neutral-200 rounded-2xl bg-white" :data-show="element.id">
                                                        <button type="button" data-handle aria-label="Drag to reorder" class="cursor-grab active:cursor-grabbing text-neutral-400 hover:text-black px-1">
                                                            <svg class="w-6 h-6" fill="currentColor" viewBox="0 0 24 24"><circle cx="9" cy="6" r="1.5"/><circle cx="15" cy="6" r="1.5"/><circle cx="9" cy="12" r="1.5"/><circle cx="15" cy="12" r="1.5"/><circle cx="9" cy="18" r="1.5"/><circle cx="15" cy="18" r="1.5"/></svg>
                                                        </button>
                                                        <div class="w-12 h-16 rounded-xl overflow-hidden bg-neutral-100 flex-shrink-0">
                                                            <img v-if="element.image" :src="`${imageUrl}${element.image}`" alt="" class="w-full h-full object-cover" />
                                                        </div>
                                                        <div class="min-w-0 flex-1">
                                                            <a v-if="!element.hidden" :href="element.public_url" target="_blank" class="text-2xl text-black hover:underline block truncate">{{ element.name }}</a>
                                                            <p v-else class="text-2xl text-neutral-500 block truncate">A show that isn't public right now</p>
                                                            <p class="text-neutral-500 truncate">{{ [element.organizer?.name, element.place, element.dates].filter(Boolean).join(' · ') }}</p>
                                                            <p v-if="element.status !== 'p'" class="text-[#b45309]">Not published: it stays off the page until it is.</p>
                                                        </div>
                                                        <button type="button" aria-label="Remove this show" class="w-10 h-10 rounded-full hover:bg-neutral-100 flex items-center justify-center flex-shrink-0 disabled:opacity-50" :disabled="busy" @click="removeShow(edition, element)">
                                                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                                                        </button>
                                                    </div>
                                                </template>
                                            </draggable>
                                            <p v-else class="mt-6 text-neutral-500">No shows in this {{ part }} yet.</p>

                                            <!-- Add a show: search every published listing on EI. One
                                                 search box's state, shared: focusing another edition's
                                                 box starts clean, a click anywhere else folds the list. -->
                                            <div class="mt-4 relative" v-click-outside="() => closePicker(edition.id)">
                                                <input
                                                    :value="picking === edition.id ? keywords : ''"
                                                    type="search"
                                                    placeholder="Add a show: type its name"
                                                    autocomplete="off"
                                                    class="w-full p-3 border rounded-xl border-neutral-300 focus:border-[#222222]"
                                                    @focus="pick(edition)"
                                                    @input="search(edition, $event.target.value)"
                                                    @keydown.esc="picking = null; results = []"
                                                />
                                                <div v-if="picking === edition.id && (results.length || searching || keywords.length >= 2)" class="absolute z-20 left-0 right-0 mt-2 bg-white border border-neutral-200 rounded-2xl shadow-lg overflow-hidden" data-results>
                                                    <p v-if="searching" class="p-4 text-neutral-500">Searching…</p>
                                                    <p v-else-if="!results.length" class="p-4 text-neutral-500">No published show by that name.</p>
                                                    <button
                                                        v-for="hit in results"
                                                        :key="hit.id"
                                                        type="button"
                                                        class="w-full flex items-center gap-4 p-3 text-left hover:bg-neutral-50 disabled:opacity-50"
                                                        :disabled="busy || edition.events.some((event) => event.id === hit.id)"
                                                        @click="addShow(edition, hit)"
                                                    >
                                                        <div class="w-10 h-14 rounded-lg overflow-hidden bg-neutral-100 flex-shrink-0">
                                                            <img v-if="hit.image" :src="`${imageUrl}${hit.image}`" alt="" class="w-full h-full object-cover" />
                                                        </div>
                                                        <div class="min-w-0 flex-1">
                                                            <p class="text-2xl text-black truncate">{{ hit.name }}</p>
                                                            <p class="text-neutral-500 truncate">{{ [hit.organizer?.name, hit.place, hit.dates].filter(Boolean).join(' · ') }}</p>
                                                        </div>
                                                        <span v-if="edition.events.some((event) => event.id === hit.id)" class="text-neutral-400">Added</span>
                                                    </button>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </main>

                                <main v-else-if="currentStep === 'Settings' && page.manage" class="w-full min-h-fit" data-settings>
                                    <!-- Admins only (EventCollectionPolicy::update/delete): what the old
                                         admin screen held. The keeper's team never sees this section. -->
                                    <h2>Settings</h2>
                                    <p class="text-gray-500 mt-4">{{ isCollection ? "Admins only, like the rest of this collection. The page's address." : "Admins only. The page's address and the organizer it belongs to." }}</p>

                                    <p class="text-black font-medium mt-10 mb-2">Address</p>
                                    <div class="flex items-center rounded-2xl border border-[#222222] overflow-hidden focus-within:shadow-focus-black">
                                        <span class="pl-4 text-neutral-500 flex-shrink-0">{{ addressPrefix }}</span>
                                        <input v-model="settings.slug" type="text" maxlength="255" autocomplete="off" class="flex-1 min-w-0 p-4 border-0 text-2xl focus:ring-0 focus:outline-none" data-settings-slug />
                                    </div>
                                    <p class="text-gray-500 mt-2">A changed address keeps the old one as a redirect.</p>

                                    <template v-if="!isCollection">
                                    <p class="text-black font-medium mt-10 mb-2">Belongs to</p>
                                    <div v-if="settings.editor" class="flex items-center justify-between gap-4 p-4 rounded-2xl border border-[#222222]" data-settings-editor>
                                        <span class="text-2xl text-black truncate">{{ settings.editor.name }}</span>
                                        <button type="button" class="flex-shrink-0 underline" @click="settings.editor = null">Change</button>
                                    </div>
                                    <p v-else class="text-neutral-500">A festival always belongs to an organizer. Find the new one by name.</p>
                                    <input v-if="!settings.editor" v-model="editorSearch" type="search" autocomplete="off" placeholder="Find an organizer by name" class="mt-3 w-full p-3 border rounded-xl border-neutral-300 focus:border-[#222222]" data-settings-editor-search @input="findOrganizers" />
                                    <div v-if="editorResults.length" class="mt-2 border border-neutral-200 rounded-2xl overflow-hidden divide-y divide-neutral-100" data-settings-editor-results>
                                        <button v-for="organizer in editorResults" :key="organizer.id" type="button" class="w-full text-left p-3 hover:bg-neutral-50" @click="settings.editor = organizer; editorResults = []; editorSearch = ''">{{ organizer.name }}</button>
                                    </div>
                                    </template>

                                    <div class="mt-10 flex flex-wrap gap-4">
                                        <button type="button" class="px-6 py-3 rounded-lg bg-black text-white hover:bg-gray-800 disabled:opacity-50" :disabled="busy || (!isCollection && !settings.editor)" data-settings-save @click="saveSettings">Save settings</button>
                                        <button type="button" class="px-6 py-3 rounded-lg border border-red-600 text-red-600 hover:bg-red-50 disabled:opacity-50" :disabled="busy" data-settings-delete @click="removeFestival">Delete this {{ noun }}</button>
                                    </div>
                                </main>
                            </div>
                        </div>
                    </div>

                    <div class="flex border-t border-gray-200 bg-white h-32 justify-end items-center fixed bottom-0 inset-x-0 z-[401] md:static md:z-auto">
                        <div class="px-8 py-6 flex gap-4">
                            <!-- Settings has its own Save: this one saves the words and the photo. -->
                            <button
                                v-if="currentStep !== 'Settings'"
                                @click="save"
                                :disabled="busy"
                                class="px-6 py-3 rounded-lg transition-colors"
                                :class="busy ? 'bg-gray-300 text-gray-500 cursor-not-allowed' : 'bg-black text-white hover:bg-gray-800'"
                            >
                                {{ busy ? 'Updating...' : 'Update' }}
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- The organizer edit page's toasts -->
        <div v-if="toast" class="fixed top-36 right-4 z-50 bg-white rounded-xl shadow-lg p-4 max-w-sm border">
            <div class="flex items-center gap-3">
                <svg v-if="toast.ok" class="w-6 h-6 text-green-500 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                <svg v-else class="w-6 h-6 text-red-500 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                <p class="text-gray-600">{{ toast.text }}</p>
            </div>
        </div>

        <NavBarMobile v-if="isMobile && !currentSection" :user="user" />
    </div>
</template>

<script setup>
import { computed, reactive, ref } from 'vue';
import axios from 'axios';
import draggable from 'vuedraggable';
import PhotoGalleryEdit from '../Projects/photo-gallery-edit.vue';
import RichText from '../../GlobalComponents/rich-text.vue';
import NavBarMobile from '../Nav/nav-bar-mobile.vue';

const props = defineProps({
    collection: { type: Object, required: true },
    user: { type: Object, default: () => ({}) },
});

const imageUrl = import.meta.env.VITE_IMAGE_URL;
const page = ref(props.collection);
const busy = ref(false);
// What this page is, and what its parts are called.
const isCollection = computed(() => page.value.kind === 'collection');
const noun = computed(() => (isCollection.value ? 'collection' : 'festival'));
const part = computed(() => (isCollection.value ? 'list' : 'edition'));
const capital = (word) => word[0].toUpperCase() + word.slice(1);
const toast = ref(null);
const gallery = ref(null);
const currentStep = ref('Name');
const currentSection = ref(null);
const isMobile = computed(() => window?.Laravel?.isMobile ?? false);

const formFrom = (collection) => ({
    name: collection.name,
    intro: collection.intro ?? '',
});
const form = reactive(formFrom(props.collection));

const currentEdition = computed(() => page.value.editions.find((edition) => edition.current) ?? null);
// The info card shows the words only.
const introPreview = computed(() => (page.value.intro ?? '').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim());

const cardClass = (step) => [
    'flex flex-col w-full p-8 text-left rounded-3xl cursor-pointer hover:bg-neutral-50 transition-all duration-200',
    currentStep.value === step ? 'border-[#222222] shadow-focus-black bg-neutral-50' : 'border border-neutral-200',
];

const handleNavigation = (section) => {
    if (isMobile.value) {
        currentSection.value = section;
    }
    if (section) {
        currentStep.value = section;
    }
};

const goBack = () => window.history.back();

const show = (ok, text) => {
    toast.value = { ok, text };
    setTimeout(() => { toast.value = null; }, ok ? 3000 : 5000);
};

const run = async (call, done, resetsWords = false) => {
    busy.value = true;
    try {
        const response = await call();
        page.value = response.data;
        // Only a save of the words resets the form from the server: adding
        // an edition or a show must not throw away words not saved yet.
        if (typeof resetsWords === 'function' ? resetsWords() : resetsWords) Object.assign(form, formFrom(response.data));
        if (done) show(true, done);
        return response;
    } catch (failure) {
        show(false, Object.values(failure.response?.data?.errors ?? {}).flat()[0]
            ?? failure.response?.data?.message
            ?? 'That did not work. Please try again.');
        return null;
    } finally {
        busy.value = false;
    }
};

const base = () => page.value.edit_base;
// "/festival/", from the page's own address: the server spells it once (EventCollection::PATHS).
const addressPrefix = computed(() => page.value.public_url.slice(0, page.value.public_url.lastIndexOf('/') + 1));

// Sent back by a moderator: words typed and not saved yet go with it.
const sendAgain = async () => {
    if (await save()) await run(() => axios.post(`${base()}/submit`), 'Sent for review');
};

// Update saves the words, then the photo if it changed. Words typed while
// it was saving are kept: the form takes the server's copy only if it still
// holds what was sent.
const save = () => {
    const sent = { name: form.name, intro: form.intro };
    return run(async () => {
    let response = await axios.post(base(), sent);
    page.value = response.data;
    if (gallery.value?.changed) {
        response = await axios.post(`${base()}/photos`, gallery.value.formData());
        gallery.value.reset(response.data.photos);
    }
    return response;
    }, `${capital(noun.value)} updated`, () => form.name === sent.name && form.intro === sent.intro);
};

// ----- editions -----

const newEdition = reactive({ name: '', starts_on: '', ends_on: '' });
const editing = ref(null);
const editionForm = reactive({ name: '', starts_on: '', ends_on: '' });

const dates = (edition) => ({ name: edition.name.trim(), ...(isCollection.value ? {} : { starts_on: edition.starts_on || null, ends_on: edition.ends_on || null }) });

const addEdition = async () => {
    const saved = await run(() => axios.post(`${base()}/editions`, dates(newEdition)));
    if (saved && isCollection.value) show(true, 'List added');
    else if (saved) show(true, saved.data.current_edition_id === Math.max(...saved.data.editions.map((e) => e.id))
        ? 'Edition added: it is the current one now'
        : 'Edition added to the past years');
    if (saved) Object.assign(newEdition, { name: '', starts_on: '', ends_on: '' });
};

const openEdition = (edition) => {
    editing.value = edition.id;
    Object.assign(editionForm, { name: edition.name, starts_on: edition.starts_on ?? '', ends_on: edition.ends_on ?? '' });
};

const saveEdition = async (edition) => {
    const saved = await run(() => axios.post(`${base()}/editions/${edition.id}`, dates(editionForm)), `${capital(part.value)} updated`);
    if (saved) editing.value = null;
};

const makeCurrent = (edition) => run(() => axios.post(`${base()}/editions/${edition.id}/current`), `${edition.name} leads the page now`);

// A collection's lists: this one changes places with the one above it.
const moveUp = (index) => {
    const ids = page.value.editions.map((list) => list.id);
    [ids[index - 1], ids[index]] = [ids[index], ids[index - 1]];
    return run(() => axios.post(`${base()}/order`, { list_ids: ids }), 'List moved up');
};

const removeEdition = (edition) => {
    if (confirm(`Delete the ${edition.name} ${part.value}? Its list of shows goes with it; the shows themselves are untouched.`)) {
        run(() => axios.delete(`${base()}/editions/${edition.id}`), `${capital(part.value)} deleted`);
    }
};

// ----- shows in an edition -----

const picking = ref(null);
const keywords = ref('');
const results = ref([]);
const searching = ref(false);
let searchTimer = null;

// Focus in an edition's box. Coming from another edition's, what was typed
// there and found for it is dropped (a search still pending with it);
// back in the same box, it is all still there.
const pick = (edition) => {
    if (picking.value !== edition.id) {
        clearTimeout(searchTimer);
        searching.value = false;
        keywords.value = '';
        results.value = [];
    }
    picking.value = edition.id;
};

// A click anywhere but in this edition's box folds its list up.
const closePicker = (editionId) => {
    if (picking.value === editionId) picking.value = null;
};

const search = (edition, typed) => {
    picking.value = edition.id;
    keywords.value = typed;
    clearTimeout(searchTimer);
    if (typed.trim().length < 2) {
        results.value = [];
        return;
    }
    searching.value = true;
    searchTimer = setTimeout(async () => {
        try {
            const response = await axios.get(`${base()}/events`, { params: { keywords: typed.trim() } });
            if (keywords.value === typed) results.value = response.data;
        } catch {
            results.value = [];
        } finally {
            searching.value = false;
        }
    }, 250);
};

const addShow = async (edition, hit) => {
    const saved = await run(() => axios.post(`${base()}/editions/${edition.id}/events`, { event_id: hit.id }), `Added ${hit.name}`);
    if (saved) {
        keywords.value = '';
        results.value = [];
        picking.value = null;
    }
};

const removeShow = (edition, event) => run(() => axios.delete(`${base()}/editions/${edition.id}/events/${event.id}`), event.name ? `Removed ${event.name}` : 'Removed the show');

// ----- admin-only settings -----

const settings = reactive({ slug: props.collection.slug, editor: props.collection.editor });
const editorSearch = ref('');
const editorResults = ref([]);
let editorTimer = null;

const findOrganizers = () => {
    clearTimeout(editorTimer);
    const term = editorSearch.value.trim();
    if (!term) {
        editorResults.value = [];
        return;
    }
    editorTimer = setTimeout(async () => {
        try {
            const response = await axios.get('/api/admin/manage/organizers', { params: { search: term } });
            if (editorSearch.value.trim() === term) editorResults.value = (response.data.data ?? []).map((organizer) => ({ id: organizer.id, name: organizer.name }));
        } catch {
            editorResults.value = [];
        }
    }, 250);
};

// A changed address moves the editor too: the page reloads at the new one.
const saveSettings = async () => {
    const saved = await run(() => axios.post(`${base()}/settings`, {
        slug: settings.slug.trim(),
        ...(isCollection.value ? {} : { editor_organizer_id: settings.editor.id }),
    }), 'Settings saved');
    if (saved && saved.data.edit_base !== props.collection.edit_base) {
        window.location.href = `${saved.data.edit_base}/edit`;
    } else if (saved) {
        Object.assign(settings, { slug: saved.data.slug, editor: saved.data.editor });
    }
};

const removeFestival = async () => {
    if (!confirm(`Delete ${page.value.name}? Its page goes off the site.`)) return;
    busy.value = true;
    try {
        const response = await axios.delete(base());
        window.location.href = response.data.redirect ?? page.value.festivals_url;
    } catch (failure) {
        show(false, failure.response?.data?.message ?? 'That did not work. Please try again.');
        busy.value = false;
    }
};

// vuedraggable has moved the row by the time @end fires, so the order the
// edition had is taken at @start and put back if the server refuses the new
// one (a teammate added or removed a show meanwhile, the network dropped):
// the list on screen never shows an order that was not saved.
let orderBefore = null;
const holdOrder = (edition) => { orderBefore = edition.events.slice(); };

const reorder = async (edition) => {
    const before = orderBefore;
    orderBefore = null;
    const saved = await run(() => axios.post(`${base()}/editions/${edition.id}/order`, { event_ids: edition.events.map((event) => event.id) }));
    if (!saved && before) edition.events.splice(0, edition.events.length, ...before);
};
</script>
