import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, expect, it, vi } from 'vitest';
import axios from 'axios';
import Analytics from '@/PageComponents/Admin/Management/Analytics.vue';
import AnalyticsSection from '@/PageComponents/Admin/Management/AnalyticsSection.vue';

vi.mock('axios', () => ({ default: { get: vi.fn() } }));

/**
 * The admin Insights page shows everyone the server saw beside the
 * browser-confirmed and engaged people, and says when browser confirmation
 * has not been switched on instead of showing zeros.
 */
const report = (confirmed, measuredSince = confirmed === null ? null : '2026-09-28') => ({
    days: 30,
    since: '2026-09-04T00:00:00Z',
    totals: { people: { total: 50, visitors: 40, visitors_on_measured_days: confirmed === null ? null : 30, confirmed_visitors: confirmed, engaged_visitors: confirmed === null ? null : 10, measured_since: measuredSince } },
    totals_previous: { people: { total: 30, visitors: 20, visitors_on_measured_days: null, confirmed_visitors: null, engaged_visitors: null, measured_since: null } },
    zero_result_total: 0,
    daily: [],
    searches: [],
    at_home_searches: [],
    zero_result_searches: [],
    events: [],
    view_sources: { by_kind: {}, outside_sites: {} },
    search_clicks: { searches: 0, searches_with_a_click: 0, click_rate: null, by_position: {} },
    countries: { US: { visitors: 30, visitors_on_measured_days: confirmed === null ? null : 20, confirmed } },
    bots: { days: 30, all_rows: 0, flagged: 0, share: null, crawler: 0, no_user_agent: 0, over_daily_cap: 0, datacenter: 0, odd_headers: 0, automation: 0 },
});

const mountWith = async (data) => {
    axios.get.mockResolvedValue({ data });
    const w = mount(Analytics);
    await flushPromises();
    return w;
};

afterEach(() => vi.clearAllMocks());

it('shows browser-confirmed and engaged visits next to all visits, as shares of the measured days only', async () => {
    const w = await mountWith(report(15));

    expect(w.text()).toContain('Visits (browser confirmed)');
    // 15 of the 30 visits since measuring began, not of all 40.
    expect(w.text()).toContain('50% of 30 visits, whole days since Sep 28');
    // Engaged: 10 of the 15 confirmed.
    expect(w.text()).toContain('66.7% of 15 confirmed visits, whole days since Sep 28');
    expect(w.text()).toContain('Measured since Sep 28');
    expect(w.text()).toContain('Both columns count days since Sep 28 only.');
    // The country's measured-day visits, not all of them.
    expect(w.text()).toContain('United States20');
    expect(w.text()).not.toContain('No whole measured day yet');
});

it('says confirmation has not started rather than showing zeros, for engaged too', async () => {
    const w = await mountWith(report(null));

    expect(w.text().match(/No whole measured day yet/g)).toHaveLength(2);
    expect(w.text()).toContain('Confirmed starts once browser confirmation is switched on.');
});

it('switches the visits card from countries to devices, with each device\'s share', async () => {
    const w = await mountWith({ ...report(null), devices: { mobile: { visitors: 30, visitors_on_measured_days: null, confirmed: null }, desktop: { visitors: 10, visitors_on_measured_days: null, confirmed: null } } });

    expect(w.text()).toContain('Visits by Country');
    await w.findAll('button').find((b) => b.text() === 'Device').trigger('click');

    expect(w.text()).toContain('Visits by Device');
    expect(w.text()).toContain('Phone75%30');
    expect(w.text()).toContain('Computer25%10');
    expect(w.text()).not.toContain('United States');
});

it('shows all device visits when devices have no measured days yet, and says from when devices count', async () => {
    const w = await mountWith({ ...report(15), devices_since: '2026-09-30', devices: { mobile: { visitors: 8, visitors_on_measured_days: null, confirmed: null } } });

    await w.findAll('button').find((b) => b.text() === 'Device').trigger('click');

    // Not "0" just because measuring started before device recording.
    expect(w.text()).toContain('Phone100%8');
    expect(w.text()).toContain('Devices are counted from Sep 30, when we started recording them.');
    expect(w.text()).toContain('Confirmed starts after the first whole day these were recorded.');
});

const rangeFrom = (since, days, countingSince) => ({
    ...report(null),
    since: `${since}T00:00:00+00:00`,
    days,
    counting_since: countingSince,
});

it('offers 180 days and a year', async () => {
    const w = await mountWith(report(null));

    await w.findAll('button').find((b) => b.text().endsWith('1 year')).trigger('click');
    expect(axios.get).toHaveBeenLastCalledWith('/api/admin/analytics', { params: { days: 365 } });
    expect(w.findAll('button').some((b) => b.text().endsWith('180 days'))).toBe(true);
});

it('says when counting started for a range that reaches back before it', async () => {
    const w = await mountWith(rangeFrom('2025-12-11', 365, '2026-10-03'));
    expect(w.text()).toContain('Counting since October 3, 2026');

    expect((await mountWith(rangeFrom('2026-10-03', 69, '2026-10-03'))).text()).not.toContain('Counting since');
});

it('compares with the period before only when the report holds one', async () => {
    const busy = { event_view: { total: 100, visitors: 50 }, ticket_click: { total: 20, visitors: 10 } };
    const data = report(15);
    data.totals = { ...data.totals, ...busy };
    data.totals_previous = { ...data.totals, event_view: { total: 50, visitors: 25 } };
    const compared = await mountWith(data);
    expect(compared.text()).toContain('vs 20 the 30 days before');
    expect(compared.text()).toContain('↑ 100%');

    const alone = (await mountWith({ ...data, totals_previous: null })).text();
    expect(alone).not.toContain('30 days before');
    expect(alone).not.toMatch(/[↑↓]/);
    expect(alone).toContain('No full period before to compare with');
});

it('a section page says when counting started, only for a range that reaches back before it', async () => {
    const section = async (since) => {
        axios.get.mockResolvedValue({ data: { name: 'places', days: 365, since, counting_since: '2026-10-03', rows: [] } });
        const w = mount(AnalyticsSection, { props: { name: 'places', days: 365, dayOptions: [{ days: 365, label: '1 year' }] } });
        await flushPromises();
        return w.text();
    };

    expect(await section('2025-12-11')).toContain('Counting since October 3, 2026');
    expect(await section('2026-10-03')).not.toContain('Counting since');
});

it('asks for the year to date by name, and says the January 1 it starts from', async () => {
    const w = await mountWith(report(null));
    axios.get.mockResolvedValue({ data: { ...report(null), range: 'ytd', days: 344, since: '2026-01-01T00:00:00+00:00', counting_since: '2026-10-03' } });

    await w.findAll('button').find((b) => b.text().includes('Year to date')).trigger('click');
    await flushPromises();

    expect(axios.get).toHaveBeenLastCalledWith('/api/admin/analytics', { params: { days: 'ytd' } });
    expect(w.text()).toContain('Since January 1, 2026 · Counting since October 3, 2026');
});
