import { createApp, defineAsyncComponent } from 'vue';
import { installBladeBridge } from './bladeBridge';
import '../css/app.css';
import axios from 'axios';
import { ClickOutsideDirective } from './Directives/ClickOutsideDirective';
import { installPreloadErrorReload, shouldSuppressErrorReports } from './preloadReload';
import { carryOverGuestSearch } from './composables/useSavedSearches';

installPreloadErrorReload();

// Loading component
const LoadingComponent = {
    template: '<div class="loading-component">Loading...</div>'
};

// Error component
const ErrorComponent = {
    template: '<div class="error-component">Error loading component. Please refresh.</div>'
};

// Navigation Components
const NavComponents = {
    NavSearch: defineAsyncComponent(() => import('./PageComponents/Nav/nav-search.vue')),
    NavSearchMobile: defineAsyncComponent(() => import('./PageComponents/Nav/nav-search-mobile.vue')),
    NavProfile: defineAsyncComponent(() => import('./PageComponents/Nav/nav-profile.vue')),
    NavBarMobile: defineAsyncComponent(() => import('./PageComponents/Nav/nav-bar-mobile.vue')),
    QuickBar: defineAsyncComponent(() => import('./PageComponents/Nav/quick-bar.vue'))
};

// Search Components
const SearchComponents = {
    Location: defineAsyncComponent(() => import('./PageComponents/Search/location.vue')),
    LocationMobile: defineAsyncComponent(() => import('./PageComponents/Search/location-mobile.vue')),
    SearchAll: defineAsyncComponent(() => import('./PageComponents/Search/all.vue'))
};

// Event Show Components
const ShowComponents = {
    ShowMore: defineAsyncComponent(() => import('./GlobalComponents/show-more.vue')),
    ShowPurchase: defineAsyncComponent(() => import('./PageComponents/EventShow/show-purchase.vue')),
    ShowPurchaseMobile: defineAsyncComponent(() => import('./PageComponents/EventShow/show-purchase-mobile.vue')),
    ShowMap: defineAsyncComponent(() => import('./PageComponents/EventShow/show-map.vue')),
    ShowCalendarMobile: defineAsyncComponent(() => import('./PageComponents/EventShow/show-calendar-mobile.vue')),
    SimilarEvents: defineAsyncComponent(() => import('./PageComponents/EventShow/similar-events.vue')),
    EventActions: defineAsyncComponent(() => import('./PageComponents/EventShow/event-actions.vue'))
};

// Auth Components
const AuthComponents = {
    UserEdit: defineAsyncComponent(() => import('./Auth/user-edit.vue')),
    Login: defineAsyncComponent(() => import('./Auth/login.vue'))
};

// Organizer Components
const OrganizerComponents = {
    Show: defineAsyncComponent(() => import('./PageComponents/Organizer/show.vue')),
    Edit: defineAsyncComponent(() => import('./PageComponents/Organizer/edit.vue')),
    Index: defineAsyncComponent(() => import('./PageComponents/Organizer/index.vue'))
};

// Creation Components
const CreationComponents = {
    Hosting: defineAsyncComponent(() => import('./PageComponents/Creation/index.vue')),
    GettingStarted: defineAsyncComponent(() => import('./PageComponents/Creation/initial.vue')),
    HostingEvent: defineAsyncComponent(() => import('./PageComponents/Creation/Core/index.vue')),
    HostingEventEdit: defineAsyncComponent(() => import('./PageComponents/Creation/Core/edit.vue'))
};

// Community Components
const CommunityComponents = {
    Show: defineAsyncComponent(() => import('./PageComponents/Curated/Communities/show.vue')),
    Edit: defineAsyncComponent(() => import('./PageComponents/Curated/Communities/edit.vue')),
    Listings: defineAsyncComponent(() => import('./PageComponents/Curated/Communities/listings.vue')),
    Index: defineAsyncComponent(() => import('./PageComponents/Curated/Communities/index.vue')),
    Create: defineAsyncComponent(() => import('./PageComponents/Curated/Communities/create.vue'))
};

// Date picker with proper initialization
const DatePickerComponent = defineAsyncComponent({
    loader: () => import('@vuepic/vue-datepicker'),
    loadingComponent: LoadingComponent,
    errorComponent: ErrorComponent,
    delay: 0,
    timeout: 30000
});

// Post Components with date picker dependency
const PostComponents = {
    Edit: defineAsyncComponent({
        loader: () => import('./PageComponents/Curated/Posts/edit.vue'),
        loadingComponent: LoadingComponent,
        errorComponent: ErrorComponent,
        delay: 200,
        timeout: 30000
    }),
    Create: defineAsyncComponent({
        loader: () => import('./PageComponents/Curated/Posts/create.vue'),
        loadingComponent: LoadingComponent,
        errorComponent: ErrorComponent,
        delay: 200,
        timeout: 30000
    })
};

const app = createApp({
    data() {
        return {
            user: window.Laravel.user,
            maxPrice: null
        };
    }
});

// Catch any component-level error so one bad component can't blank the page.
// Sentry's Vue integration also installs a handler, but having our own ensures
// dev/no-DSN builds still log instead of failing silently.
app.config.errorHandler = (err, instance, info) => {
    console.error('[Vue]', info, err);
    // We've already committed to reloading for a stale chunk. Swallowed imports
    // now resolve to undefined, so anything thrown here is collateral from a page
    // that is on its way out — e.g. vue-leaflet reading .default off an undefined
    // icon module (EI-VUE-10). Don't report it.
    if (shouldSuppressErrorReports()) return;
    // Dynamic-import fetch failures are already owned by the vite:preloadError
    // reload path (preloadReload.js). Anything reaching here has already reloaded
    // once and re-failed within 10s — a transient client-network tail (flaky
    // connection, in-app browser), not a first-party bug. Don't report (EI-VUE-2).
    if (/Failed to fetch dynamically imported module|Unable to preload/.test(err?.message)) return;
    if (window.Sentry?.captureException) {
        window.Sentry.captureException(err, { extra: { vueInfo: info } });
    }
};

