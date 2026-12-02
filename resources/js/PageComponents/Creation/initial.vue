<template>
    <div class="w-full min-h-screen">
        <div class="max-w-screen-xl p-10 m-auto">
            <!-- Top right: Tips (opens "What's an organization?" in a pop-up) and Questions?. -->
            <div class="flex justify-end items-center gap-3">
                <TipsButton shake />
                <a
                    href="mailto:support@everythingimmersive.com?subject=Event Creation Question"
                    class="inline-flex items-center h-[3.6rem] md:h-[4rem] px-[1.3rem] md:px-[1.7rem] rounded-full border border-[#dddddd] hover:border-[#222222] bg-white text-[1.3rem] md:text-[1.4rem] font-semibold text-[#222222] transition-colors"
                >
                    Questions?
                </a>
            </div>
            <div class="w-full md:w-1/2 m-auto" :class="{ 'my-12 sm:my-28': started }">
                <!-- First Time Page: a hello and how it goes, then Got it fades Step 1 up. -->
                <Transition
                    mode="out-in"
                    enter-active-class="transition duration-300 ease-out"
                    enter-from-class="opacity-0 translate-y-[2rem]"
                    leave-active-class="transition duration-150 ease-in"
                    leave-to-class="opacity-0"
                >
                <!-- Centered in the screen under the top bars. -->
                <div v-if="!started" key="hello" class="min-h-[calc(100dvh-22rem)] flex flex-col justify-center items-start pb-[4rem]" data-first-time>
                    <h2 class="text-[3.2rem] leading-[3.8rem] font-semibold text-[#222222]">Looks like this is your first time making a listing with us!</h2>
                    <p class="mt-[1.6rem] text-[1.8rem] leading-[2.6rem] text-[#6a6a6a]">
                        First you'll make your organization, then your first listing. If you have any questions, don't hesitate to use the Tips in the top right or click the Questions button.
                    </p>
                    <button
                        type="button"
                        class="mt-[3.2rem] h-[4.8rem] px-[3.2rem] rounded-[0.8rem] bg-[#222222] hover:bg-black text-white text-[1.6rem] font-semibold"
                        data-first-time-start
                        @click="started = true"
                    >
                        Got it
                    </button>
                </div>
                <div v-else key="step">
                    <div id="intro" :class="{ shrink: !!team.name || !!team.description }">
                        <h5 class="font-bold">Step 1</h5>
                        <h3 class="mt-6 sm:mt-10 mb-6 sm:mb-8 text-4xl sm:text-6xl leading-[3rem] sm:leading-[4rem]">
                            Let's create your organization
                        </h3>
                    </div>
                    <p class="mb-12 text-[1.5rem] leading-[2.2rem] text-neutral-500" data-browse-note>
                        Just looking to browse, search, and favorite? Head back to the <a href="/" class="underline">front page</a> or your <a href="/account-settings" class="underline">profile</a>. You can skip all this!
                    </p>
                    
                    <!-- Name and Image Section -->
                    <div class="flex flex-col sm:flex-row items-center sm:items-start w-full gap-8">
                        <!-- Image Upload -->
                        <div class="w-48 sm:w-48">
                            <p class="text-black font-medium mb-4">Image</p>
                            <div class="relative">
                                <div class="aspect-square w-full rounded-full">
                                    <label
                                        for="image-upload"
                                        :class="{
                                            'absolute inset-0 flex justify-center items-center cursor-pointer rounded-full group': true,
                                            'border-2 border-black': !imagePreview,
                                            'border-none': imagePreview,
                                        }"
                                    >
                                        <div class="cursor-pointer overflow-hidden w-full h-full rounded-full relative flex items-center justify-center">
                                            <template v-if="imagePreview">
                                                <img class="absolute inset-0 w-full h-full object-cover" :src="imagePreview" :alt="team.name + `'s account`">
                                            </template>
                                            <component :is="RiImageAddLine" class="w-12 h-12 group-hover:text-neutral-500"/>
                                        </div>
                                    </label>
                                </div>
                                <input type="file" id="image-upload" @change="updateImage" accept="image/jpeg,image/png,image/webp,image/avif" class="hidden">
                            </div>
                        </div>

                        <!-- Name Input -->
                        <div class="flex-1 w-full">
                            <div class="relative w-full">
                                <p class="text-black font-medium mb-4">Name</p>
                                <textarea 
                                    id="Name" 
                                    rows="3" 
                                    placeholder="Organization Name" 
                                    ref="nameInput" 
                                    @input="handleNameInput"
                                    v-model.trim="team.name" 
                                    :class="[
                                        'text-4xl p-4 border rounded-2xl mt-1 block w-full',
                                        {
                                            'border-red-500 focus:border-red-500 focus:shadow-focus-error': showNameError || errors.name,
                                            'border-[#222222] focus:border-black focus:shadow-focus-black': !showNameError && !errors.name
                                        }
                                    ]"
                                />
                                <!-- Name Character Count -->
                                <div class="flex justify-end mt-1" 
                                     :class="{'text-red-500': isNameNearLimit, 'text-gray-500': !isNameNearLimit}">
                                    {{ team.name?.length || 0 }}/80
                                </div>
                                <!-- Error Messages -->
                                <div class="mt-1 px-4">
                                    <p v-if="showNameMaxLengthError" 
                                       class="text-red-500 text-1xl">
                                        Organization name is too long.
                                    </p>
                                    <p v-if="showNameRequiredError" 
                                       class="text-red-500 text-1xl">
                                        Organization name is required
                                    </p>
                                    <div v-if="errors.name" class="text-red-500 text-1xl w-11/12">
                                        {{ errors.name[0] }}
                                        <span v-if="slugFromError">
                                            <span class="text-neutral-500"> If this is your 
                                                <button 
                                                @click="openOrganizerPage"
                                                class="underline text-red-500">
                                                Organization
                                            </button> please contact</span>
                                            <a 
                                                href="mailto:support@everythingimmersive.com?subject=Organization Name Conflict"
                                                class="underline hover:text-red-600">
                                                support@everythingimmersive.com
                                            </a>
                                        </span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Description Section -->
                    <div v-if="team.name" class="mt-8 sm:mt-12 w-full">
                        <div class="w-full">
                            <p class="text-black font-medium mb-4">Description</p>
                            <textarea 
                                id="description" 
                                rows="6" 
                                placeholder="Add a description about your organization" 
                                ref="descriptionInput"
                                @input="handleDescriptionInput"
                                v-model.trim="team.description" 
                                :class="[
                                    'p-4 border rounded-2xl mt-1 block w-full',
                                    {
                                        'border-red-500 focus:border-red-500 focus:shadow-focus-error': showDescriptionError,
                                        'border-[#222222] focus:border-black focus:shadow-focus-black': !showDescriptionError
                                    }
                                ]"
                            />
                            <!-- Description Character Count -->
                            <div class="flex justify-end mt-1" 
                                 :class="{'text-red-500': isDescriptionNearLimit, 'text-gray-500': !isDescriptionNearLimit}">
                                {{ team.description?.length || 0 }}/2000
                            </div>
                        </div>
                    </div>

                    <!-- Social Media Section -->
                    <div v-if="team.description" class="w-full mt-8 sm:mt-12">
                        <p class="text-black font-medium">Social Media</p>
                        <p class="mt-1 mb-4 text-[1.4rem] leading-[2rem] text-neutral-500">These will be public. Put in as many as you want. They will help people find the organization online.</p>
                        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                            <div 
                                v-for="media in socialMediaList" 
                                :key="media.name" 
                                @click="handleDivClick(media.name)"
                                class="relative h-36 sm:h-48 flex flex-col items-start justify-between p-4 border rounded-2xl transition-colors duration-200"
                                :class="{
                                    'border-neutral-300 hover:border-[#222222] text-gray-400': !team[media.model] && currentMedia !== media.name && !showValidationError(media),
                                    'border-[#222222] text-black': team[media.model] && currentMedia !== media.name && !showValidationError(media),
                                    'border-[#222222] text-black shadow-focus-black': currentMedia === media.name && !showValidationError(media),
                                    'border-red-500 focus:border-red-500 focus:shadow-focus-error': showValidationError(media)
                                }"
                            >
                                <div class="flex items-start justify-start w-full h-16 rounded-2xl">
                                    <component
                                        :is="media.icon"
                                        class="w-12 h-12"
                                        :class="{
                                            'text-[#adadad]': !team[media.model] && currentMedia !== media.name,
                                            'text-black': team[media.model] || currentMedia === media.name,
                                        }"
                                    />
                                </div>
                                
                                <textarea
                                    :placeholder="media.placeholder"
                                    v-model="team[media.model]"
                                    @blur="handleInputBlur(media.name)"
                                    @focus="handleDivClick(media.name)"
                                    @input="clearServerError(media); media.inputHandler && media.inputHandler($event, media); stripLeadingAt(media)"
                                    rows="2"
                                    class="p-2 mt-2 border-none rounded-md w-full text-lg resize-none"
                                    @click.stop
                                    :ref="el => inputRefs[media.name] = el"
                                ></textarea>
                               
                                
                                <!-- Updated Error Messages -->
                                <p v-if="media.name === 'website' && !errors.website && team.website && $v.team?.website?.$dirty && $v.team?.website?.$invalid" 
                                   class="text-red-500 text-sm mt-1 absolute top-16 leading-none">
                                    Website must start with https:// (e.g., https://example.com)
                                </p>
                                <p v-if="media.name === 'email' && !errors.email && team.email && $v.team?.email?.$dirty && $v.team?.email?.$invalid" 
                                   class="text-red-500 text-sm mt-1 absolute top-16 leading-none">
                                    Please enter a valid email address
                                </p>
                                <p v-if="media.name === 'instagramHandle' && team.instagramHandle && $v.team?.instagramHandle?.$dirty && $v.team?.instagramHandle?.$invalid" 
                                   class="text-red-500 text-sm mt-1 absolute top-16 leading-none">
                                    Instagram handle: {{ media.maxLength }} characters or fewer
                                </p>
                                <p v-if="media.name === 'twitterHandle' && team.twitterHandle && $v.team?.twitterHandle?.$dirty && $v.team?.twitterHandle?.$invalid" 
                                   class="text-red-500 text-sm mt-1 absolute top-16 leading-none">
                                    Twitter handle: {{ media.maxLength }} characters or fewer
                                </p>
                                <p v-if="media.name === 'facebookHandle' && team.facebookHandle && $v.team?.facebookHandle?.$dirty && $v.team?.facebookHandle?.$invalid" 
                                   class="text-red-500 text-sm mt-1 absolute top-16 leading-none">
                                    Facebook handle: {{ media.maxLength }} characters or fewer
                                </p>
                                <p v-if="media.name === 'patreon' && team.patreon && $v.team?.patreon?.$dirty && $v.team?.patreon?.$invalid" 
                                   class="text-red-500 text-sm mt-1 absolute top-16 leading-none">
                                    Patreon handle: {{ media.maxLength }} characters or fewer
                                </p>
                                <p v-if="['threadsHandle', 'blueskyHandle', 'linkedinUrl'].includes(media.name) && !errors[media.model] && team[media.model] && $v.team?.[media.model]?.$dirty && $v.team?.[media.model]?.$invalid"
                                   class="text-red-500 text-sm mt-1 absolute top-16 leading-none pr-4">
                                    {{ media.maxLength }} characters or fewer
                                </p>
                                <!-- What the server said (a Threads, Bluesky or LinkedIn entry it could not read). -->
                                <p v-if="errors[media.model]"
                                   class="text-red-500 text-sm mt-1 absolute top-16 leading-none pr-4">
                                    {{ errors[media.model][0] }}
                                </p>
                            </div>
                        </div>
                    </div>

                    <!-- Errors the fields above don't show (a picture that couldn't be saved) -->
                    <p v-if="errors.image || errors.general" class="text-red-500 text-1xl mt-8">
                        {{ (errors.image || errors.general)[0] }}
                    </p>

                    <!-- Submit Button -->
                    <div v-if="team.name && team.description" class="w-full flex justify-center sm:justify-end mt-8 sm:mt-12">
                        <button 
                            class="w-full sm:w-auto text-center sm:text-right p-4 rounded-2xl transition-colors duration-200"
                            :class="{
                                'bg-black text-white hover:bg-gray-800': isFormComplete,
                                'bg-gray-200 text-gray-400 cursor-not-allowed': !isFormComplete || isSubmitting
                            }"
                            :disabled="!isFormComplete || isSubmitting"
                            @click="checkDuplicateAndSubmit"
                        >
                            {{ isSubmitting ? 'Creating…' : 'Create Organization' }}
                        </button>
                    </div>
                </div>
                </Transition>

                <!-- Lands in the Tips pop-up. -->
                <HelperTip title="What's an organization?">
                    <p>On Everything Immersive, every listing belongs to an artist, producer, presenter, promoter, or creator. To keep things simple, we call all of these people and companies "organizations".</p>
                    <p>Not sure what to put? Use the name of whoever is presenting, publishing, or otherwise bringing the experience into the world.</p>
                </HelperTip>

                <!-- Duplicate Name / Ownership Claim Modal (claim-first) -->
                <teleport to="body">
                    <div v-if="showDuplicateModal" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50 p-4">
                        <div class="bg-white rounded-3xl shadow-xl max-w-2xl w-full max-h-[90vh] overflow-hidden flex flex-col">
                            <!-- Header -->
                            <div class="p-8 pb-5">
                                <h3 class="text-2xl font-bold text-black mb-2">This may already be on EI</h3>
                                <p class="text-gray-600">
                                    <template v-if="hasClaimableMatch">
                                        “{{ team.name }}” is already listed. If it’s yours, request ownership instead of creating a duplicate.
                                    </template>
                                    <template v-else>
                                        We found {{ existingOrganizations.length }} organization{{ existingOrganizations.length > 1 ? 's' : '' }} named “{{ team.name }}”.
                                    </template>
                                </p>
                            </div>

                            <!-- Matches -->
                            <div class="px-8 overflow-y-auto flex-1">
                                <div v-for="org in existingOrganizations" :key="org.id"
                                     class="py-5 border-t border-neutral-100 first:border-t-0">
                                    <div class="flex items-start justify-between gap-4">
                                        <h4 class="font-semibold text-lg text-black">{{ org.name }}</h4>
                                        <a :href="`/organizers/${org.slug}`" target="_blank"
                                           class="shrink-0 mt-1 text-blue-600 hover:text-blue-800 text-md whitespace-nowrap">
                                            View →
                                        </a>
                                    </div>

                                    <!-- Claim affordance — primary action, claimable orgs only -->
                                    <div v-if="org.claimable" class="mt-3">
                                        <button
                                            @click="requestOwnership(org)"
                                            :disabled="claimState(org).status === 'submitting'"
                                            class="w-full px-6 py-3 bg-black text-white rounded-2xl hover:bg-gray-800 disabled:opacity-50 text-lg font-medium"
                                        >
                                            {{ claimState(org).status === 'submitting' ? 'Submitting…' : 'Request ownership' }}
                                        </button>
                                        <p v-if="claimState(org).status === 'error'" class="text-red-600 text-md mt-2">
                                            {{ claimState(org).message }}
                                        </p>
                                    </div>
                                </div>
                            </div>

                            <!-- Footer: when something is claimable, creating a duplicate is the de-emphasized path -->
                            <div class="p-8 pt-5 border-t border-neutral-200 bg-gray-50">
                                <div class="flex items-center justify-between gap-4">
                                    <button @click="closeDuplicateModal"
                                            class="text-gray-500 hover:text-gray-800 text-md">
                                        Cancel
                                    </button>

                                    <button v-if="hasClaimableMatch"
                                            @click="proceedWithSubmission" :disabled="isSubmitting"
                                            class="text-gray-600 hover:text-black underline text-md disabled:opacity-50">
                                        {{ isSubmitting ? 'Creating…' : 'Not mine — create a new organization' }}
                                    </button>
                                    <button v-else
                                            @click="proceedWithSubmission" :disabled="isSubmitting"
                                            class="px-6 py-3 bg-black text-white rounded-2xl hover:bg-gray-800 text-lg disabled:opacity-50">
                                        {{ isSubmitting ? 'Creating…' : 'Create Anyway' }}
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </teleport>
            </div>
         </div>
    </div>
