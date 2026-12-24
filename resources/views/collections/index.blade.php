@extends('layouts.master-container')

@section('nav')
    @if (Browser::isMobile())
        <vue-nav-bar-mobile :user="user"></vue-nav-bar-mobile>
    @else
        @include('nav.nav-limited')
    @endif
@endsection

@push('after-laravel')
    <script>
        {{-- @json escapes < > & ' " so a festival's name cannot end this script. --}}
        window.Laravel.page = { festivals: @json(collect($festivals->items())->values()) };
    </script>
@endpush

@section('content')
    {{-- Your festivals, or an admin's collections ($kind): the Venues page's layout (festivals-list.vue). --}}
    @php($isCollections = $kind === \App\Models\EventCollection::KIND_COLLECTION)
    <div class="flex justify-center md:justify-end">
        <div id="festivals" class="px-8 md:px-16 2xl-air:px-32 transition-[padding] duration-200 w-full max-w-screen-5xl mt-8 md:mt-20 pb-40">
            <div class="flex items-center justify-between gap-6 mb-12">
                <h2 class="text-4xl md:text-5xl font-semibold text-[#222222]">{{ $heading }}</h2>
                @if($canCreate)
                    <a href="{{ $createUrl }}" class="inline-flex items-center gap-2 h-[4.4rem] px-[1.8rem] rounded-full bg-[#222222] text-white text-[1.4rem] font-semibold hover:bg-black" data-add-festival>
                        <svg width="18" height="18" class="w-[1.8rem] h-[1.8rem]" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.2"><path stroke-linecap="round" d="M12 5v14M5 12h14"/></svg>
                        Add a {{ $kind }}
                    </a>
                @endif
            </div>
            @if(request()->boolean('added'))
                {{-- Just added by an invited team: it waits for a moderator before the page opens.
                     A fixed message: nothing from the address bar is shown. --}}
                <p class="mb-10 px-6 py-4 rounded-[1.2rem] bg-[#f7f7f7] text-[1.5rem] text-[#222222] transform-none">Your festival was sent for review. Its page opens to visitors once a moderator approves it and a published show is in it.</p>
            @endif

            @if($festivals->isEmpty())
                <p class="text-xl text-neutral-500 transform-none">{{ $canCreate ? 'No '.$kind.'s yet. Add one to get started.' : 'No festivals yet. Festival pages are by invitation: ask Everything Immersive to turn them on for your organization.' }}</p>
            @else
                <vue-festivals-list :festivals="pageData.festivals" heading="{{ $isCollections ? 'Collections' : 'Festivals' }}"></vue-festivals-list>
                @if($festivals->hasPages())
                    @include('projects.partials.pager', ['paginator' => $festivals, 'label' => $isCollections ? 'Collection pages' : 'Festival pages'])
                @endif
            @endif
        </div>
    </div>
@endsection

@section('footer')
@endsection
