/**
 * Specs for the admin's featured control in PageComponents/EventShow/event-actions.vue:
 * an up arrow with the current rank that opens a small pop-up offering 0..max; a
 * pick saves it (optimistically, reverting on failure) and closes the pop-up.
 * Nobody but an admin sees it; the Share and Save buttons are untouched.
 */
import { mount, flushPromises } from '@vue/test-utils';
import EventActions from '@/PageComponents/EventShow/event-actions.vue';

function mountActions(event = {}, user = { id: 7, isAdmin: true }) {
    return mount(EventActions, {
        props: {
            event: { slug: 'then-she-fell', name: 'Then She Fell', status: 'p', isFavorited: false, featured_rank: 0, ...event },
            user,
        },
        global: { directives: { 'click-outside': {} } },
    });
}

const control = (wrapper) => wrapper.find('[data-featured-control]');

test('a user or a moderator sees only Share and Save', () => {
    expect(control(mountActions({}, { id: 1, isAdmin: false })).exists()).toBe(false);
    expect(control(mountActions({}, { id: 2, isAdmin: false, isModerator: true })).exists()).toBe(false);
    expect(mountActions({}, { id: 1, isAdmin: false }).findAll('button')).toHaveLength(2);
});

test('an admin sees the current rank on the arrow', () => {
    expect(control(mountActions()).text()).toContain('Feature');
    expect(control(mountActions({ featured_rank: 4 })).text()).toContain('Featured 4');
});

test('the pop-up offers 0 to the configured maximum, the current rank pressed', async () => {
    window.Laravel.featured = { maxRank: 3, decayDays: 3 };
    const wrapper = mountActions({ featured_rank: 2 });

    await control(wrapper).find('button').trigger('click');

    const choices = wrapper.findAll('[role="dialog"] button');
    expect(choices.map((b) => b.text())).toEqual(['Off', '1', '2', '3']);
    expect(choices[2].attributes('aria-pressed')).toBe('true');
    expect(wrapper.find('[role="dialog"]').text()).toContain('every 3 days');
});

test('on a listing that is not public yet the pop-up says the clock waits for publication', async () => {
    const wrapper = mountActions({ status: 'e', featured_rank: 5 });
    await control(wrapper).find('button').trigger('click');
    expect(wrapper.find('[data-featured-waiting]').exists()).toBe(true);

    const live = mountActions({ status: 'p', featured_rank: 5 });
    await control(live).find('button').trigger('click');
    expect(live.find('[data-featured-waiting]').exists()).toBe(false);
});

test('picking a rank saves it, shows it on the arrow and closes the pop-up', async () => {
    window.Laravel.featured = { maxRank: 5, decayDays: 3 };
    window.axios.patch.mockResolvedValueOnce({ data: { featured_rank: 3 } });
    const wrapper = mountActions({ featured_rank: 5 });

    await control(wrapper).find('button').trigger('click');
    await wrapper.findAll('[role="dialog"] button')[3].trigger('click');
    await flushPromises();

    expect(window.axios.patch).toHaveBeenCalledWith('/api/admin/events/then-she-fell/featured', { rank: 3 });
    expect(control(wrapper).text()).toContain('Featured 3');
    expect(wrapper.find('[role="dialog"]').exists()).toBe(false);
});

test('picking 0 unfeatures', async () => {
    window.axios.patch.mockResolvedValueOnce({ data: { featured_rank: 0 } });
    const wrapper = mountActions({ featured_rank: 5 });

    await control(wrapper).find('button').trigger('click');
    await wrapper.findAll('[role="dialog"] button')[0].trigger('click');
    await flushPromises();

    expect(window.axios.patch).toHaveBeenCalledWith('/api/admin/events/then-she-fell/featured', { rank: 0 });
    expect(control(wrapper).text()).toContain('Feature');
    expect(control(wrapper).text()).not.toContain('Featured');
});

test('a failed save puts the rank back and says so, leaving the pop-up open', async () => {
    vi.spyOn(console, 'error').mockImplementation(() => {});
    window.axios.patch.mockRejectedValueOnce({ response: { status: 500, data: { message: 'Server error' } } });
    const wrapper = mountActions({ featured_rank: 5 });

    await control(wrapper).find('button').trigger('click');
    await wrapper.findAll('[role="dialog"] button')[2].trigger('click');
    await flushPromises();

    expect(control(wrapper).text()).toContain('Featured 5');
    expect(wrapper.find('[role="dialog"]').exists()).toBe(true);
    expect(wrapper.find('[role="dialog"]').text()).toContain('Server error');
});

test('hearting still works beside it, with its own request', async () => {
    window.axios.post.mockResolvedValueOnce({ data: {} });
    const wrapper = mountActions();

    await wrapper.findAll('button')[1].trigger('click');
    await flushPromises();

    expect(window.axios.post).toHaveBeenCalledWith('/api/events/then-she-fell/favorite');
    expect(window.axios.patch).not.toHaveBeenCalled();
});
