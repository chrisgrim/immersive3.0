@extends('layouts.master-container')

@php
    // The show run page's layout, for a festival: the top box on the left
    // (picture, name, core info, this edition's dates), this edition's shows
    // on the right, past editions folded up below them. A collection
    // ($lists) has no organizer or dates: every list shows open, in order.
    $lists = $page['lists'];
    $noun = $collection->noun();
    $listItems = $lists?->flatMap(fn ($list) => $list['shows'])->unique('id')->values()
        ->map(fn ($run, $index) => ['@type' => 'ListItem', 'position' => $index + 1, 'url' => url($run['url'])]);
    $url = url($collection->publicPath());
    $image = $page['image'] ? config('app.image_url').$page['image'] : null;
    $intro = $collection->intro ? \App\Support\VueSafe::html(Purifier::clean($collection->intro, 'blurb')) : null;
    // The intro is stored as HTML (its & is &amp;): the plain text of it, so
    // the meta tag (escaped once by Blade) and the JSON-LD (by @json) are right.
    $description = $collection->intro ? \Illuminate\Support\Str::limit(trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($collection->intro), ENT_QUOTES | ENT_HTML5, 'UTF-8'))), 160) : null;
    $current = $page['current'];
    $subEvents = collect($current['shows'] ?? [])
        ->reject(fn ($run) => ($run['in_person'] ?? true) && ! $run['place'])
        ->take(20)->map(fn ($run) => array_filter([
            '@type' => 'Event',
            'name' => $run['name'],
            'url' => url($run['url']),
            'startDate' => $run['start'],
            'endDate' => $run['end'] ?? null,
            'eventAttendanceMode' => ($run['in_person'] ?? true) ? 'https://schema.org/OfflineEventAttendanceMode' : 'https://schema.org/OnlineEventAttendanceMode',
            'image' => $run['large_image'] ? config('app.image_url').$run['large_image'] : $image,
            'location' => ! $run['place'] ? null : (($run['in_person'] ?? true)
                ? ['@type' => 'Place', 'name' => $run['place'], 'address' => $run['place']]
                : ['@type' => 'VirtualLocation', 'url' => url($run['url'])]),
            'organizer' => $run['presenter'] ? [
                '@type' => 'Organization',
                'name' => $run['presenter']->name,
                'url' => url($run['presenter']->publicPath()),
            ] : null,
        ]))->values();
    // Where the festival is: each city its in-person shows are in, once.
    // Google refuses a festival with no start date or no real place (it does
    // not take online ones), so without both it gets no event block.
    $places = collect($current['shows'] ?? [])->filter(fn ($run) => ($run['in_person'] ?? true) && $run['place'])->pluck('place')->unique()->values()
        ->map(fn ($place) => ['@type' => 'Place', 'name' => $place, 'address' => $place]);
    $festivalLocation = $places->count() > 1 ? $places : $places->first();
@endphp

@section('meta')
    <title>{{ $collection->name }}{{ $current && $current['name'] ? ' '.$current['name'] : '' }} · Everything Immersive</title>
    <link rel="canonical" href="{{ $url }}" />
    @if($preview)
        <meta name="robots" content="noindex" />
    @endif
    @if($description)
        <meta name="description" content="{{ $description }}" />
        <meta property="og:description" content="{{ $description }}" />
    @endif
    <meta property="og:locale" content="en_US" />
    <meta property="og:type" content="website" />
    <meta property="og:title" content="{{ $collection->name }}" />
    <meta property="og:url" content="{{ $url }}" />
    <meta property="og:site_name" content="Everything Immersive" />
    @if($image)
        <meta property="og:image" content="{{ $image }}" />
        <meta name="twitter:image" content="{{ $image }}" />
    @endif
    <meta name="twitter:card" content="summary_large_image" />
    <meta name="twitter:title" content="{{ $collection->name }}" />
    @if(! $preview && ($lists || ($festivalLocation && $current['start'])))
    <script type="application/ld+json">
    @if($lists)
    {
        "@@context": "https://schema.org",
        "@type": "ItemList",
        "name": @json($collection->name),
        @if($description)
        "description": @json($description),
        @endif
        @if($image)
        "image": @json($image),
        @endif
        "numberOfItems": @json($page['show_count']),
        "itemListElement": @json($listItems),
        "url": @json($url)
    }
    @else
    {
        "@@context": "https://schema.org",
        "@type": "Festival",
        "name": @json($collection->name),
        @if($description)
        "description": @json($description),
        @endif
        @if($image)
        "image": @json($image),
        @endif
        "startDate": @json($current['start']),
        "location": @json($festivalLocation),
        @if($current['end'])
        "endDate": @json($current['end']),
        @endif
        @if($subEvents->isNotEmpty())
        "subEvent": @json($subEvents),
        @endif
        "url": @json($url)
    }
    @endif
    </script>
    @endif
