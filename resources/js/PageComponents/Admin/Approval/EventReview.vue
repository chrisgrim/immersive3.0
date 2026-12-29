<template>
    <div class="flex flex-col md:h-[calc(100vh-12rem)] md:max-h-[calc(100vh-10rem)]">
        <!-- Fixed Header Section -->
        <div class="flex-none px-8">
            <h2 class="text-2xl font-bold mb-6">Review Event</h2>
        </div>

        <!-- After Fixed Header Section and before Scrollable Content Section -->
        <div v-if="props.event?.duplicateEvents?.length" class="flex-none px-8 mb-4">
            <div class="p-4 bg-yellow-50 rounded-xl border border-yellow-200">
                <h3 class="text-yellow-800 font-semibold mb-2">⚠️ Possible Duplicate Events Found:</h3>
                <div class="space-y-2">
                    <div v-for="duplicate in props.event.duplicateEvents" 
                         :key="duplicate.id" 
                         class="flex items-center justify-between">
                        <span class="text-yellow-700">{{ duplicate.name }}</span>
                        <a :href="duplicate.public_url || `/events/${duplicate.slug}`" 
                           target="_blank"
                           class="text-blue-600 hover:text-blue-800 underline">
                            View Event
                        </a>
                    </div>
                </div>
            </div>
        </div>

        <!-- Scrollable Content Section -->
        <div class="flex-1 overflow-auto">
            <div class="max-w-screen-xl mx-auto px-8 pt-8">
                <div class="w-full md:w-[61rem] mx-auto pb-24 space-y-8">
                    <!-- The link this listing asked for, or shows with a similar name -->
                    <link-request-panel ref="linkPanel" :event="props.event" />

                    <!-- User Section: the account that created the event. Any
                         member of the organizer's team can, so it is not always
                         the organizer's owner. First, so who submitted is seen at a glance. -->
                    <div v-if="props.event?.user" class="p-8 shadow-custom-1 rounded-3xl">
                        <h3 class="text-xl font-semibold mb-4">User:</h3>
                        <h4 class="text-4xl font-medium">{{ props.event.user.name }}</h4>
                        <p class="text-gray-600 text-xl">{{ props.event.user.email }}</p>
                    </div>

                    <!-- Images Section -->
                    <div v-if="props.event?.images?.length" class="p-8 shadow-custom-1 rounded-3xl">
                        <div class="grid gap-4 justify-center">
                            <!-- Single Image -->
                            <div v-if="props.event?.images?.length === 1" 
                                 class="aspect-[3/4] overflow-hidden rounded-xl" style="height: 45rem; width: fit-content;">
                                <img :src="imageUrl + props.event?.images[0].large_image_path"
                                     :alt="`${props.event?.name} Immersive Event - Main Image`"
                                     class="w-full h-full object-cover"
                                     style="height: 45rem;"
                                />
                            </div>

                            <!-- Multiple Images -->
                            <div v-else class="w-full">
                                <!-- First row: First image (vertical) and second image (same height) -->
                                <div v-if="props.event?.images?.length >= 2" class="gap-2 md:rounded-2xl overflow-hidden" style="display: flex;">
                                    <!-- First image (vertical 3:4 ratio) with fixed height -->
                                    <div class="aspect-[3/4]" style="height: 25rem; flex-shrink: 0;">
                                        <img :src="imageUrl + props.event?.images[0].large_image_path"
                                             :alt="`${props.event?.name} Immersive Event - Image 1`"
                                             class="w-full h-full object-cover"
                                             style="height: 25rem;"
                                        />
                                    </div>
                                    
                                    <!-- Second image (same height) -->
                                    <div style="flex-grow: 1;">
                                        <img :src="imageUrl + props.event?.images[1].large_image_path"
                                             :alt="`${props.event?.name} Immersive Event - Image 2`"
                                             class="w-full object-cover"
                                             style="height: 25rem;"
                                        />
                                    </div>
                                </div>
                                
                                <!-- Remaining images (two per row) -->
                                <div class="grid grid-cols-2 gap-2 mt-2">
                                    <div v-for="(image, index) in props.event?.images.slice(2)" 
                                         :key="index + 2"
                                         class="aspect-[3/2] rounded-xl overflow-hidden">
                                        <img :src="imageUrl + image.large_image_path"
                                             :alt="`${props.event?.name} Immersive Event - Image ${index + 3}`"
                                             class="w-full h-full object-cover"
                                        />
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div v-else>
                        <div style="flex-grow: 1;">
                            <img :src="imageUrl + props.event.largeImagePath"
                                    :alt="`${props.event?.name} Immersive Event - Image 2`"
                                    class="w-full object-cover"
                                    style="height: 25rem;"
                            />
                        </div>
                    </div>

                    <!-- Video Section -->
                    <div v-if="props.event?.videos?.length > 0 || (props.event?.video && props.event?.video !== 'gallery' && props.event?.video !== 'page')" class="p-8 shadow-custom-1 rounded-3xl">
                        <h3 class="text-xl font-semibold mb-4">Videos</h3>
                        
                        <!-- New multiple videos implementation -->
                        <div v-if="props.event?.videos?.length > 0" class="space-y-6">
                            <div 
                                v-for="(video, index) in props.event.videos" 
                                :key="index" 
                                class="relative w-full"
                            >
                                <!-- YouTube Embed -->
                                <div v-if="video.platform === 'youtube'" class="relative w-full aspect-video">
                                    <iframe
                                        :src="`https://www.youtube.com/embed/${video.platform_video_id}`"
                                        class="absolute top-0 left-0 w-full h-full rounded-xl"
                                        frameborder="0"
                                        allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture"
                                        allowfullscreen
                                    ></iframe>
                                </div>
                                
                                <!-- TikTok Embed -->
                                <div v-else-if="video.platform === 'tiktok'" class="relative w-full">
                                    <div class="w-full" style="aspect-ratio: 16/9;">
                                        <iframe
                                            class="w-full h-full rounded-xl"
                                            :src="`https://www.tiktok.com/player/v1/${video.platform_video_id}?music_info=1&description=1&autoplay=0&controls=1`"
                                            allow="fullscreen"
                                            frameborder="0"
                                        ></iframe>
                                    </div>
                                </div>
                            </div>
                        </div>
                        
                        <!-- Legacy single YouTube video support -->
                        <div v-else-if="props.event?.video && props.event?.video !== 'gallery' && props.event?.video !== 'page'" class="relative w-full aspect-video">
                            <iframe
                                :src="`https://www.youtube.com/embed/${props.event.video}`"
                                class="absolute top-0 left-0 w-full h-full rounded-xl"
                                frameborder="0"
                                allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture"
                                allowfullscreen
                            ></iframe>
                        </div>
                    </div>

                    <!-- Name & Description -->
                    <div class="p-8 shadow-custom-1 rounded-3xl">
                        <h3 class="text-5xl leading-tight font-semibold mb-3 break-words hyphens-auto">{{ props.event?.name }}</h3>
                        <p class="text-1xl mb-16 break-words hyphens-auto">{{ props.event?.tag_line }}</p>
                        <p v-if="props.event?.edition || props.event?.run_type || props.event?.festival" class="text-1xl mb-8 text-gray-600">
                            {{ [props.event.edition, runTypeLabel(props.event.run_type), props.event.festival].filter(Boolean).join(' · ') }}
                        </p>
                        <p class="text-2.5xl font-normal whitespace-pre-line break-words hyphens-auto">{{ props.event?.description }}</p>
                    </div>

                    <!-- Organizer Section -->
                    <div class="p-8 shadow-custom-1 rounded-3xl">
                        <h3 class="text-xl font-semibold mb-4">Event Organizer:</h3>
                        <div class="flex flex-col gap-4">
                            <!-- Organizer Header -->
                            <div class="flex items-center gap-4">
                                <div v-if="props.event?.organizer?.largeImagePath" class="flex-shrink-0">
                                    <img 
                                        :src="`${imageUrl}${props.event.organizer.largeImagePath}`"
                                        :alt="props.event?.organizer?.name"
                                        class="w-16 h-16 rounded-full object-cover"
                                    />
                                </div>
                                <div class="flex-grow mt-4">
                                    <h4 class="text-4xl font-medium">{{ props.event?.organizer?.name }}</h4>
                                    <p class="text-gray-600 text-xl">Created: {{ formatDate(props.event?.organizer?.created_at) }}</p>
                                </div>
                            </div>

                            <!-- Description -->
                            <div v-if="props.event?.organizer?.description" class="mt-2">
                                <p class="text-gray-700 whitespace-pre-line">{{ props.event?.organizer?.description }}</p>
                            </div>

                            <!-- Social Links -->
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mt-4">
                                <!-- Website -->
                                <a v-if="props.event?.organizer?.website" 
                                   :href="props.event.organizer.website"
                                   target="_blank"
                                   rel="noopener noreferrer"
                                   class="flex items-center gap-4 px-4 py-3 border border-neutral-300 rounded-2xl hover:border-black group">
                                    <div class="w-12 h-12 flex items-center justify-center rounded-full bg-neutral-100 group-hover:bg-neutral-200 transition-colors">
                                        <component :is="RiSearchLine" class="w-6 h-6 text-neutral-700" />
                                    </div>
                                    <span class="truncate">{{ props.event.organizer.website }}</span>
                                </a>

                                <!-- Twitter -->
                                <a v-if="props.event?.organizer?.twitterHandle"
                                   :href="`https://twitter.com/${props.event.organizer.twitterHandle}`"
                                   target="_blank"
                                   rel="noopener noreferrer"
                                   class="flex items-center gap-4 px-4 py-3 border border-neutral-300 rounded-2xl hover:border-black group">
                                    <div class="w-12 h-12 flex items-center justify-center rounded-full bg-neutral-100 group-hover:bg-neutral-200 transition-colors">
                                        <component :is="RiTwitterLine" class="w-6 h-6 text-neutral-700" />
                                    </div>
                                    <span class="truncate">@{{ props.event.organizer.twitterHandle }}</span>
                                </a>

                                <!-- Instagram -->
                                <a v-if="props.event?.organizer?.instagramHandle"
                                   :href="`https://instagram.com/${props.event.organizer.instagramHandle}`"
                                   target="_blank"
                                   rel="noopener noreferrer"
                                   class="flex items-center gap-4 px-4 py-3 border border-neutral-300 rounded-2xl hover:border-black group">
                                    <div class="w-12 h-12 flex items-center justify-center rounded-full bg-neutral-100 group-hover:bg-neutral-200 transition-colors">
                                        <component :is="RiInstagramLine" class="w-6 h-6 text-neutral-700" />
                                    </div>
                                    <span class="truncate">@{{ props.event.organizer.instagramHandle }}</span>
                                </a>

                                <!-- Facebook -->
                                <a v-if="props.event?.organizer?.facebookHandle" 
                                   :href="`https://facebook.com/${props.event.organizer.facebookHandle}`"
                                   target="_blank"
                                   rel="noopener noreferrer"
                                   class="flex items-center gap-4 px-4 py-3 border border-neutral-300 rounded-2xl hover:border-black group">
                                    <div class="w-12 h-12 flex items-center justify-center rounded-full bg-neutral-100 group-hover:bg-neutral-200 transition-colors">
                                        <component :is="RiFacebookBoxLine" class="w-6 h-6 text-neutral-700" />
                                    </div>
                                    <span class="truncate">{{ props.event.organizer.facebookHandle }}</span>
                                </a>

                                <!-- Patreon -->
                                <a v-if="props.event?.organizer?.patreon" 
                                   :href="`https://patreon.com/${props.event.organizer.patreon}`"
                                   target="_blank"
                                   rel="noopener noreferrer"
                                   class="flex items-center gap-4 px-4 py-3 border border-neutral-300 rounded-2xl hover:border-black group">
                                    <div class="w-12 h-12 flex items-center justify-center rounded-full bg-neutral-100 group-hover:bg-neutral-200 transition-colors">
                                        <component :is="RiPatreonLine" class="w-6 h-6 text-neutral-700" />
                                    </div>
                                    <span class="truncate">{{ props.event.organizer.patreon }}</span>
                                </a>
                            </div>
                        </div>
                    </div>

                    <!-- Venue Section: the known venue it names, beside the organizer -->
                    <div v-if="props.event?.reviewVenue" class="p-8 shadow-custom-1 rounded-3xl" data-test="review-venue">
                        <h3 class="text-xl font-semibold mb-4">Venue:</h3>
                        <div class="flex items-center gap-4 flex-wrap">
                            <a :href="`/venues/${props.event.reviewVenue.slug}`" target="_blank" rel="noopener noreferrer"
                               class="text-4xl font-medium hover:underline">{{ props.event.reviewVenue.name }}</a>
                            <span v-if="props.event.reviewVenue.new && !props.event.reviewVenue.secret"
                                  class="px-3 py-1 rounded-full bg-amber-100 text-amber-800 text-xl">New venue: approving this event publishes it too, open it to check</span>
                            <span v-else-if="props.event.reviewVenue.new"
                                  class="px-3 py-1 rounded-full bg-neutral-100 text-neutral-700 text-xl">New venue: stays waiting (secret location)</span>
                            <span v-else-if="props.event.reviewVenue.draft"
                                  class="px-3 py-1 rounded-full bg-neutral-100 text-neutral-700 text-xl">Draft venue: not sent yet</span>
                        </div>
                        <p class="text-gray-600 text-xl mt-2">Created: {{ formatDate(props.event.reviewVenue.created_at) }}</p>
                        <p class="text-neutral-500 text-1xl mt-4">{{ props.event.reviewVenue.street }}</p>
                        <p class="text-neutral-500 text-1xl">{{ [props.event.reviewVenue.city, props.event.reviewVenue.region, props.event.reviewVenue.country].filter(Boolean).join(', ') }}</p>
                        <a v-if="props.event.reviewVenue.website" :href="props.event.reviewVenue.website" target="_blank" rel="noopener noreferrer"
                           class="block mt-4 truncate hover:underline">{{ props.event.reviewVenue.website }}</a>
                    </div>

                    <!-- Location Section -->
                    <div class="p-8 shadow-custom-1 rounded-3xl">
                        <h3 class="text-xl font-semibold mb-4">
                            {{ props.event?.attendance_type_id === 1 ? 'Location:' : 'Remote Event:' }}
                        </h3>
                        <div v-if="props.event?.attendance_type_id === 1">
                            <div class="mb-4">
                                <p class="text-black font-medium mb-4">{{ props.event?.location.venue }}</p>
                                <p class="text-neutral-500 font-normal text-1xl leading-tight">{{ props.event?.location.street }}</p>
                                <p class="text-neutral-500 font-normal text-1xl leading-tight">{{ props.event?.location.city }}, {{ props.event?.location.region }} {{ props.event?.location.postal_code }}</p>
                            </div>
                            <!-- Map -->
                            <div class="w-full h-[30rem] rounded-lg overflow-hidden relative z-0">
                                <l-map 
                                    ref="locationMapRef"
                                    :zoom="map.zoom" 
                                    :center="map.center"
                                    :style="{
                                        height: '100%',
                                        width: '100%'
                                    }"
                                    @ready="onMapReady"
                                    :options="{ 
                                        scrollWheelZoom: false, 
                                        zoomControl: false,
                                        dragging: false,
                                        touchZoom: false,
                                        doubleClickZoom: false,
                                        boxZoom: false,
                                        tap: false
                                    }"
                                >
                                    <map-tiles />
                                    <l-marker 
                                        :lat-lng="map.center"
                                        :icon="icon"
                                    />
                                </l-map>
                            </div>
                        </div>
                        <div v-else>
                            <p class="font-medium mb-4">Available Platforms</p>
                            <div class="grid grid-cols-2 md:grid-cols-3 gap-4">
                                <div v-for="location in props.event?.remotelocations" 
                                     :key="location.id"
                                     class="flex flex-col justify-end px-4 pb-4 pt-14 border border-neutral-300 rounded-2xl text-xl break-words hyphens-auto">
                                    {{ location.name }}
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Category & Genres -->
                    <div class="p-8 shadow-custom-1 rounded-3xl">
                        <h3 class="text-xl font-semibold mb-4">Category:</h3>
                        <div class="flex gap-4 mb-4">
                            <img 
                                v-if="categoryImagePath"
                                :src="categoryImagePath"
                                class="w-16 h-16 rounded-lg object-cover flex-shrink-0"
                                :alt="props.event?.category?.name"
                            />
                            <div class="flex-1 min-w-0 justify-center flex flex-col">
                                <p class="text-gray-600 mb-2">{{ props.event?.category?.name }}</p>
                                <p class="text-gray-500 text-sm">{{ props.event?.subcategory?.name }}</p>
                            </div>
                        </div>
                        <h3 class="text-xl font-semibold mb-4 mt-16">Tags:</h3>
                        <div class="grid grid-cols-2 md:grid-cols-3 gap-4 mt-8">
                            <div v-for="genre in props.event?.genres" 
                                 :key="genre.id"
                                 class="flex flex-col justify-end px-4 pb-4 pt-14 border border-neutral-300 rounded-2xl text-1xl break-words hyphens-auto">
                                {{ genre.name }}
                            </div>
                        </div>
                    </div>

                    <!-- Shows & Tickets -->
                    <div class="p-8 shadow-custom-1 rounded-3xl">
                        <h3 class="text-xl font-semibold mb-4">Dates:</h3>
                        <div class="flex justify-between items-center mb-4">
                            <p class="text-gray-600">{{ scheduleSummary.primary }}</p>
                            <p class="text-gray-600">{{ scheduleSummary.secondary }}</p>
                        </div>

                            <!-- Show Times -->
                        <div v-if="event.show_times" class="mt-4 mb-4">
                            <h4 class="text-xl font-semibold mb-4">Show Times:</h4>
                            <p class="text-gray-600 whitespace-pre-line">{{ event.show_times }}</p>
                        </div>

                        <!-- Timezone -->
                        <div v-if="event.timezone" class="mt-4 mb-4">
                            <h4 class="text-xl font-semibold mb-4">Timezone:</h4>
                            <p class="text-gray-600">{{ event.timezone }}</p>
                        </div>

                        <!-- Embargo Date -->
                        <div v-if="props.event?.embargo_date" class="mt-4 mb-8 p-4 bg-yellow-50 rounded-xl">
                            <p class="text-yellow-800">
                                <span class="font-semibold">⚠️ Embargoed until:</span> 
                                {{ formatEmbargoDate(props.event.embargo_date) }}
                            </p>
                        </div>

                        <h3 class="text-xl font-semibold mb-4 mt-16">Tickets:</h3>
                        <div class="grid grid-cols-2 md:grid-cols-3 gap-4">
                            <div v-for="ticket in savedTiers(props.event)"
                                 :key="ticket.id"
                                 class="flex flex-col border border-neutral-300 rounded-2xl">
                                <p class="px-4 pt-4 text-1xl font-semibold break-words hyphens-auto">{{ ticket.name }}</p>
                                <div class="flex-grow flex flex-col justify-end px-4 pb-4">
                                    <p class="text-1xl font-semibold mt-14 leading-tight">{{ formatTicketPrice(ticket) }}</p>
                                    <p v-if="ticket.description" class="text-lg text-gray-600 leading-tight break-words hyphens-auto">
                                        {{ ticket.description }}
                                    </p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Advisories -->
                    <div class="p-8 shadow-custom-1 rounded-3xl">
                        <h3 class="text-xl font-semibold mb-4">Advisories:</h3>
                        <div class="space-y-8">
                            <!-- Audience -->
                            <div v-if="props.event?.advisories?.audience">
                                <p class="font-medium mb-4">Audience</p>
                                <p class="text-neutral-700 font-normal text-2.5xl leading-9 whitespace-pre-line break-words hyphens-auto">{{ props.event?.advisories?.audience }}</p>
                            </div>

                            <!-- Content Advisories -->
                            <div>
                                <p class="font-medium mb-4">Content Advisories</p>
                                <div class="grid grid-cols-2 md:grid-cols-3 gap-4">
                                    <div v-for="advisory in props.event?.content_advisories" 
                                         :key="advisory.id"
                                         class="flex flex-col justify-end px-4 pb-4 pt-14 border border-neutral-300 rounded-2xl text-xl break-words hyphens-auto">
                                        {{ advisory.name }}
                                    </div>
                                </div>
                            </div>

                            <!-- Mobility Advisories -->
                            <div>
                                <p class="font-medium mb-4">Mobility Advisories</p>
                                <div class="grid grid-cols-2 md:grid-cols-3 gap-4">
                                    <div v-for="advisory in props.event?.mobility_advisories" 
                                         :key="advisory.id"
                                         class="flex flex-col justify-end px-4 pb-4 pt-14 border border-neutral-300 rounded-2xl text-xl break-words hyphens-auto">
                                        {{ advisory.name }}
                                    </div>
                                </div>
                            </div>

                            <!-- Interaction Level -->
                            <div>
                                <p class="font-medium mb-4">Interaction Level</p>
                                <div class="grid grid-cols-2 md:grid-cols-3 gap-4">
                                    <div class="flex flex-col justify-end px-4 pb-4 pt-14 border border-neutral-300 rounded-2xl text-xl break-words">
                                        {{ props.event?.interactive_level?.name }}
                                    </div>
                                </div>
                            </div>
                            
                            <!-- Age Limit -->
                            <div>
                                <p class="font-medium mb-4">Age Requirement</p>
                                <div class="grid grid-cols-2 md:grid-cols-3 gap-4">
                                    <div class="flex flex-col justify-end px-4 pb-4 pt-14 border border-neutral-300 rounded-2xl text-xl break-words">
                                        {{ props.event?.age_limits?.name }}
                                    </div>
                                </div>
                            </div>

                            <!-- Sexual Content Description -->
                            <div v-if="props.event?.advisories?.sexual">
                                <p class="font-medium mb-4">Sexual Content Description</p>
                                <p class="text-neutral-700 text-2.5xl font-normal whitespace-pre-line">{{ props.event?.advisories.sexualDescription }}</p>
                            </div>

                            <!-- Wheelchair Description (anything short of full access) -->
                            <div v-if="props.event?.advisories?.wheelchairDescription && wheelchairLevel(props.event?.advisories) !== 'full'">
                                <p class="font-medium mb-4">{{ wheelchairLevel(props.event?.advisories) === 'partial' ? 'Partially' : 'Not' }} Wheelchair Accessible</p>
                                <p class="text-neutral-700 text-2.5xl font-normal whitespace-pre-line">{{ props.event?.advisories.wheelchairDescription }}</p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Footer Section -->
        <!-- Five buttons for an admin: on a narrow desktop they wrap onto a
             second row (Approve, last, stays furthest right) and the bar grows. -->
        <div class="flex-none flex border-t border-gray-200 bg-white justify-end items-center md:min-h-32">
            <div class="w-full px-6 py-6 md:px-8 flex flex-col md:flex-row md:flex-wrap gap-4 md:justify-end md:items-center">
                <div v-if="props.event?.ticketUrl" class="flex items-center min-w-0">
                    <a
                        :href="props.event.ticketUrl"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="flex text-xl items-center gap-2 px-6 py-3 text-blue-600 hover:text-blue-800 underline transition-colors min-w-0 max-w-full"
                    >
                        <span class="truncate">{{ props.event.ticketUrl }}</span>
                    </a>
                </div>
                <!-- Edit Button -->
                <a
                    :href="`/hosting/event/${props.event?.slug}/edit`"
                    target="_blank"
                    :class="{
                        'px-6 py-3 rounded-lg transition-colors border border-black whitespace-nowrap shrink-0': true,
                        'bg-white text-black hover:bg-gray-100': true
                    }"
                >
                    <div class="flex items-center justify-center gap-2">
                        Edit Event
                    </div>
                </a>

                <!-- Duplicate Button -->
                <button
                    @click="onDuplicate"
                    :disabled="processing"
                    :class="{
                        'px-6 py-3 rounded-lg transition-colors border border-black whitespace-nowrap shrink-0': true,
                        'bg-white text-black hover:bg-gray-100': !processing,
                        'bg-gray-300 text-gray-500 cursor-not-allowed': processing
                    }"
                >
                    <div class="flex items-center justify-center gap-2">
                        <LoadingSpinner v-if="isDuplicating" />
                        {{ isDuplicating ? 'Duplicating...' : 'Duplicate Event' }}
                    </div>
                </button>

                <!-- Reject Button -->
                <button
                    @click="onReject"
                    :disabled="processing"
                    :class="{
                        'px-6 py-3 rounded-lg transition-colors border border-black whitespace-nowrap shrink-0': true,
                        'bg-white text-black hover:bg-gray-100': !processing,
                        'bg-gray-300 text-gray-500 cursor-not-allowed': processing
                    }"
                >
                    <div class="flex items-center justify-center gap-2">
                        <LoadingSpinner v-if="isRejecting" />
                        {{ isRejecting ? 'Rejecting...' : 'Reject' }}
                    </div>
                </button>

                <!-- Approve and Feature (admins): the same approval, and the
                     listing opens What's New at the top featured rank.
                     Immediately left of Approve, which stays furthest right. -->
                <button
                    v-if="isAdmin"
                    data-approve-feature
                    @click="onApprove(true)"
                    :disabled="processing"
                    :class="{
                        'px-6 py-3 rounded-lg transition-colors border border-black whitespace-nowrap shrink-0': true,
                        'bg-white text-black hover:bg-gray-100': !processing,
                        'bg-gray-300 text-gray-500 cursor-not-allowed': processing
                    }"
                >
                    <div class="flex items-center justify-center gap-2">
                        <LoadingSpinner v-if="isApprovingFeatured" />
                        <up-arrow-icon v-else class="w-5 h-5 fill-yellow-500 stroke-yellow-500" />
                        {{ isApprovingFeatured ? 'Approving...' : 'Approve and Feature' }}
                    </div>
                </button>

                <!-- Approve Button -->
                <button
                    @click="onApprove()"
                    :disabled="processing"
                    :class="{
                        'px-6 py-3 rounded-lg transition-colors whitespace-nowrap shrink-0': true,
                        'bg-black text-white hover:bg-gray-800': !processing,
                        'bg-gray-300 text-gray-500 cursor-not-allowed': processing
                    }"
                >
                    <div class="flex items-center justify-center gap-2">
                        <LoadingSpinner v-if="isApproving" />
                        {{ isApproving ? 'Approving...' : 'Approve' }}
                    </div>
                </button>
            </div>
        </div>

        <!-- Add this right before the final closing </div> -->
        <teleport to="body">
            <div v-if="showRejectModal" class="fixed inset-0 bg-black bg-opacity-50 flex items-end md:items-center justify-center z-50">
                <div class="bg-white w-full md:max-w-2xl md:mx-4 md:rounded-2xl rounded-t-2xl shadow-xl flex flex-col max-h-[90vh]">
                    <!-- Header -->
                    <div class="p-8 pb-6">
                        <h2 class="text-2xl font-bold mb-2">Reject Event</h2>
                        <p class="text-gray-500 font-normal">Please provide a reason for rejecting this event</p>
                    </div>

                    <!-- Content -->
                    <div class="p-8 pt-0 overflow-y-auto flex-1">
                        <div class="space-y-6">
                            <div>
                                <p class="text-gray-500 font-normal mb-4">Reason</p>
                                <textarea 
                                    v-model="rejectionReason"
                                    class="w-full text-xl border border-neutral-400 focus:border-black focus:shadow-[0_0_0_1.5px_black] rounded-2xl p-4"
                                    placeholder="Enter reason for rejection..."
                                    rows="4"
                                ></textarea>
                            </div>
                        </div>
                    </div>

                    <!-- Footer -->
                    <div class="p-8 border-t border-neutral-400">
                        <div class="flex justify-end space-x-4">
                            <button 
                                @click="closeRejectModal"
                                class="px-6 py-3 border border-neutral-400 rounded-2xl hover:bg-neutral-50 text-xl"
                            >
                                Cancel
                            </button>
                            <button 
                                @click="confirmReject"
                                :disabled="!rejectionReason.trim() || isRejecting"
                                class="px-6 py-3 bg-black text-white rounded-2xl hover:bg-gray-800 text-xl disabled:opacity-50 disabled:cursor-not-allowed"
                            >
                                <div class="flex items-center gap-2">
                                    <LoadingSpinner v-if="isRejecting" />
                                    {{ isRejecting ? 'Rejecting...' : 'Reject' }}
                                </div>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>