</template>

<script setup>
import HelperTip from './Core/Components/helper-tip.vue';
import TipsButton from './Core/Components/tips-button.vue';
import { ref, reactive, nextTick, computed, provide } from 'vue';

// The Tips pop-up's state, read by TipsButton and HelperTip.
provide('helperTips', reactive({ open: false, count: 0 }));

import { useVuelidate } from '@vuelidate/core';
import { required, email, maxLength, helpers } from '@vuelidate/validators';
import axios from 'axios';

import { 
    RiSearchLine,
    RiMailLine,
    RiInstagramLine,
    RiTwitterLine,
    RiFacebookLine,
    RiPatreonLine,
    RiImageAddLine,
    RiThreadsLine,
    RiBlueskyLine,
    RiLinkedinLine
} from "@remixicon/vue";

// Define props
const props = defineProps({
    team: {
        type: Object,
        default: () => ({
            name: '',
            description: '',
            website: '',
            email: '',
            instagramHandle: '',
            twitterHandle: '',
            facebookHandle: '',
            patreon: '',
            threadsHandle: '',
            blueskyHandle: '',
            linkedinUrl: '',
            thumbImagePath: ''
        })
    },
    user: {
        type: Object,
        required: true
    }
});
// The hello comes first, for someone with no organization yet; Got it shows Step 1.
// Someone adding another organization (the "+" on Teams) goes straight to the form.
const started = ref(Boolean(props.user?.hasCreatedOrganizers));


