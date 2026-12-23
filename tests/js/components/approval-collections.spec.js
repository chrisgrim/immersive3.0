/** Approval Queue > Festivals: every waiting festival page can be reached and opened for review. */
import { mount, flushPromises } from '@vue/test-utils';
import axios from 'axios';
import Collections from '@/PageComponents/Admin/Approval/Collections.vue';
import CollectionReview from '@/PageComponents/Admin/Approval/CollectionReview.vue';

vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }));

const pageOf = (page, last) => ({ data: { data: [{ id: page, slug: `f-${page}`, name: `Festival ${page}`, editor: { name: 'Kick and Push' } }], current_page: page, last_page: last } });

describe('Approval Collections.vue', () => {
    beforeEach(() => vi.clearAllMocks());

    it('lists the waiting festivals with who keeps them, and steps to the next page', async () => {
        axios.get.mockResolvedValueOnce(pageOf(1, 2)).mockResolvedValueOnce(pageOf(2, 2));
        const wrapper = mount(Collections);
        await flushPromises();

        expect(axios.get).toHaveBeenCalledWith('/api/admin/approve/collections', { params: { page: 1 } });
        expect(wrapper.text()).toContain('Festival 1');
        expect(wrapper.text()).toContain('Kick and Push');
        expect(wrapper.text()).toContain('Page 1 of 2');

        await wrapper.findAll('button').find((b) => b.text() === 'Next').trigger('click');
        await flushPromises();

        expect(axios.get).toHaveBeenLastCalledWith('/api/admin/approve/collections', { params: { page: 2 } });
        expect(wrapper.text()).toContain('Festival 2');
    });

    it('opens one for review: the full festival is fetched and handed up', async () => {
        axios.get.mockResolvedValueOnce(pageOf(1, 1)).mockResolvedValueOnce({ data: { id: 1, slug: 'f-1', name: 'Festival 1' } });
        const wrapper = mount(Collections);
        await flushPromises();

        await wrapper.find('.cursor-pointer').trigger('click');
        await flushPromises();

        expect(axios.get).toHaveBeenLastCalledWith('/api/admin/collections/f-1');
        expect(wrapper.emitted('select-collection')[0][0]).toMatchObject({ slug: 'f-1' });
        expect(wrapper.text()).not.toContain('Page 1 of 1');
    });
});

describe('Approval CollectionReview.vue', () => {
    const collection = {
        id: 1, slug: 'kick-and-push', name: 'Kick and Push Festival', public_url: '/festival/kick-and-push', edit_url: '/hosting/festival/kick-and-push/edit',
        intro: '<p>Ten days of theatre.</p>', image: null,
        kept_by: { organizer: { name: 'Kick and Push', slug: 'kick-and-push' }, user: { name: 'Kate', email: 'kate@example.com' } },
        created_by: { name: 'Kate', email: 'kate@example.com' },
        editions: [{ id: 1, name: '2027', dates: 'Aug 6 to Aug 15, 2027', current: true, shows: 2, published_shows: 1 }],
    };

    beforeEach(() => {
        vi.clearAllMocks();
        delete window.location;
        window.location = { href: '' };
    });

    it('shows who keeps it and the page so far, and Approve calls the approve endpoint', async () => {
        axios.post.mockResolvedValueOnce({ data: {} });
        const wrapper = mount(CollectionReview, { props: { collection }, global: { stubs: { teleport: true } } });

        expect(wrapper.text()).toContain('Kick and Push');
        expect(wrapper.text()).toContain('kate@example.com');
        expect(wrapper.text()).toContain('Ten days of theatre.');
        expect(wrapper.text()).toContain('1 of 2 shows published');

        await wrapper.find('[data-collection-approve]').trigger('click');
        await flushPromises();

        expect(axios.post).toHaveBeenCalledWith('/api/admin/approve/collections/kick-and-push/approve');
        expect(window.location.href).toBe('/admin/dashboard?view=approve-collections');
    });

    it('Reject asks for a reason and sends it', async () => {
        axios.post.mockResolvedValueOnce({ data: {} });
        const wrapper = mount(CollectionReview, { props: { collection }, global: { stubs: { teleport: true } } });

        await wrapper.find('[data-collection-reject]').trigger('click');
        const yes = wrapper.find('[data-collection-reject-yes]');
        expect(yes.attributes('disabled')).toBeDefined();

        await wrapper.find('textarea').setValue('This is one show, not a festival.');
        await wrapper.find('[data-collection-reject-yes]').trigger('click');
        await flushPromises();

        expect(axios.post).toHaveBeenCalledWith('/api/admin/approve/collections/kick-and-push/reject', { reason: 'This is one show, not a festival.' });
    });
});