@endsection

{{-- Pinned header on this page: only the shows on the right scroll. --}}
@push('head')
    <style>#header{position:sticky;top:0;z-index:50;background:#fff}</style>
@endpush

@section('nav')
    @if (Browser::isMobile())
        <vue-nav-bar-mobile :user="user"></vue-nav-bar-mobile>
    @else
        @include('nav.nav-limited-search', ['scrollAway' => true])
    @endif
@endsection

@section('content')
    @php($maker = $collection->editor)
    @php($tabBar = Browser::isMobile())
    @if($preview)
        <div class="bg-neutral-900 text-white">
            <div class="max-w-[111rem] mx-auto py-3 px-[2.4rem] lg:px-0">
                <p class="text-lg font-medium text-white transform-none">{{ $previewNote ?? 'Preview: this page opens to visitors once one of its shows is published.' }}</p>
            </div>
        </div>
    @endif
    <div class="mx-auto w-full max-w-[111rem] px-[2.4rem] {{ $tabBar ? 'pb-[12rem]' : 'pb-[4rem]' }} lg:px-0 lg:py-0">
        <div class="flex flex-col lg:flex-row lg:items-start lg:gap-[6.4rem]">
            {{-- Left: the top box. --}}
            <div class="w-full lg:w-[40.6rem] flex-shrink-0 lg:pt-16 lg:pb-8 lg:px-4 lg:-mx-4 lg:sticky lg:top-[var(--nav-bar-height,8rem)] lg:h-[calc(100vh-var(--nav-bar-height,8rem))] lg:overflow-y-auto [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
                <div class="relative -mx-[2.4rem] lg:mx-0">
                    <div class="relative h-[20rem] w-full overflow-hidden bg-neutral-100 lg:h-auto lg:w-[20rem] lg:mx-auto lg:aspect-[3/4] lg:rounded-3xl">
                        @if($image)
                            <img src="{{ $image }}" alt="{{ $collection->name }}" class="w-full h-full object-cover" fetchpriority="high">
                        @endif
                        @can('edit', $collection)
                            <a href="{{ $collection->editPath() }}" aria-label="Edit this {{ $noun }}" class="absolute top-[1.2rem] right-[1.2rem] w-[3.6rem] h-[3.6rem] rounded-full bg-white/90 backdrop-blur shadow-[0_2px_8px_rgba(0,0,0,0.18)] flex items-center justify-center hover:bg-white hover:scale-105 transition">
                                <svg width="18" height="18" class="w-[1.8rem] h-[1.8rem]" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" /></svg>
                            </a>
                        @endcan
                    </div>
                    <button type="button" aria-label="Go back"
                        onclick="if (window.history.length > 1) { window.history.back(); } else { window.location.href = '/'; }"
                        class="lg:hidden absolute top-[1.6rem] left-[1.6rem] w-[3.2rem] h-[3.2rem] rounded-full bg-white/80 backdrop-blur flex items-center justify-center">
                        <svg width="16" height="16" class="w-[1.6rem] h-[1.6rem]" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M10 19l-7-7m0 0l7-7m-7 7h18"/></svg>
                    </button>
                </div>

                <div class="relative flow-root bg-white -mx-[2.4rem] px-[2.4rem] -mt-[3.2rem] {{ $maker ? '' : 'pt-[3.2rem] lg:pt-0' }} rounded-t-[3.2rem] lg:mx-0 lg:px-4 lg:mt-0 lg:rounded-none lg:bg-transparent">
                    {{-- The organizer it belongs to, on the picture's edge, as a show run's maker. --}}
                    @if($maker)
                        @php($makerLink = $maker->status === 'p' ? $maker->publicPath() : null)
                        <{{ $makerLink ? 'a' : 'div' }} @if($makerLink) href="{{ $makerLink }}" aria-label="{{ $maker->name }}" @endif class="relative mx-auto -mt-[3.2rem] w-[6.4rem] h-[6.4rem] rounded-full border-4 border-white overflow-hidden bg-gray-200 shadow-custom-3 flex items-center justify-center {{ $makerLink ? 'hover:scale-105 transition-transform' : '' }}">
                            @if($maker->thumbImagePath)
                                <img src="{{ config('app.image_url') }}{{ $maker->thumbImagePath }}" alt="Logo of {{ $maker->name }}" class="w-full h-full object-cover">
                            @else
                                <span class="text-3xl font-bold text-gray-400">{{ Str::upper(Str::substr($maker->name, 0, 1)) }}</span>
                            @endif
                        </{{ $makerLink ? 'a' : 'div' }}>
                    @endif

                    <div class="text-center mt-[1.2rem]">
                        <h1 class="text-[2.6rem] font-semibold text-[#222222] leading-[3rem] tracking-[-0.052rem] break-words">{{ $collection->name }}</h1>

                        @if($maker)
                            <p class="text-[1.4rem] leading-[2rem] text-[#222222] mt-3">
                                Presented by
                                @if($maker->status === 'p')
                                    <a href="{{ $maker->publicPath() }}" class="font-semibold hover:underline">{{ $maker->name }}</a>
                                @else
                                    {{ $maker->name }}
                                @endif
                            </p>
                        @endif

                        @if($current && $current['dates'])
                            <p class="text-[1.4rem] leading-[2rem] text-[#222222] mt-3 font-medium" data-festival-dates>{{ $current['dates'] }}</p>
                        @endif

                        @if($intro)
                            {{-- The festival's core info, as its keeper wrote it (purified, like a curated blurb). --}}
                            <div class="mt-6 text-left text-[1.4rem] leading-[2rem] text-[#6c6c6c] break-words [&_p]:text-[1.4rem] [&_p]:leading-[2rem] [&_p]:text-[#6c6c6c] [&_p]:transform-none [&_p]:mb-4 [&_h3]:text-[1.6rem] [&_h3]:font-semibold [&_h3]:text-[#222222] [&_h3]:mb-2 [&_h4]:text-[1.4rem] [&_h4]:font-semibold [&_h4]:text-[#222222] [&_h4]:mb-2 [&_ul]:list-disc [&_ul]:pl-6 [&_ul]:mb-4 [&_ol]:list-decimal [&_ol]:pl-6 [&_ol]:mb-4 [&_a]:underline [&_a]:text-[#222222] [&_strong]:text-[#222222]" data-festival-intro>
                                {!! $intro !!}
                            </div>
                        @endif

                        <p class="text-[1.2rem] leading-[1.6rem] text-[#6c6c6c] mt-6">
                            <span data-show-count>{{ $page['show_count'] }}</span> {{ $page['show_count'] === 1 ? 'show' : 'shows' }}
                            @if($page['past']->isNotEmpty())
                                · {{ $page['past']->count() + 1 }} editions
                            @endif
                        </p>

                        @if($lists && $lists->count() > 1)
                            {{-- Straight to one list; the same address is its own link to share. --}}
                            <nav class="mt-6 flex flex-wrap justify-center gap-3" aria-label="Lists" data-list-links>
                                @foreach($lists as $list)
                                    <a href="#{{ $list['anchor'] }}" class="px-[1.6rem] py-[0.8rem] rounded-full border border-[#dddddd] text-[1.4rem] leading-[1.8rem] font-medium text-[#222222] hover:border-[#222222] break-words">{{ $list['name'] }} <span class="text-[#6a6a6a] font-normal">{{ $list['shows']->count() }}</span></a>
                                @endforeach
                            </nav>
                        @endif
                    </div>

                    @can('edit', $collection)
                        <div class="mt-8 text-center">
                            <a href="{{ $collection->editPath() }}" class="inline-flex items-center gap-3 px-[2rem] py-[1.2rem] rounded-full bg-[#f2f2f2] text-[#222222] text-[1.4rem] font-medium hover:bg-[#ebebeb] transition-colors">
                                <svg class="w-[1.8rem] h-[1.8rem]" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" /></svg>
                                Edit this {{ $noun }}
                            </a>
                        </div>
                    @endcan
                </div>
            </div>

            {{-- Right: this edition's shows, then past editions folded up. --}}
            <div id="shows" class="flex-1 min-w-0 mt-[3.2rem] lg:mt-0 lg:pt-16 lg:pb-16">
                @if($lists && $lists->isNotEmpty())
                    @foreach($lists as $list)
                        <section id="{{ $list['anchor'] }}" class="scroll-mt-[calc(var(--nav-bar-height,8rem)+2.4rem)] {{ $loop->first ? '' : 'mt-20' }}" data-list>
                            <h2 class="text-[2.2rem] leading-[2.6rem] font-semibold text-[#222222] mb-6 break-words">{{ $list['name'] }}</h2>
                            <div class="flex flex-col gap-4">
                                @foreach($list['shows'] as $run)
                                    @include('collections.partials.show-tile')
                                @endforeach
                            </div>
                        </section>
                    @endforeach
                @elseif(! $current || $current['shows']->isEmpty())
                    <div class="mb-16 rounded-[2.4rem] bg-[#f7f7f7] px-10 py-8">
                        <p class="text-[2.2rem] leading-[2.6rem] font-semibold text-[#222222] transform-none">No shows listed yet</p>
                        <p class="mt-2 text-[1.6rem] leading-[2rem] text-[#6a6a6a] transform-none">{{ $page['past']->isNotEmpty() ? 'This edition has no shows yet. Earlier editions are below.' : 'Shows appear here as they are added.' }}</p>
                    </div>
                @else
                    <section data-current-edition>
                        <h2 class="text-[2.2rem] leading-[2.6rem] font-semibold text-[#222222] mb-6">{{ $current['name'] }}@if($current['dates'])<span class="ml-3 text-[1.6rem] leading-[2rem] font-normal text-[#6a6a6a]">{{ $current['dates'] }}</span>@endif</h2>
                        <div class="flex flex-col gap-4">
                            @foreach($current['shows'] as $run)
                                @include('collections.partials.show-tile')
                            @endforeach
                        </div>
                    </section>
                @endif

                @if($page['past']->isNotEmpty())
                    <section class="mt-16" data-past-editions>
                        <h2 class="text-[2.2rem] leading-[2.6rem] font-semibold text-[#222222] mb-6">Past</h2>
                        <div class="flex flex-col gap-4">
                            @foreach($page['past'] as $edition)
                                {{-- Folded up, no script: the browser's own disclosure. Faded like past runs. --}}
                                <details class="group rounded-[2rem] border border-[#ebebeb] bg-white" data-past-edition>
                                    <summary class="flex items-center justify-between gap-4 cursor-pointer list-none px-[2rem] py-[1.6rem] [&::-webkit-details-marker]:hidden">
                                        <span class="min-w-0">
                                            <span class="block text-[1.8rem] leading-[2.2rem] font-semibold text-[#222222]">{{ $edition['name'] }}</span>
                                            <span class="block mt-1 text-[1.4rem] leading-[1.8rem] text-[#6a6a6a]">{{ implode(' · ', array_filter([$edition['dates'], $edition['shows']->count().' '.($edition['shows']->count() === 1 ? 'show' : 'shows')])) }}</span>
                                        </span>
                                        <svg class="w-[1.8rem] h-[1.8rem] flex-shrink-0 text-[#6a6a6a] transition-transform group-open:rotate-180" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
                                    </summary>
                                    <div class="px-[1.2rem] pb-[1.2rem] flex flex-col gap-4 [&>*]:opacity-70 [&>*:hover]:opacity-100 [&>*]:transition-opacity">
                                        @foreach($edition['shows'] as $run)
                                            @include('collections.partials.show-tile')
                                        @endforeach
                                    </div>
                                </details>
                            @endforeach
                        </div>
                    </section>
                @endif
            </div>
        </div>
    </div>
@endsection