// Create a reactive team object for use with Vuelidate
const team = reactive(props.team);

// Updated URL validator that requires https://
const customURL = helpers.regex(/^https:\/\/([\da-z.-]+)\.([a-z.]{2,6})([/\w .-]*)*\/?$/);

// Update the validation rules
const rules = {
    team: {
        name: {
            required,
            maxLength: maxLength(80),
            $autoDirty: true // Automatically set dirty on input
        },
        description: {
            required,
            maxLength: maxLength(2000),
            $autoDirty: true
        },
        email: {
            email,
            $autoDirty: true
        },
        website: {
            url: customURL,
            $autoDirty: true
        },
        // Long enough for a pasted profile link: the site cuts it to the name
        // and says what is wrong with a name (OrganizerRules::contact).
        instagramHandle: { 
            maxLength: maxLength(2000),
            $autoDirty: true 
        },
        twitterHandle: { 
            maxLength: maxLength(2000),
            $autoDirty: true 
        },
        facebookHandle: { 
            maxLength: maxLength(2000),
            $autoDirty: true 
        },
        patreon: { 
            maxLength: maxLength(30),
            $autoDirty: true 
        },
        threadsHandle: {
            maxLength: maxLength(2000),
            $autoDirty: true
        },
        blueskyHandle: {
            maxLength: maxLength(253),
            $autoDirty: true
        },
        linkedinUrl: {
            maxLength: maxLength(2000),
            $autoDirty: true
        }
    }
};