<script setup>
import { formatEmbargoShort } from '@/composables/dateUtils';
import { wheelchairLevel } from '@/composables/wheelchairAccess';
import { computed, ref } from 'vue';
import moment from 'moment-timezone';
import { summarizeSchedule } from '@/composables/useShowDates';
import { savedTiers } from '@/composables/useEventTickets';
import { LMap, LMarker } from "@vue-leaflet/vue-leaflet";
import MapTiles from '@/GlobalComponents/map-tiles.vue';
import UpArrowIcon from '@/GlobalComponents/up-arrow-icon.vue';
import L from "leaflet";
import "leaflet/dist/leaflet.css";
import axios from 'axios';
import { 
    RiSearchLine,
    RiTwitterLine,
    RiInstagramLine,
    RiFacebookBoxLine,
    RiPatreonLine,
} from '@remixicon/vue';
import LoadingSpinner from '@/GlobalComponents/loading-spinner.vue';
import { formatPrice } from '@/composables/useCurrency';
import LinkRequestPanel from './LinkRequestPanel.vue';

const props = defineProps({
    event: {
        type: Object,
        required: true
    }
});

const imageUrl = import.meta.env.VITE_IMAGE_URL;

// Days in the EVENT's timezone, and showtype-aware so an always-available
// listing does not read as a one-off (composables/useShowDates.js).
const scheduleSummary = computed(() => summarizeSchedule(props.event));

