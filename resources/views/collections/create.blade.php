@extends('layouts.master-container')

{{-- Add a festival: one step, full screen, like adding a venue. --}}
@section('nav')
@endsection

@push('after-laravel')
    <script>
        window.Laravel.page = { festival: {!! Js::from($pageFestival) !!} };
    </script>
@endpush

@section('content')
    <vue-festival-create :setup="pageData.festival"></vue-festival-create>
@endsection

@section('footer')
@endsection