// Initialize Vuelidate
const $v = useVuelidate(rules, { team }, { $autoDirty: true });

// Other reactive state
const currentMedia = ref(null);
const imageUrl = import.meta.env.VITE_IMAGE_URL;
const isEditingName = ref(!team.name);
const nameInput = ref(null);
const isEditingDescription = ref(!team.description);
const descriptionInput = ref(null);
const imageFile = ref(null);
const imagePreview = ref(null);
const errors = ref({});
const isSubmitting = ref(false);
const inputRefs = reactive({});

// Duplicate name modal state
const showDuplicateModal = ref(false);
const existingOrganizations = ref([]);

// Add debounce for website validation
let websiteTimeout;
const handleWebsiteInput = (event) => {
    clearTimeout(websiteTimeout);
    websiteTimeout = setTimeout(() => {
        if (team.website) {
            $v.value.team.website.$touch();
        }
    }, 500); // Wait 500ms after typing stops before validating
};

// Computed Properties
const isFormComplete = computed(() => {
    // Early return if validation isn't ready
    if (!$v.value) return false;
    
    const nameValid = team.name?.trim() && 
                     team.name.length <= 80 && 
                     !$v.value.team.name.$error;
                     
    const descriptionValid = team.description?.trim() && 
                            team.description.length <= 2000 && 
                            !$v.value.team.description.$error;
    
    return nameValid && descriptionValid && !isSubmitting.value;
});