// The go-live day and time where the event is: "Sun, Nov 22, 8:00 AM (PST)".
const formatEmbargoDate = (date) => formatEmbargoShort(date, props.event.timezone);

// Regression: this used to hardcode a literal "$" regardless of the
// ticket's actual currency, so every non-USD event's price showed the
// wrong symbol here even though the data was already loaded correctly.
const formatTicketPrice = (ticket) => formatPrice(ticket.ticket_price, ticket.currency);

const categoryImagePath = computed(() => {
    if (props.event?.category?.images?.[0]?.path) {
        return `${imageUrl}${props.event.category.images[0].path}`;
    }
    if (props.event?.category?.thumbImagePath) {
        return `${imageUrl}${props.event.category.thumbImagePath}`;
    }
    return null;
});

const locationMapRef = ref(null);

const map = ref({
    zoom: 14,
    center: computed(() => [
        parseFloat(props.event?.location?.latitude) || 40.7127753,
        parseFloat(props.event?.location?.longitude) || -74.0059728
    ])
});

const icon = L.divIcon({
    className: 'custom-div-icon',
    html: `
        <div style="position: relative; width: 30px; height: 30px;">
            <div style="
                position: absolute;
                top: 50%;
                left: 50%;
                transform: translate(-50%, -50%);
                width: 25px;
                height: 25px;
                background: #ff385c;
                border: 3.5px solid white;
                border-radius: 50%;
                box-shadow: 0 0 0 5px #ff385c;
            "></div>
            <div style="
                position: absolute;
                top: 50%;
                left: 50%;
                transform: translate(-50%, -50%);
                width: 40px;
                height: 40px;
                background: rgba(255, 56, 92, 0.35);
                border-radius: 50%;
                animation: markerPulse 2s infinite;
            "></div>
        </div>
    `,
    iconSize: [30, 30],
    iconAnchor: [15, 15]
});

