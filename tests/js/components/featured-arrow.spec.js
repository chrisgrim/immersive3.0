/**
 * Specs for GlobalComponents/featured-arrow.vue: the admin's arrow in a card's
 * top-left corner. Only an admin sees it; a click features at the top rank
 * or unfeatures, optimistically, without following the card's link, and goes
 * back if the request fails.
 */
import { mount, flushPromises } from '@vue/test-utils';
import FeaturedArrow from '@/GlobalComponents/featured-arrow.vue';

function admin() {
    window.Laravel.user = { id: 7, name: 'Noah', isAdmin: true, isModerator: true };
}

function arrow(event = {}, props = {}) {
    return mount(FeaturedArrow, {
        props: { event: { slug: 'sleep-no-more', status: 'p', featured_rank: 0, ...event }, ...props },
    });
}

test('a card that is not published has no arrow, even for an admin', () => {
    admin();

    expect(arrow({ status: 'r' }).find('button').exists()).toBe(false);
    expect(arrow({ status: 'e', featured_rank: 5 }).find('button').exists()).toBe(false);
    expect(arrow({ status: undefined }).find('button').exists()).toBe(false);
    expect(arrow({ status: 'p' }).find('button').exists()).toBe(true);
});

test('renders nothing for a visitor, a user or a moderator', () => {
    window.Laravel.user = null;
    expect(arrow().find('button').exists()).toBe(false);

    window.Laravel.user = { id: 1, isAdmin: false };
    expect(arrow().find('button').exists()).toBe(false);

    window.Laravel.user = { id: 2, isAdmin: false, isModerator: true };
    expect(arrow().find('button').exists()).toBe(false);
});

test('an admin sees an empty arrow on an unfeatured event and a filled one on a featured event', () => {
    admin();

    expect(arrow().find('button').attributes('aria-pressed')).toBe('false');
    expect(arrow({ featured_rank: 3 }).find('button').attributes('aria-pressed')).toBe('true');
});

test('the admin can come from the user prop as well as window.Laravel', () => {
    window.Laravel.user = null;

    expect(arrow({}, { user: { id: 7, isAdmin: true } }).find('button').exists()).toBe(true);
});

test('clicking an unfeatured event features it at the top rank from window.Laravel', async () => {
    admin();
    window.Laravel.featured = { maxRank: 4, decayDays: 2 };
    window.axios.patch.mockResolvedValueOnce({ data: { featured_rank: 4 } });
    const wrapper = arrow();

    await wrapper.find('button').trigger('click');

    // Optimistic: filled before the answer.
    expect(wrapper.find('button').attributes('aria-pressed')).toBe('true');
    await flushPromises();

    expect(window.axios.patch).toHaveBeenCalledWith('/api/admin/events/sleep-no-more/featured', { rank: 4 });
    expect(wrapper.emitted('change')[0]).toEqual([4]);
});

test('without window.Laravel.featured the top rank is 5', async () => {
    admin();
    delete window.Laravel.featured;
    window.axios.patch.mockResolvedValueOnce({ data: { featured_rank: 5 } });
    const wrapper = arrow();

    await wrapper.find('button').trigger('click');
    await flushPromises();

    expect(window.axios.patch).toHaveBeenCalledWith('/api/admin/events/sleep-no-more/featured', { rank: 5 });
});

test('clicking a featured event, at any rank, unfeatures it', async () => {
    admin();
    window.axios.patch.mockResolvedValueOnce({ data: { featured_rank: 0 } });
    const wrapper = arrow({ featured_rank: 2 });

    await wrapper.find('button').trigger('click');
    await flushPromises();

    expect(window.axios.patch).toHaveBeenCalledWith('/api/admin/events/sleep-no-more/featured', { rank: 0 });
    expect(wrapper.find('button').attributes('aria-pressed')).toBe('false');
});

test('a failed request puts the arrow back', async () => {
    admin();
    vi.spyOn(console, 'error').mockImplementation(() => {});
    window.axios.patch.mockRejectedValueOnce({ response: { status: 403 } });
    const wrapper = arrow();

    await wrapper.find('button').trigger('click');
    await flushPromises();

    expect(wrapper.find('button').attributes('aria-pressed')).toBe('false');
    expect(wrapper.emitted('change')).toBeUndefined();
});

test('the click stays on the arrow: the card link behind it is not followed', async () => {
    admin();
    const wrapper = mount({
        components: { FeaturedArrow },
        template: '<a href="/events/x" class="relative block"><featured-arrow :event="{ slug: \'x\', status: \'p\', featured_rank: 0 }" /></a>',
    });
    const outer = vi.fn();
    wrapper.element.addEventListener('click', outer);

    const click = new MouseEvent('click', { bubbles: true, cancelable: true });
    wrapper.find('button').element.dispatchEvent(click);
    await flushPromises();

    expect(click.defaultPrevented).toBe(true);
    expect(outer).not.toHaveBeenCalled();
});

test('a fresh page of cards updates the arrow, but not mid-request', async () => {
    admin();
    const wrapper = arrow({ featured_rank: 0 });

    await wrapper.setProps({ event: { slug: 'sleep-no-more', status: 'p', featured_rank: 5 } });
    expect(wrapper.find('button').attributes('aria-pressed')).toBe('true');
});
