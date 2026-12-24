import { describe, it, expect, vi, beforeEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import axios from 'axios';
import CollectionEdit from '@/PageComponents/Collections/collection-edit.vue';
import FestivalCreate from '@/PageComponents/Collections/festival-create.vue';

vi.mock('axios');

const list = (id, name) => ({ id, name, starts_on: null, ends_on: null, dates: null, current: false, events: [] });
const page = (over = {}) => ({
    id: 1, kind: 'collection', name: 'TERPECA 2026', slug: 'terpeca-2026', intro: '', status: 'p', status_note: null, rejection_reason: null,
    public_url: '/series/terpeca-2026', edit_base: '/hosting/series/terpeca-2026', festivals_url: '/hosting/collections', photos: [], max_photos: 1,
    editor: null, manage: true, current_edition_id: null, editions: [list(1, 'Winners'), list(2, 'Finalists')], ...over,
});
const open = (over) => mount(CollectionEdit, { props: { collection: page(over) }, shallow: true, global: { directives: { clickOutside: {} } } });
const section = async (w, name) => { await w.findAll('button').find((b) => b.text().includes(name)).trigger('click'); };

describe('a collection in the festival editor', () => {
    beforeEach(() => vi.clearAllMocks());

    it('has lists with no dates, no current and no organizer, and never says festival or edition', async () => {
        const w = open();
        expect(w.text()).not.toMatch(/festival|edition/i);
        await section(w, 'Lists and shows');
        expect(w.findAll('input[type="date"]')).toHaveLength(0);
        expect(w.text()).not.toMatch(/festival|edition|Make current|Past|No dates set/i);
        await w.find('[data-settings-card]').trigger('click');
        expect(w.find('[data-settings-editor-search]').exists()).toBe(false);
        expect(w.find('[data-settings]').text()).not.toMatch(/festival|Belongs to/i);
    });

    it('moves a list up, and saves the address without an organizer', async () => {
        axios.post.mockResolvedValueOnce({ data: page({ editions: [list(2, 'Finalists'), list(1, 'Winners')] }) }).mockResolvedValueOnce({ data: page() });
        const w = open();
        await section(w, 'Lists and shows');
        expect(w.findAll('[data-move-up]')).toHaveLength(1);
        await w.find('[data-move-up]').trigger('click');
        await flushPromises();
        expect(axios.post).toHaveBeenLastCalledWith('/hosting/series/terpeca-2026/order', { list_ids: [2, 1] });

        await w.find('[data-settings-card]').trigger('click');
        await w.find('[data-settings-save]').trigger('click');
        await flushPromises();
        expect(axios.post).toHaveBeenLastCalledWith('/hosting/series/terpeca-2026/settings', { slug: 'terpeca-2026' });
    });

    it('leaves the festival editor as it was', async () => {
        const w = open({ kind: 'festival', public_url: '/festival/x', editor: { id: 2, name: 'Team' }, editions: [{ ...list(1, '2027'), current: true }, list(2, '2026')] });
        await section(w, 'Editions and shows');
        expect(w.findAll('input[type="date"]')).toHaveLength(2);
        expect(w.text()).toContain('Make current');
        expect(w.find('[data-move-up]').exists()).toBe(false);
    });
});

describe('adding a collection', () => {
    it('asks for the name only and posts to the collections page', async () => {
        axios.post.mockRejectedValueOnce({ response: { data: { message: 'No' } } });
        const w = mount(FestivalCreate, { props: { setup: { kind: 'collection', pages_url: '/hosting/collections', admin: true, organizers: [] } } });
        expect(w.find('[data-festival-organizer-search]').exists()).toBe(false);
        expect(w.text()).not.toMatch(/festival|Who runs it/i);
        await w.find('[data-festival-name]').setValue('TERPECA 2026');
        await w.find('[data-create]').trigger('click');
        await flushPromises();
        expect(axios.post).toHaveBeenCalledWith('/hosting/collections', { name: 'TERPECA 2026' });
    });
});
