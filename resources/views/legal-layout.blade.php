<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="@yield('description')">
    <title>@yield('title') | LUMA</title>
    <link rel="icon" href="/favicon.ico" sizes="any">
    @vite('resources/css/app.css')
</head>
<body class="min-h-screen bg-paper text-ink">
    <a href="#main" class="sr-only focus:not-sr-only focus:absolute focus:left-4 focus:top-4 focus:z-50 focus:rounded-lg focus:bg-acid focus:px-4 focus:py-2">Skip to content</a>
    <header class="border-b border-black/10 bg-paper">
        <div class="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-4 px-5 py-5 sm:px-8">
            <a href="{{ route('home') }}" class="inline-flex items-center gap-3 font-bold tracking-[0.18em]" aria-label="LUMA home"><img src="/logo-mark.png" alt="" class="size-10 object-contain">LUMA</a>
            <nav aria-label="Public navigation" class="flex flex-wrap gap-x-5 gap-y-2 text-sm font-semibold text-stone-700">
                <a href="{{ route('home') }}" class="hover:text-moss">Home</a>
                <a href="{{ route('privacy') }}" class="hover:text-moss">Privacy</a>
                <a href="{{ route('terms') }}" class="hover:text-moss">Terms</a>
                <a href="{{ route('support') }}" class="hover:text-moss">Support</a>
            </nav>
        </div>
    </header>
    <main id="main" class="mx-auto max-w-4xl px-5 py-12 sm:px-8 sm:py-16">
        <p class="text-xs font-bold uppercase tracking-[0.22em] text-moss">LUMA information</p>
        <h1 class="mt-3 text-4xl font-semibold tracking-tight sm:text-5xl">@yield('heading')</h1>
        <p class="mt-4 text-sm text-stone-600">Last reviewed: December 4, 2026 · Pending operator approval before production publication</p>
        <div class="mt-10 space-y-8 text-base leading-7 text-stone-700 [&_h2]:mb-3 [&_h2]:text-2xl [&_h2]:font-semibold [&_h2]:text-ink [&_li]:ml-6 [&_li]:list-disc [&_ul]:space-y-2 [&_a]:font-semibold [&_a]:text-moss [&_a]:underline [&_a]:underline-offset-2">
            @yield('content')
        </div>
    </main>
    <footer class="border-t border-white/10 bg-ink text-white">
        <div class="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-5 px-5 py-8 text-sm sm:px-8">
            <span class="font-bold tracking-[0.18em]">LUMA</span>
            <nav aria-label="Footer navigation" class="flex flex-wrap gap-x-5 gap-y-2 text-stone-300">
                <a href="{{ route('privacy') }}" class="hover:text-acid">Privacy Policy</a>
                <a href="{{ route('terms') }}" class="hover:text-acid">Terms of Service</a>
                <a href="{{ route('account-deletion') }}" class="hover:text-acid">Account Deletion</a>
                <a href="{{ route('support') }}" class="hover:text-acid">Support</a>
            </nav>
        </div>
    </footer>
</body>
</html>
