<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
	<head>
        <meta charset="utf-8">
        <meta http-equiv="x-ua-compatible" content="ie=edge">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        
        @yield('meta')
        @yield('styles')
        {{-- Early hints pushed by page partials: hero image preloads, preconnects. --}}
        @stack('head')
        
        {{-- Favicon and App Icons --}}
        <link rel="apple-touch-icon" sizes="180x180" href="/storage/website-files/favicons/apple-touch-icon.png">
        <link rel="icon" type="image/png" sizes="32x32" href="/storage/website-files/favicons/favicon-32x32.png">
        <link rel="icon" type="image/png" sizes="16x16" href="/storage/website-files/favicons/favicon-16x16.png">
        <link rel="manifest" href="/storage/website-files/favicons/site.webmanifest">
        <link rel="mask-icon" href="/storage/website-files/favicons/safari-pinned-tab.svg" color="#f7653b">
        <meta name="msapplication-TileColor" content="#da532c">
        <meta name="theme-color" content="#f7653b">

        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link
            rel="preload"
            href="https://fonts.googleapis.com/css?family=Montserrat:300,400,500,600&display=swap"
            as="style"
            onload="this.onload=null;this.rel='stylesheet'"
        />
        <noscript>
            <link
                href="https://fonts.googleapis.com/css?family=Montserrat:300,400,500,600&display=swap"
                rel="stylesheet"
                type="text/css"
            />
        </noscript>
        
        {{-- Google Analytics, only while ANALYTICS_ID is set. --}}
        @if (config('services.analytics.id'))
        <script async rel="preconnect" src="https://www.googletagmanager.com/gtag/js?id={{ config('services.analytics.id') }}"></script>
        <script>
          window.dataLayer = window.dataLayer || [];
          function gtag(){dataLayer.push(arguments);}
          gtag('js', new Date());
          gtag('config', '{{ config('services.analytics.id') }}', {
              'anonymize_ip': true
          });
        </script>
        @endif

        {{-- Umami (cookieless), only while UMAMI_WEBSITE_ID is set. --}}
        @if (config('services.umami.website_id'))
        <script defer src="{{ config('services.umami.script_url') }}" data-website-id="{{ config('services.umami.website_id') }}" data-domains="{{ config('services.umami.domains') }}"></script>
        @endif

        <script>
            window.Laravel = {
                user: {!! Auth::check() ? json_encode(Auth::user()->forClientSide()) : 'null' !!},
                isMobile: {!! Browser::isMobile() ? 'true' : 'false' !!},
                // Mirrors EnsureCanManageApiTokens' server-side gate — while
                // false the API Keys tab (and /settings/api-tokens) is
                // moderator/admin only; flipping the env var opens it to
                // everyone without a code change (see config/services.php).
                mcpPublic: {!! config('services.mcp.public') ? 'true' : 'false' !!},
                // Featured events (config/featured.php): what the admin's
                // arrow sets, and the range the event page's pop-up offers.
                featured: { maxRank: {{ \App\Actions\Admin\SetFeaturedRank::maxRank() }}, decayDays: {{ \App\Actions\Admin\SetFeaturedRank::decayDays() }} },
                // This page view's analytics id (RecordPageView), for the
                // time-on-page beacon (analyticsDuration) and the load ping
                // (analyticsPing); null when neither is measured, or on an
                // error page (no page view is recorded for it).
                @php
                    $analyticsViewId = isset($exception) ? null : request()->attributes->get(\App\Http\Middleware\RecordPageView::VIEW_ID);
                    $analyticsDuration = $analyticsViewId && \App\Support\Analytics\Analytics::captures('duration');
                    $analyticsPing = $analyticsViewId && \App\Support\Analytics\Analytics::pingsOn();
                @endphp
                analyticsView: {!! $analyticsDuration || $analyticsPing ? json_encode($analyticsViewId) : 'null' !!},
                analyticsDuration: {!! $analyticsDuration ? 'true' : 'false' !!},
                analyticsPing: {!! $analyticsPing ? 'true' : 'false' !!}
            };
        </script>
        {{-- Page payloads (window.Laravel.page = …): after the object above so
             they are not wiped by it, before the deferred module that mounts
             the app, and outside #app so the runtime compiler never sees them. --}}
        @stack('after-laravel')
        <style type="text/css">html{font-size:62.5%;font-family:'Montserrat',sans-serif;height:100%}body{font-size:1.6rem;line-height:2rem;font-family:'Montserrat',sans-serif;margin:0;height:100%;color:#000}</style>

        @vite(['resources/js/app.js'])
	</head>
	<body id="app">
        <header id="header">
            @yield('nav')
        </header>
		<main>
			@yield('content')
            @yield('content2')
		</main>
		<footer>
            @yield('footer')
        </footer>
        {{-- "Sign in faster next time?" once, right after an email code or
             social sign-in by someone with no passkey (PasskeyOffer). --}}
        @if (\App\Support\Passkeys\PasskeyOffer::take())
            <vue-passkey-offer></vue-passkey-offer>
        @endif
	</body>
</html>