const showNameError = computed(() => {
    return $v.value.team.name.$dirty && $v.value.team.name.$error;
});

const showNameMaxLengthError = computed(() => {
    return $v.value.team.name.$dirty && $v.value.team.name.maxLength.$invalid;
});

const showNameRequiredError = computed(() => {
    return $v.value.team.name.$dirty && $v.value.team.name.required.$invalid;
});

const isNameNearLimit = computed(() => {
    const count = team.name?.length || 0;
    return count > 65;
});

const showDescriptionError = computed(() => {
    return $v.value.team.description.$dirty && $v.value.team.description.$error;
});

const showDescriptionMaxLengthError = computed(() => {
    return $v.value.team.description.$dirty && $v.value.team.description.maxLength.$invalid;
});

const showDescriptionRequiredError = computed(() => {
    return $v.value.team.description.$dirty && $v.value.team.description.required.$invalid;
});

const isDescriptionNearLimit = computed(() => {
    const count = team.description?.length || 0;
    return count > 1800;
});

const showValidationError = (media) => {
    // What the server refused stays red until it is edited.
    if (media?.model && errors.value[media.model]) {
        return true;
    }
    if (!media?.model || !team[media.model]) return false;
    
    if (media.name === 'website') {
        return $v.value?.team?.website?.$dirty && $v.value?.team?.website?.$invalid;
    }
    if (media.name === 'email') {
        return $v.value?.team?.email?.$dirty && $v.value?.team?.email?.$invalid;
    }
    // Add validation for social media handles
    if (['instagramHandle', 'twitterHandle', 'facebookHandle', 'patreon', 'threadsHandle', 'blueskyHandle', 'linkedinUrl'].includes(media.name)) {
        return $v.value?.team?.[media.model]?.$dirty && $v.value?.team?.[media.model]?.$invalid;
    }
    return false;
};

