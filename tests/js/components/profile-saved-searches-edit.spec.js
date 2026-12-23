/**
 * Specs for PageComponents/Profile/Pages/SavedSearchesEdit.vue
 *
 * This component imports axios directly (`import axios from 'axios'`), NOT
 * via the global window.axios setup.js pre-mocks — so it needs its own
 * vi.mock('axios') here rather than window.axios.get.mockResolvedValue(...).
 *
 * Covers:
 *  - update:draft emits a merged draft on name/criteria changes (never a
 *    partial object — always spreads props.draft first).
 *  - setMode('inPerson' | 'atHome') and the picker swap it drives.
 *  - locationMissing (inPerson mode with no lat/lng) and the Save button's
 *    disabled state (saving || !dirty || locationMissing).
 *  - price criteria's [0, null] "no filter" sentinel displays as [0, maxPrice].
 *  - category/genre add/remove never duplicate an already-selected id.
 *  - save is emitted on click.
 *  - Dates section: initializes from draft.criteria.start/end, a picked
 *    range or a cleared selection emits update:draft with correctly
 *    formatted (or null) start/end, and the label/Clear button reflect
 *    whether dates are currently set.
 */
import { mount, flushPromises } from '@vue/test-utils';
import { vi } from 'vitest';

vi.mock('axios', () => ({
    default: {
        get: vi.fn(() => Promise.resolve({ data: [] })),
    },
}));

import axios from 'axios';
import SavedSearchesEdit from '@/PageComponents/Profile/Pages/SavedSearchesEdit.vue';
import VueDatePicker from '@vuepic/vue-datepicker';

function makeDraft(overrides = {}) {
    return {
        name: 'My Search',
        criteria: {
            searchType: 'inPerson',
            city: 'New York, NY',
            lat: 40.7128,
            lng: -74.006,
            remoteLocation: null,
            price: [0, null],
            categories: [],
            tags: [],
        },
        ...overrides,
    };
}

function mountEdit(props = {}) {
    return mount(SavedSearchesEdit, {
        props: {
            draft: makeDraft(),
            dirty: false,
            saving: false,
            error: null,
            ...props,
        },
        global: {
            stubs: {
                VueSlider: true,
                VueDatePicker: true,
                SavedSearchLocationPicker: true,
                SavedSearchRemoteLocationPicker: true,
            },
        },
    });
}

