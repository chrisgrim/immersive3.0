<?php

use App\Actions\Search\BuildSearchUrlAction;
use App\Actions\Search\EventSearchFilterBuilder;
use App\Models\Event;
use App\Models\Events\Ticket;
use App\Support\Currency;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * The price filter compares every listing in rough US dollars. It used to
 * compare the bare numbers, so a 720,000 won ticket (~$500) ran the slider
 * to $720,000 and each pixel of it was worth over $1,000.
 */
function pricedEvent(array $prices, string $currency): Event
{
    $event = Event::factory()->published()->create(['closingDate' => now()->addMonth()]);
    Ticket::handleTickets(new Request(['tickets' => collect($prices)
        ->map(fn ($price, $i) => ['name' => "Tier {$i}", 'ticket_price' => $price, 'currency' => $currency, 'description' => ''])
        ->all()]), $event);

    return $event->fresh();
}

test('every currency a ticket can be priced in has a dollar rate', function () {
    $rates = json_decode(file_get_contents(resource_path('data/usd-rates.json')), true)['rates'];

    expect(array_diff(Currency::codes(), array_keys($rates)))->toBe([]);
    expect(min($rates))->toBeGreaterThan(0);
    expect($rates['USD'])->toBe(1);
});

/** What search is sent for an event: whole dollars, since the index field is an integer. */
function indexedPrices(Event $event): array
{
    return collect($event->fresh()->toSearchableArray()['priceranges'])->pluck('price')->sort()->values()->all();
}

test('the search index holds dollars while the stored rows keep the listing\'s own currency', function () {
    $event = pricedEvent([720000, 133100], 'KRW');
    [$low, $high] = indexedPrices($event);

    expect($low)->toBeInt()->toBeGreaterThan(60)->toBeLessThan(160);
    expect($high)->toBeInt()->toBeGreaterThan(300)->toBeLessThan(900);
    expect($event->priceranges()->pluck('price')->all())->toEqualCanonicalizing(['720000', '133100']);
    expect($event->price_range)->toBe('₩133,100 - ₩720,000');
});

test('a dollar price rounds up to a whole dollar, and a whole one is untouched', function () {
    expect(indexedPrices(pricedEvent([17.50, 40], 'USD')))->toBe([18, 40]);
});

test('only free and pay-what-you-can count as free: a ticket worth cents does not', function () {
    expect(indexedPrices(pricedEvent([0, 0.01], 'USD')))->toBe([0, 0]);
    expect(indexedPrices(pricedEvent([100], 'JPY')))->toBe([1]);
    expect(indexedPrices(pricedEvent([10000], 'IDR')))->toBe([1]);
    expect(indexedPrices(pricedEvent([1], 'KRW')))->toBe([1]);
});

test('each ticket converts from its own currency', function () {
    $event = pricedEvent([100], 'USD');
    $event->tickets()->create(['name' => 'Premium', 'ticket_price' => 720000, 'currency' => 'KRW', 'description' => '']);

    expect(indexedPrices($event)[1])->toBeLessThan(900);
});

test('the slider never runs past its top, whatever one listing costs, even on a value cached before', function () {
    pricedEvent([150000], 'USD');
    $top = fn () => $this->getJson('/api/price/max/cached')->assertOk()->json('maxPrice');

    expect($top())->toBe(EventSearchFilterBuilder::PRICE_TOP);
    Cache::put('max-price', 720000);
    expect($top())->toBe(EventSearchFilterBuilder::PRICE_TOP);
});

test('a price range means what the slider shows', function () {
    $limits = fn ($min, $max) => EventSearchFilterBuilder::priceLimits($min, $max);

    expect($limits(0, 720000))->toBe([null, null]);
    expect($limits(0, 1000))->toBe([null, null]);
    expect($limits(0, null))->toBe([null, null]);
    expect($limits(20, 720000))->toBe([20, null]);
    expect($limits(0, 999))->toBe([0, 999]);
    expect($limits(0, 0))->toBe([0, 0]);
    expect($limits('10', '50'))->toBe([10, 50]);
    expect($limits(-10, -5))->toBe([null, null]);
    expect($limits(2500, 720000))->toBe([1000, null]);
});

test('no limit adds no price filter, so events without a price stay in', function () {
    $filters = fn ($min, $max) => (new EventSearchFilterBuilder)->searchFilters(['priceMin' => $min, 'priceMax' => $max]);

    expect($filters(0, 720000))->not->toHaveKey('prices');
    expect($filters(0, 0)['prices']->buildQuery()['range']['priceranges.price'])->toEqual(['gte' => 0, 'lte' => 0]);
});

test('reopening a saved search keeps a real limit, free only included, and drops a former top', function () {
    $url = fn (array $price) => (new BuildSearchUrlAction)->handle(['searchType' => 'allEvents', 'price' => $price]);

    expect($url([0, 720000]))->not->toContain('price');
    expect($url([0, 250]))->toContain('price1=250')->not->toContain('price0');
    expect($url([0, 0]))->toContain('price1=0');
    expect($url([50, 720000]))->toContain('price0=50')->not->toContain('price1');
});

test('the page and the server agree on the slider\'s top', function () {
    preg_match('/export const PRICE_TOP = (\d+);/', file_get_contents(resource_path('js/composables/priceFilter.js')), $m);

    expect((int) $m[1])->toBe(EventSearchFilterBuilder::PRICE_TOP);
});
