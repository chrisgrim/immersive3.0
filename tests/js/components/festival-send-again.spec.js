import { describe, it, expect, vi, beforeEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import axios from 'axios';
import CollectionEdit from '@/PageComponents/Collections/collection-edit.vue';

vi.mock('axios');

const collection = (over = {}) => ({
    id: 1, name: 'Fest', slug: 'fest', intro: '', status: 'n', status_note: 'Sent back by a moderator.', rejection_reason: 'Add dates.',
    public_url: '/anything/fest', edit_base: '/hosting/anything/fest', festivals_url: '/hosting/festivals', photos: [], max_photos: 1,
    editor: { id: 2, name: 'Team' }, manage: true, current_edition_id: null, editions: [], ...over,
});

describe('festival editor', () => {
    beforeEach(() => vi.clearAllMocks());
    const open = (over) => mount(CollectionEdit, { props: { collection: collection(over) }, shallow: true });

    it('sends a festival that was sent back for review again, saving the words first', async () => {
        axios.post.mockResolvedValueOnce({ data: collection() }).mockResolvedValueOnce({ data: collection({ status: 'r' }) });
        const w = open();
        await w.find('[data-send-again]').trigger('click');
        await flushPromises();

        expect(axios.post.mock.calls.map(([url]) => url)).toEqual(['/hosting/anything/fest', '/hosting/anything/fest/submit']);
        expect(w.find('[data-send-again]').exists()).toBe(false);
    });

    it('offers no Send again unless it was sent back, and shows the address the server gives', async () => {
        const w = open({ status: 'p', status_note: null });
        expect(w.find('[data-send-again]').exists()).toBe(false);
        await w.find('[data-settings-card]').trigger('click');
        expect(w.find('[data-settings]').text()).toContain('/anything/');
        expect(w.findAll('button').map((b) => b.text())).not.toContain('Update');
    });
});