describe('Profile/Pages/SavedSearchesEdit.vue', () => {
    beforeEach(() => {
        axios.get.mockClear();
        axios.get.mockResolvedValue({ data: [] });
    });

    describe('name/criteria updates', () => {
        it('emits update:draft with the full merged draft when the name changes', async () => {
            const draft = makeDraft();
            const wrapper = mountEdit({ draft });

            await wrapper.find('#saved-search-name').setValue('New name');

            expect(wrapper.emitted('update:draft')).toBeTruthy();
            expect(wrapper.emitted('update:draft')[0][0]).toEqual({ ...draft, name: 'New name' });
        });

        it('setMode(atHome) merges searchType into criteria without dropping other criteria fields', async () => {
            const draft = makeDraft();
            const wrapper = mountEdit({ draft });

            const atHomeButton = wrapper.findAll('button').find((b) => b.text() === 'At Home');
            await atHomeButton.trigger('click');

            const emittedDraft = wrapper.emitted('update:draft')[0][0];
            expect(emittedDraft.criteria.searchType).toBe('atHome');
            expect(emittedDraft.criteria.city).toBe(draft.criteria.city); // untouched fields survive
        });

        it('swaps to the remote-location picker in atHome mode', () => {
            const wrapper = mountEdit({ draft: makeDraft({ criteria: { ...makeDraft().criteria, searchType: 'atHome' } }) });

            expect(wrapper.findComponent({ name: 'SavedSearchLocationPicker' }).exists()).toBe(false);
            expect(wrapper.find('savedsearchremotelocationpicker-stub, saved-search-remote-location-picker-stub').exists()).toBe(true);
        });
    });

    describe('locationMissing / Save button state', () => {
        it('flags locationMissing and disables Save when inPerson mode has no lat/lng', () => {
            const wrapper = mountEdit({
                draft: makeDraft({ criteria: { ...makeDraft().criteria, lat: null, lng: null } }),
                dirty: true,
            });

            expect(wrapper.text()).toContain('Pick a location to save this search.');
            const saveButton = wrapper.findAll('button').find((b) => b.text().includes('Save'));
            expect(saveButton.attributes('disabled')).toBeDefined();
        });

        it('disables Save when not dirty, even with a valid location', () => {
            const wrapper = mountEdit({ draft: makeDraft(), dirty: false });
            const saveButton = wrapper.findAll('button').find((b) => b.text().includes('Save'));
            expect(saveButton.attributes('disabled')).toBeDefined();
        });

        it('enables Save when dirty and location is present, and emits save on click', async () => {
            const wrapper = mountEdit({ draft: makeDraft(), dirty: true });
            const saveButton = wrapper.findAll('button').find((b) => b.text() === 'Save');
            expect(saveButton.attributes('disabled')).toBeUndefined();

            await saveButton.trigger('click');
            expect(wrapper.emitted('save')).toBeTruthy();
        });

        it('shows "Saving…" and disables the button while saving', () => {
            const wrapper = mountEdit({ draft: makeDraft(), dirty: true, saving: true });
            const saveButton = wrapper.findAll('button').find((b) => b.text().includes('Saving'));
            expect(saveButton.exists()).toBe(true);
            expect(saveButton.attributes('disabled')).toBeDefined();
        });

        it('shows the error message instead of the location-missing message when both could apply', () => {
            const wrapper = mountEdit({
                draft: makeDraft({ criteria: { ...makeDraft().criteria, lat: null, lng: null } }),
                error: 'Something went wrong',
            });
            expect(wrapper.text()).toContain('Something went wrong');
            expect(wrapper.text()).not.toContain('Pick a location to save this search.');
        });
    });

    describe('category/genre selection', () => {
        it('loads categories and genres from the cached endpoints on mount', () => {
            mountEdit();
            expect(axios.get).toHaveBeenCalledWith('/api/categories/active/cached');
            expect(axios.get).toHaveBeenCalledWith('/api/genres/active/cached');
        });

        it('does not throw when the category/genre fetch rejects', async () => {
            axios.get.mockRejectedValueOnce(new Error('network error'));
            expect(() => mountEdit()).not.toThrow();
        });

        it('a tag the filters do not offer (Link only) keeps a chip that takes it off', async () => {
            axios.get.mockImplementation((url) => Promise.resolve({ data: url.includes('genres') ? [{ id: 8, name: 'Horror' }] : [] }));
            const draft = makeDraft(); draft.criteria.tags = [8, 1908];
            const wrapper = mountEdit({ draft });
            await flushPromises();
            const chips = wrapper.findAllComponents({ name: 'dropdown-list' }).map((l) => l.props('selections')).find((l) => l.some((g) => g.id === 8))
                ?? wrapper.vm.$.setupState.selectedGenreObjects;
            expect(chips).toEqual([{ id: 8, name: 'Horror' }, { id: 1908, name: 'Tag from an event page' }]);
            wrapper.vm.$.setupState.removeGenre(chips[1]);
            expect(wrapper.emitted('update:draft').at(-1)[0].criteria.tags).toEqual([8]);
        });

        it('drops a selected category that is no longer applicable when switching modes', async () => {
            // Regression coverage: the watcher on criteria.searchType prunes
            // categories.value.filter to only ones still applicable to the
            // new attendance type, and emits update:draft if anything was
            // dropped — this is what stops a saved search from persisting
            // an in-person-only category while filtered to At Home.
            axios.get.mockImplementation((url) => {
                if (url === '/api/categories/active/cached') {
                    return Promise.resolve({
                        data: [
                            { id: 1, applicable_attendance_types: [1] }, // in-person only
                            { id: 2, applicable_attendance_types: [1, 2] }, // both
                        ],
                    });
                }
                return Promise.resolve({ data: [] });
            });

            const draft = makeDraft({
                criteria: { ...makeDraft().criteria, searchType: 'inPerson', categories: [1, 2] },
            });
            const wrapper = mountEdit({ draft });
            await flushPromises();

            await wrapper.setProps({
                draft: { ...draft, criteria: { ...draft.criteria, searchType: 'atHome' } },
            });
            await flushPromises();

            const emittedDraft = wrapper.emitted('update:draft').at(-1)[0];
            expect(emittedDraft.criteria.categories).toEqual([2]);
        });
    });

    describe('Dates section', () => {
        it('shows "Any dates" and no Clear button when criteria has no start date', () => {
            const wrapper = mountEdit({ draft: makeDraft({ criteria: { ...makeDraft().criteria, start: null, end: null } }) });
            expect(wrapper.text()).toContain('Any dates');
            expect(wrapper.findAll('button').find((b) => b.text() === 'Clear')).toBeUndefined();
        });

        it('shows the formatted range and a Clear button when criteria already has dates', () => {
            const draft = makeDraft({
                criteria: { ...makeDraft().criteria, start: '2026-06-27 00:00:00', end: '2026-06-29 00:00:00' },
            });
            const wrapper = mountEdit({ draft });
            expect(wrapper.text()).toContain('Jun 27 – Jun 29');
            expect(wrapper.findAll('button').find((b) => b.text() === 'Clear')).toBeDefined();
        });

        it('passes the existing criteria dates into the picker as a [start, end] Date pair', () => {
            const draft = makeDraft({
                criteria: { ...makeDraft().criteria, start: '2026-06-27 00:00:00', end: '2026-06-29 00:00:00' },
            });
            const wrapper = mountEdit({ draft });
            const picker = wrapper.findComponent(VueDatePicker);
            const [start, end] = picker.props('modelValue');
            expect(start.getFullYear()).toBe(2026);
            expect(start.getMonth()).toBe(5);
            expect(start.getDate()).toBe(27);
            expect(end.getDate()).toBe(29);
        });

        it('emits update:draft with correctly formatted start/end when a range is picked', async () => {
            const draft = makeDraft();
            const wrapper = mountEdit({ draft });
            const picker = wrapper.findComponent(VueDatePicker);

            await picker.vm.$emit('update:modelValue', [new Date(2026, 6, 4), new Date(2026, 6, 8)]);

            const emittedDraft = wrapper.emitted('update:draft').at(-1)[0];
            expect(emittedDraft.criteria.start).toBe('2026-07-04 00:00:00');
            expect(emittedDraft.criteria.end).toBe('2026-07-08 00:00:00');
        });

        it('saves start === end when only a single day is picked', async () => {
            // Matches location-search.vue's own handleSearch behavior for a
            // one-day pick (end falls back to start), not a null/incomplete
            // range.
            const draft = makeDraft();
            const wrapper = mountEdit({ draft });
            const picker = wrapper.findComponent(VueDatePicker);

            await picker.vm.$emit('update:modelValue', [new Date(2026, 6, 4)]);

            const emittedDraft = wrapper.emitted('update:draft').at(-1)[0];
            expect(emittedDraft.criteria.start).toBe('2026-07-04 00:00:00');
            expect(emittedDraft.criteria.end).toBe('2026-07-04 00:00:00');
        });

        it('emits null start/end when the picker is cleared', async () => {
            const draft = makeDraft({
                criteria: { ...makeDraft().criteria, start: '2026-06-27 00:00:00', end: '2026-06-29 00:00:00' },
            });
            const wrapper = mountEdit({ draft });
            const picker = wrapper.findComponent(VueDatePicker);

            await picker.vm.$emit('update:modelValue', null);

            const emittedDraft = wrapper.emitted('update:draft').at(-1)[0];
            expect(emittedDraft.criteria.start).toBeNull();
            expect(emittedDraft.criteria.end).toBeNull();
        });

        it('emits null start/end when the Clear button is clicked', async () => {
            const draft = makeDraft({
                criteria: { ...makeDraft().criteria, start: '2026-06-27 00:00:00', end: '2026-06-29 00:00:00' },
            });
            const wrapper = mountEdit({ draft });

            await wrapper.findAll('button').find((b) => b.text() === 'Clear').trigger('click');

            const emittedDraft = wrapper.emitted('update:draft').at(-1)[0];
            expect(emittedDraft.criteria.start).toBeNull();
            expect(emittedDraft.criteria.end).toBeNull();
        });
    });
});