// Sentry (skip if no DSN configured). Lives in sentry.js so the SDK is
// tree-shaken to what we use; see the note there.
if (import.meta.env.VITE_SENTRY_DSN) {
    import('./sentry').then(({ installSentry }) => installSentry(app));
}

// Time on page and the load ping, only when the server is measuring this
// page view.
if (window.Laravel?.analyticsView) {
    import('./composables/useAnalytics').then(({ watchPage, pingPage }) => {
        if (window.Laravel.analyticsPing) pingPage(window.Laravel.analyticsView);
        if (window.Laravel.analyticsDuration) watchPage(window.Laravel.analyticsView);
    });
}

// Setup axios
window.axios = axios;
axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';
axios.defaults.timeout = 30000;

// Register date picker first
app.component('VueDatePicker', DatePickerComponent);

// Register components
app.component('vue-nav-search', NavComponents.NavSearch);
app.component('vue-nav-search-mobile', NavComponents.NavSearchMobile);
app.component('vue-nav-profile', NavComponents.NavProfile);
app.component('vue-nav-bar-mobile', NavComponents.NavBarMobile);
app.component('vue-quick-bar', NavComponents.QuickBar);

app.component('vue-search-location', SearchComponents.Location);
app.component('vue-search-location-mobile', SearchComponents.LocationMobile);
app.component('vue-search-all', SearchComponents.SearchAll);

app.component('vue-show-more', ShowComponents.ShowMore);
app.component('vue-show-purchase', ShowComponents.ShowPurchase);
app.component('vue-show-purchase-mobile', ShowComponents.ShowPurchaseMobile);
app.component('vue-show-map', ShowComponents.ShowMap);
app.component('vue-venue-map', defineAsyncComponent(() => import('./PageComponents/EventShow/venue-map.vue')));
app.component('vue-show-calendar-mobile', ShowComponents.ShowCalendarMobile);
app.component('vue-similar-events', ShowComponents.SimilarEvents);
app.component('vue-event-actions', ShowComponents.EventActions);

app.component('vue-user-profile', AuthComponents.UserEdit);
app.component('vue-user-login', AuthComponents.Login);
app.component('vue-passkey-offer', defineAsyncComponent(() => import('./GlobalComponents/passkey-offer.vue')));
app.component('vue-suggest-event', defineAsyncComponent(() => import('./GlobalComponents/suggest-event.vue')));
app.component('vue-api-tokens', defineAsyncComponent(() => import('./PageComponents/Settings/api-tokens.vue')));

app.component('vue-inbox', defineAsyncComponent(() => import('./PageComponents/Messaging/inbox.vue')));
app.component('vue-admin', defineAsyncComponent(() => import('./PageComponents/Admin/index.vue')));
app.component('vue-project-edit', defineAsyncComponent(() => import('./PageComponents/Projects/project-edit.vue')));
app.component('vue-collection-edit', defineAsyncComponent(() => import('./PageComponents/Collections/collection-edit.vue')));
app.component('vue-festivals-list', defineAsyncComponent(() => import('./PageComponents/Collections/festivals-list.vue')));
app.component('vue-festival-create', defineAsyncComponent(() => import('./PageComponents/Collections/festival-create.vue')));
app.component('vue-venue-edit', defineAsyncComponent(() => import('./PageComponents/Projects/venue-edit.vue')));
app.component('vue-venue-create', defineAsyncComponent(() => import('./PageComponents/Venues/venue-create.vue')));
app.component('vue-venue-amenities', defineAsyncComponent(() => import('./PageComponents/Venues/venue-amenities.vue')));
app.component('vue-venues-list', defineAsyncComponent(() => import('./PageComponents/Venues/venues-list.vue')));
app.component('vue-venue-claim', defineAsyncComponent(() => import('./PageComponents/Projects/venue-claim.vue')));
app.component('vue-event-credits', defineAsyncComponent(() => import('./PageComponents/Projects/event-credits.vue')));
app.component('vue-account-settings-index', defineAsyncComponent(() => import('./PageComponents/AccountSettings/index.vue')));
app.component('vue-notifications-index', defineAsyncComponent(() => import('./PageComponents/Notifications/index.vue')));
app.component('vue-profile-index', defineAsyncComponent(() => import('./PageComponents/Profile/index.vue')));

app.component('vue-organizer', OrganizerComponents.Show);
app.component('vue-organizer-edit', OrganizerComponents.Edit);
app.component('vue-organizer-index', OrganizerComponents.Index);

app.component('vue-hosting', CreationComponents.Hosting);
app.component('vue-getting-started', CreationComponents.GettingStarted);
app.component('vue-hosting-event', CreationComponents.HostingEvent);
app.component('vue-hosting-event-edit', CreationComponents.HostingEventEdit);

app.component('vue-community-show', CommunityComponents.Show);
app.component('vue-community-edit', CommunityComponents.Edit);
app.component('vue-community-listings', CommunityComponents.Listings);
app.component('vue-community-index', CommunityComponents.Index);
app.component('vue-community-create', CommunityComponents.Create);

app.component('vue-post-edit', PostComponents.Edit);
app.component('vue-post-create', PostComponents.Create);

app.directive('click-outside', ClickOutsideDirective);

// Handlers that Vue bindings written inside Blade can reach — see the module.
installBladeBridge(app);

app.mount('#app');

// A search made before logging in moves into the account (see the module).
carryOverGuestSearch();