const slugFromError = computed(() => {
    if (!errors.value.name?.[0]) return null;
    // Extract slug from the error message if it exists
    const match = team.name?.toLowerCase().replace(/[^a-z0-9]+/g, '-');
    return match || null;
});

// Methods
const updateImage = (event) => {
    const file = event.target.files[0];
    if (!file) return;

    imageFile.value = file; // Store the file for later upload
    imagePreview.value = URL.createObjectURL(file); // Create a preview URL for the image
};

const onSubmit = async () => {
    if (!$v.value) return;
    
    isSubmitting.value = true;
    errors.value = {}; // Clear previous errors
    let redirecting = false;
    
    try {
        await $v.value.$validate();
        
        if ($v.value.$error) {
            if ($v.value.team.name.$error) {
                errors.value.name = ['Name must be between 1 and 80 characters'];
            }
            if ($v.value.team.description.$error) {
                errors.value.description = ['Description must be between 1 and 2000 characters'];
            }
            return;
        }

        const formData = new FormData();
        for (const key in team) {
            if (team[key] && (!$v.value.team[key] || !$v.value.team[key].$error)) {
                formData.append(key, team[key]);
            }
        }
        if (imageFile.value) {
            formData.append('image', imageFile.value);
        }

        const response = await axios.post('/organizers', formData, {
            headers: {
                'Content-Type': 'multipart/form-data'
            }
        });
        if (response.data.redirect) {
            // Stay busy while the next page loads so it cannot be submitted twice
            redirecting = true;
            window.location.href = response.data.redirect;
        }
    } catch (error) {
        if (error.response?.data?.errors) {
            errors.value = error.response.data.errors;
            // Log the error for debugging
        } else {
            errors.value = { general: ['An unexpected error occurred'] };
        }
        console.error('Submission error:', error);
    } finally {
        if (!redirecting) {
            isSubmitting.value = false;
        }
    }
};

