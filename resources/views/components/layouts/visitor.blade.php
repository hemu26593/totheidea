{{--
    The visitor-facing shell for the public health check (ADR-020).

    A SEPARATE SHELL from components.layouts.external, although they look
    alike, because they say different things. The external shell tells a
    participant their link was sent to them and expires; this address was
    scanned off a banner by a stranger, was sent to nobody and never expires,
    and telling them otherwise would be false.

    Like that shell: no sidebar, no navigation, no sign-in, no authenticated
    user, and no link anywhere into the application. There is nothing here for
    a visitor to click that would offer them a doorway.

    Unlike that shell: NOT noindex. This page is meant to be found - it is the
    public face of a lead-generation instrument - so it is the one page in the
    application a search engine is welcome to.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#0b0b0c">
    <title>{{ $title ?? 'Business Health Check' }} — {{ config('app.name') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="h-full bg-canvas text-ink antialiased">
    <div class="flex min-h-full flex-col">
        <header class="border-b border-line bg-sidebar">
            <div class="mx-auto w-full max-w-3xl px-4 py-4 sm:px-6">
                <p class="text-sm font-semibold tracking-tight text-gold">{{ config('app.name') }}</p>
                <p class="mt-0.5 text-[11px] uppercase tracking-[0.18em] text-ink-3">Manufacturing Business Health Check 360&deg;</p>
            </div>
        </header>

        <main class="mx-auto w-full min-w-0 max-w-3xl flex-1 px-4 py-6 sm:px-6">
            {{ $slot }}
        </main>

        <footer class="border-t border-line bg-sidebar">
            <div class="mx-auto w-full max-w-3xl px-4 py-4 text-xs text-ink-3 sm:px-6">
                Your answers are a self-assessment of your own business. They are reviewed by
                {{ config('app.name') }} and are not shared with anyone else.
            </div>
        </footer>
    </div>
</body>
</html>
