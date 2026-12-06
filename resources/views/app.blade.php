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
                    <section class="mt-10 max-w-2xl">
                        <h2 class="text-2xl font-semibold">YouTube and Google data</h2>
                        <p class="mt-3 leading-7">When you connect a YouTube channel, LUMA uses Google OAuth to identify the channel you own and retrieve an available caption for a video from that channel. The connection is optional and is not used to sign you in to LUMA.</p>
                        <p class="mt-3 leading-7">LUMA uses Google API data only to provide the caption feature you request. We do not sell Google data or use it for advertising. You can disconnect YouTube in Account settings or revoke LUMA from your Google account permissions.</p>
                    </section>
                </main>
            @endif
        </div>
        @if (request()->routeIs('home'))
            <footer class="bg-ink text-stone-400">
                <div class="mx-auto flex max-w-7xl flex-col gap-5 px-5 py-10 sm:px-8 lg:px-10">
                    <a href="{{ route('home') }}" class="group inline-flex items-center gap-3" aria-label="LUMA home">
                        <span class="grid size-11 place-items-center rounded-xl bg-paper"><img src="/logo-mark.png" alt="" class="size-10 object-contain"></span>
                        <span class="text-lg font-bold tracking-[0.18em] text-white">LUMA</span>
                    </a>
                    <p class="text-xs">LUMA is a study companion. Verify AI-generated material with Scripture and trusted sources.</p>
                    <nav aria-label="Footer navigation" class="flex flex-wrap gap-x-6 gap-y-2 text-sm">
                        <a href="{{ route('privacy') }}" class="hover:text-acid">Privacy Policy</a>
                        <a href="{{ route('terms') }}" class="hover:text-acid">Terms of Service</a>
                        <a href="{{ route('support') }}" class="hover:text-acid">Contact Support</a>
                        <a href="{{ route('account-deletion') }}" class="hover:text-acid">Account Deletion</a>
                    </nav>
                </div>
            </footer>
        @endif
    </body>
</html>
