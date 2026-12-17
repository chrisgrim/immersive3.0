@extends('layouts.master-container')

@section('nav')
    @if (Browser::isMobile())
    @else
        @include('nav.nav-full')
    @endif
@endsection

@push('after-laravel')
    <script>
        window.Laravel.page = { collection: {!! Js::from($pageCollection) !!} };
    </script>
@endpush

@section('content')
    <div>
        <vue-collection-edit :collection="pageData.collection" :user="user"></vue-collection-edit>
    </div>
@endsection

@section('footer')
@endsection