const onMapReady = () => {
    setTimeout(() => {
        if (locationMapRef.value?.leafletObject) {
            locationMapRef.value.leafletObject.invalidateSize();
            locationMapRef.value.leafletObject.setView(map.value.center, map.value.zoom);
        }
    }, 100);
};

const getYoutubeEmbedUrl = (url) => {
    if (!url) return '';
    
    // Handle different YouTube URL formats
    const regExp = /^.*(youtu.be\/|v\/|u\/\w\/|embed\/|watch\?v=|&v=)([^#&?]*).*/;
    const match = url.match(regExp);
    
    if (match && match[2].length === 11) {
        return `https://www.youtube.com/embed/${match[2]}`;
    }
    
    return url;
};

const showRejectModal = ref(false);
const rejectionReason = ref('');
const processing = ref(false);
const isRejecting = ref(false);
const isApproving = ref(false);
const isApprovingFeatured = ref(false);
const isDuplicating = ref(false);
const linkPanel = ref(null);

// Featuring is the publisher's call: only an admin account sees the button
// (the server refuses the flag from anyone else, EventPolicy::feature).
const isAdmin = computed(() => !!window.Laravel?.user?.isAdmin);

const runTypeLabel = (type) => ({
    workshop: 'Workshop',
    world_premiere: 'World premiere',
    us_premiere: 'US premiere',
    regional_premiere: 'Regional premiere',
})[type] ?? null;

const onReject = () => {
    showRejectModal.value = true;
};

const closeRejectModal = () => {
    showRejectModal.value = false;
    rejectionReason.value = '';
};

const confirmReject = async () => {
    if (!rejectionReason.value.trim() || isRejecting.value) return;
    
    try {
        processing.value = true;
        isRejecting.value = true;
        await axios.post(`/api/admin/approve/events/${props.event.slug}/reject`, {
            reason: rejectionReason.value
        });
        
        closeRejectModal();
        // Busy flags stay on while the dashboard loads, so Reject can't be sent twice.
        window.location.href = '/admin/dashboard?view=approve-events';
    } catch (error) {
        console.error('Error rejecting event:', error);
        processing.value = false;
        isRejecting.value = false;
    }
};

// Approve, or (feature === true, admins) approve and feature: one request,
// the same endpoint, `feature: true` alongside any link decision.
const onApprove = async (feature = false) => {
    const withFeature = feature === true;
    try {
        processing.value = true;
        isApproving.value = !withFeature;
        isApprovingFeatured.value = withFeature;
        const link = linkPanel.value?.decision;
        await axios.post(`/api/admin/approve/events/${props.event.slug}/approve`, {
            ...(link ? { link } : {}),
            ...(withFeature ? { feature: true } : {}),
        });
        window.location.href = '/admin/dashboard?view=approve-events';
    } catch (error) {
        console.error('Error approving event:', error);
        // A refused link undoes the approval: say why, so it can be changed.
        if (error.response?.status === 422) {
            alert(Object.values(error.response.data.errors ?? {}).flat()[0] ?? error.response.data.message);
        }
    } finally {
        processing.value = false;
        isApproving.value = false;
        isApprovingFeatured.value = false;
    }
};

const onDuplicate = async () => {
    if (confirm('Are you sure you want to duplicate this event?')) {
        try {
            processing.value = true;
            isDuplicating.value = true;
            const response = await axios.post(`/api/events/${props.event.slug}/duplicate`);
            
            // Redirect to edit page of duplicated event
            window.location.href = `/hosting/event/${response.data.event.slug}/edit`;
        } catch (error) {
            console.error('Error duplicating event:', error);
            if (error.response?.status === 422) {
                alert(error.response.data.message);
            } else {
                alert('Failed to duplicate event. Please try again.');
            }
        } finally {
            processing.value = false;
            isDuplicating.value = false;
        }
    }
};

const formatDate = (date) => {
    return moment(date).format('MMM D, YYYY');
};

// Component API
defineExpose({
    isValid: async () => true, // Review page is always valid
    submitData: () => ({}) // No data to submit from review page
});
</script>

<style>
@import 'leaflet/dist/leaflet.css';

@keyframes markerPulse {
    0% {
        transform: translate(-50%, -50%) scale(1);
        opacity: 1;
    }
    100% {
        transform: translate(-50%, -50%) scale(3);
        opacity: 0;
    }
}
</style>
