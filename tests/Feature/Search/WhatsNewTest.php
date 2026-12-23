<?php

use App\Http\Controllers\Search\ListingsController;
use App\Models\Event;
use Illuminate\Http\Request;

/** /whatsnew: the unfiltered list with featured events first. A search never uses that order. */
function recordedSort(callable $call): array
{
    $sorts = [];
    $controller = new class($sorts) extends ListingsController
    {
        public function __construct(public array &$sorts) {}

        public array $searchTypes = [];

        protected function criteriaFromRequest(Request $request): array
        {
            $this->searchTypes[] = $request->searchType;

            return parent::criteriaFromRequest($request);
        }

        protected function listingOrder(bool $featuredFirst): array
        {
            return $this->sorts[] = parent::listingOrder($featuredFirst);
        }
    };
    $call($controller);
    test()->searchTypes = array_values(array_unique($controller->searchTypes));

    return $sorts;
}

test('the page opens with its own title and address, whatever else is in the query', function () {
    $this->withoutVite()->get('/whatsnew')->assertOk()
        ->assertSee("<title>What's New - Everything Immersive</title>", false)
        ->assertSee('<link rel="canonical" href="'.route('whatsnew').'" />', false);

    $this->withoutVite()->get('/whatsnew?searchType=inPerson&live=true&lat=1&lng=1')->assertOk()->assertViewIs('search.all');
});

test("What's New and its Show more put featured events first; a search never does", function () {
    $plain = ['published_at' => 'desc'];

    expect(recordedSort(fn ($c) => $c->whatsNew(Request::create('/whatsnew'))))->toBe([Event::featuredFirstSort()])
        ->and(recordedSort(fn ($c) => $c->index(Request::create('/index/search'))))->toBe([$plain])
        ->and(recordedSort(fn ($c) => $c->apiIndex(Request::create('/api/index/search?pages=2&whatsnew=1'))))->toBe([Event::featuredFirstSort()])
        ->and(recordedSort(fn ($c) => $c->apiIndex(Request::create('/api/index/search?pages=2'))))->toBe([$plain]);
});

test("What's New is never filtered, its Show more included, and keeps the campaign tags for the page view", function () {
    $request = Request::create('/whatsnew?searchType=atHome&price1=10&utm_source=news');
    recordedSort(fn ($c) => $c->whatsNew($request));
    expect($this->searchTypes)->toBe([null])->and($request->query('utm_source'))->toBe('news');

    recordedSort(fn ($c) => $c->apiIndex(Request::create('/api/index/search?pages=2&whatsnew=1&searchType=atHome')));
    expect($this->searchTypes)->toBe([null]);

    recordedSort(fn ($c) => $c->apiIndex(Request::create('/api/index/search?pages=2&searchType=atHome')));
    expect($this->searchTypes)->toBe(['atHome']);
});

test("the sitemap lists What's New", function () {
    expect($this->get('/sitemap.xml')->getContent())->toContain(route('whatsnew'));
});