const handleBlurName = () => {
    if (document.activeElement !== nameInput.value) {
        isEditingName.value = false;
    }
};

const handleFocusName = () => {
    isEditingName.value = true;
};

const handleBlurDescription = () => {
    if (document.activeElement !== descriptionInput.value) {
        isEditingDescription.value = false;
    }
};

const handleInputBlur = (mediaName) => {
    currentMedia.value = null;
    if (team[mediaName]) {
        $v.value.team[mediaName].$touch();
    }
};

const handleDivClick = (mediaName) => {
    currentMedia.value = mediaName;
    nextTick(() => {
        if (inputRefs[mediaName]) {
            inputRefs[mediaName].focus();
        } else {
        }
    });
};

const toggleEditName = () => {
    isEditingName.value = true;
    nextTick(() => {
        nameInput.value.focus();
    });
};

const toggleEditDescription = () => {
    isEditingDescription.value = true;
    nextTick(() => {
        descriptionInput.value.focus();
    });
};

const clearError = (field) => {
    if (errors.value[field]) {
        delete errors.value[field];
    }
};

const handleNameInput = (event) => {
    if (!$v.value) return;
    
    if (team.name && team.name.length > 80) {
        team.name = team.name.slice(0, 80);
    }
    $v.value.team.name.$touch();
    
    // Clear the name error when the input changes
    if (errors.value.name) {
        delete errors.value.name;
    }
};

const handleDescriptionInput = (event) => {
    if (!$v.value) return;
    
    if (team.description && team.description.length > 2000) {
        team.description = team.description.slice(0, 2000);
    }
    $v.value.team.description.$touch();
};

// Update handleSocialInput to use Vuelidate
// Editing a field clears what the server said about it.
const clearServerError = (media) => {
    if (media?.model && errors.value[media.model]) {
        const { [media.model]: _, ...rest } = errors.value;
        errors.value = rest;
    }
};

const handleSocialInput = (event, media) => {
    if (!media?.model) return;
    $v.value.team[media.model]?.$touch();
};

// Every display site prepends its own "@" to instagramHandle/twitterHandle
// (organizer page, admin review, the settings sidebar's identical fix in
// social.vue) — stripped here, at entry, so a doubled "@@" is never even
// briefly typeable. See OrganizerRules::normalizeHandle() for why this
// can't be the ONLY place this is enforced: MCP/API callers never go
// through this input at all.
const stripLeadingAt = (media) => {
    if (!['instagramHandle', 'twitterHandle', 'threadsHandle', 'blueskyHandle'].includes(media.name)) return;
    if (team[media.model]) {
        team[media.model] = team[media.model].replace(/^@+/, '');
    }
};

