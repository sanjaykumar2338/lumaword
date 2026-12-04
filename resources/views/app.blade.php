<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="description" content="LUMA is a Christian study app for devotionals, sermon-based study, reading plans, and biblical context. Join the free beta.">
        <link rel="icon" href="/favicon.ico" sizes="any">
        <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png">
        <link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png">
        <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png">
        <title>LUMA | Christian Sermon and Bible Study</title>
        @fonts
        @viteReactRefresh
        @vite('resources/js/app.tsx')
    </head>
    <body>
        <div id="app">
            @if (request()->routeIs('home'))
                <main class="mx-auto max-w-5xl px-5 py-12">
                    <a href="{{ route('home') }}" class="inline-flex items-center gap-3 text-xl font-bold tracking-[0.18em]"><img src="/logo-mark.png" alt="" width="40" height="40">LUMA</a>
                    <h1 class="mt-10 text-4xl font-semibold">A Christian study companion</h1>
                    <p class="mt-4 max-w-2xl">Explore Sermon Study, Sermon Companion, Bible Study, personal devotionals, reading plans, and AI assisted Scripture study. Process authorized audio, handwritten notes, and captions from a YouTube channel you own.</p>
                    <nav aria-label="Public navigation" class="mt-8 flex flex-wrap gap-5"><a href="{{ route('privacy') }}">Privacy Policy</a><a href="{{ route('terms') }}">Terms of Service</a><a href="{{ route('account-deletion') }}">Account Deletion</a><a href="{{ route('support') }}">Support</a></nav>
                </main>
            @endif
        </div>
    </body>
</html>
