{{--
    The visitor-facing shell for the public health check (ADR-020).

    A SEPARATE SHELL from components.layouts.external, although they share a
    brand, because they say different things. The external shell tells a
    participant their link was sent to them and expires; this address was
    scanned off a banner by a stranger, was sent to nobody and never expires,
    and telling them otherwise would be false.

    Like that shell: no sidebar, no navigation, no sign-in, no authenticated
    user, and no link anywhere into the application. There is nothing here for
    a visitor to click that would offer them a doorway.

    Unlike that shell: NOT noindex. This page is meant to be found - it is the
    public face of a lead-generation instrument - so it is the one page in the
    application a search engine is welcome to.

    `hc` ON <html> IS WHAT MAKES THIS PAGE LIGHT. It is the opt-in for the
    scoped block in app.css; no other layout sets it, so the CRM is untouched
    by anything that happens here. Removing the class does not break the page,
    it just returns it to the CRM's black.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full hc">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    {{-- The masthead is the black band at the top, so that is what the phone
         chrome should match. --}}
    <meta name="theme-color" content="#0b0b0c">
    <title>{{ $title ?? 'Business Health Check' }} — {{ config('app.name') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="h-full bg-canvas text-ink antialiased">
    <div class="flex min-h-full flex-col">
        {{-- COMPACT, AND THE TITLE APPEARS ONCE. The assessment is named in
             the hero below; repeating it here cost a phone two lines of a
             small screen to say the same thing twice. The mark is the
             existing wordmark in the brand gold - no logo artwork is
             invented. --}}
        <header class="hc-masthead border-b border-black/10 bg-sidebar">
            <div class="mx-auto flex w-full max-w-2xl items-center gap-2.5 px-4 py-3 sm:px-6">
                <span aria-hidden="true" class="inline-block h-4 w-1 rounded-full bg-gold"></span>
                <span class="text-sm font-semibold tracking-tight text-gold">{{ config('app.name') }}</span>
            </div>
        </header>

        <main class="mx-auto w-full min-w-0 max-w-2xl flex-1 px-4 pb-0 pt-5 sm:px-6">
            {{ $slot }}
        </main>

        <footer class="mt-auto border-t border-line">
            <div class="mx-auto w-full max-w-2xl px-4 py-5 text-xs leading-relaxed text-ink-3 sm:px-6">
                Your answers are a self-assessment of your own business. They are reviewed by
                {{ config('app.name') }} and are not shared with anyone else.
            </div>
        </footer>
    </div>
</body>
</html>
