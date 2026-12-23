import { mount, flushPromises } from '@vue/test-utils'
import Tags from '@/PageComponents/Admin/Settings/Tags.vue'

const tag = () => ({ id: 1908, name: 'Terpeca winner', rank: 0, admin: 0, created_at: '2026-12-22T15:30:51Z', images: [] })

describe('admin tags', () => {
    let axios

    beforeEach(() => {
        axios = window.axios
        axios.get.mockResolvedValue({ data: { data: [tag()], current_page: 1, last_page: 1, total: 1 } })
        axios.patch.mockResolvedValue({ data: {} })
    })
    afterEach(() => vi.restoreAllMocks())

    const open = async () => {
        const w = mount(Tags)
        await flushPromises()
        return { w, type: w.find('tbody select') }
    }

    it('saves Link only', async () => {
        vi.spyOn(window, 'confirm').mockReturnValue(true)
        const { type } = await open()
        expect(type.findAll('option').map((o) => o.text())).toEqual(['Guest', 'Admin', 'Link only'])
        await type.trigger('focus')
        await type.setValue(2)
        await flushPromises()
        expect(axios.patch).toHaveBeenCalledWith('/api/admin/settings/genres/1908', { admin: 2 })
    })

    it('goes back to the type it was when the question is answered no', async () => {
        vi.spyOn(window, 'confirm').mockReturnValue(false)
        const { type } = await open()
        await type.trigger('focus')
        await type.setValue(2)
        await flushPromises()
        expect(axios.patch).not.toHaveBeenCalled()
        expect(type.element.value).toBe('0')
    })
})