// Update socialMediaList with maxLength and inputHandler
const socialMediaList = [
    { 
        name: 'website', 
        icon: RiSearchLine, 
        placeholder: 'Website (must start with https://)', 
        model: 'website',
        inputHandler: handleWebsiteInput 
    },
    { 
        name: 'email', 
        icon: RiMailLine, 
        placeholder: 'Email', 
        model: 'email' 
    },
    { 
        name: 'instagramHandle', 
        icon: RiInstagramLine, 
        placeholder: 'Instagram Handle', 
        model: 'instagramHandle',
        maxLength: 30,
        inputHandler: handleSocialInput 
    },
    { 
        name: 'twitterHandle', 
        icon: RiTwitterLine, 
        placeholder: 'Twitter Handle', 
        model: 'twitterHandle',
        maxLength: 15,
        inputHandler: handleSocialInput 
    },
    { 
        name: 'facebookHandle', 
        icon: RiFacebookLine, 
        placeholder: 'Facebook Handle', 
        model: 'facebookHandle',
        maxLength: 50,
        inputHandler: handleSocialInput 
    },
    { 
        name: 'patreon', 
        icon: RiPatreonLine, 
        placeholder: 'Patreon Handle', 
        model: 'patreon',
        maxLength: 30,
        inputHandler: handleSocialInput 
    },
    {
        name: 'threadsHandle',
        icon: RiThreadsLine,
        placeholder: 'Threads Handle',
        model: 'threadsHandle',
        maxLength: 30,
        inputHandler: handleSocialInput
    },
    {
        name: 'blueskyHandle',
        icon: RiBlueskyLine,
        placeholder: 'Bluesky Handle',
        model: 'blueskyHandle',
        maxLength: 253,
        inputHandler: handleSocialInput
    },
    {
        name: 'linkedinUrl',
        icon: RiLinkedinLine,
        placeholder: 'LinkedIn Page Link',
        model: 'linkedinUrl',
        maxLength: 240,
        inputHandler: handleSocialInput
    }
];

const openOrganizerPage = () => {
    if (slugFromError.value) {
        window.open(`/organizers/${slugFromError.value}`, '_blank');
    }
};

// Duplicate name check methods
const checkDuplicateAndSubmit = async () => {
    if (!$v.value || isSubmitting.value) return;
    // Busy from the first click, so a double click during the name check cannot create two orgs
    isSubmitting.value = true;
    
    // First run basic validation
    await $v.value.$validate();
    
    if ($v.value.$error) {
        isSubmitting.value = false;
        if ($v.value.team.name.$error) {
            errors.value.name = ['Name must be between 1 and 80 characters'];
        }
        if ($v.value.team.description.$error) {
            errors.value.description = ['Description must be between 1 and 2000 characters'];
        }
        return;
    }
    
    // Check for duplicate names
    try {
        const response = await axios.post('/api/organizers/check-name', {
            name: team.name
        });
        
        if (response.data.available) {
            // No duplicates found, proceed with submission
            await onSubmit();
        } else {
            // Duplicates found, show modal
            existingOrganizations.value = response.data.existing_organizations || [];
            showDuplicateModal.value = true;
            isSubmitting.value = false;
        }
    } catch (error) {
        console.error('Error checking name availability:', error);
        // If check fails, proceed with submission anyway
        await onSubmit();
    }
};

const closeDuplicateModal = () => {
    showDuplicateModal.value = false;
    existingOrganizations.value = [];
};

const proceedWithSubmission = async () => {
    if (isSubmitting.value) return;
    showDuplicateModal.value = false;
    await onSubmit();
};

// Ownership claim state, keyed by organizer id: { status: 'idle'|'submitting'|'submitted'|'error', message }
const claimStates = reactive({});

const claimState = (org) => claimStates[org.id] || { status: 'idle', message: '' };

// Drives the claim-first framing: true when any matched org can be claimed.
const hasClaimableMatch = computed(() => existingOrganizations.value.some((org) => org.claimable));

const requestOwnership = async (org) => {
    claimStates[org.id] = { status: 'submitting', message: '' };
    try {
        await axios.post(`/api/organizers/${org.slug}/claim`);
        // Close the modal and send them to the org page, where a "pending review" banner shows.
        showDuplicateModal.value = false;
        window.location.href = `/organizers/${org.slug}`;
    } catch (error) {
        claimStates[org.id] = {
            status: 'error',
            message: error.response?.data?.message || 'Could not submit your request. Please try again.',
        };
    }
};

</script>

<style>
    /* As tall as the heading needs (one line or two); typing a name folds it away. */
    #intro {
        max-height: 24rem;
        transition: max-height 1.25s ease-out, opacity 1.25s ease-in;
        overflow: hidden;
    }

    #intro.shrink {
        max-height: 0;
        opacity: 0;
    }

    /* Add responsive text sizing for textareas */
    @media (max-width: 640px) {
        textarea {
            font-size: 16px !important; /* Prevents zoom on mobile */
        }
    }
</style>
