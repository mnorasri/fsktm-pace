<!DOCTYPE html>
<html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex, nofollow">
        <title>Sorry! FSKTM PACE Under Maintenance.</title>
        @fonts
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="min-h-screen bg-slate-100 font-sans text-slate-800 antialiased">
        <main class="flex min-h-screen items-center justify-center px-6 py-12">
            <section class="w-full max-w-lg rounded-3xl border border-slate-200 bg-white p-8 text-center shadow-xl shadow-slate-900/5 sm:p-12" aria-labelledby="maintenance-title">
                <img src="{{ asset('images/uthm-logo.png') }}" alt="Universiti Tun Hussein Onn Malaysia" class="mx-auto h-14 w-auto">
                <p class="mt-5 text-sm font-semibold tracking-wide text-slate-500">{{ config('app.name') }}</p>
                <div class="mx-auto mt-8 grid size-20 place-items-center rounded-2xl bg-amber-50 text-amber-600">
                    <x-icon name="cog" class="size-10" />
                </div>
                <h1 id="maintenance-title" class="mt-6 text-3xl font-bold tracking-tight text-slate-900">Sorry! FSKTM PACE Under Maintenance.</h1>
                <p class="mt-3 text-lg text-slate-600">We will be back online shortly.</p>
                <p class="mt-3 text-sm leading-relaxed text-slate-500">We are making improvements to the system. Thank you for your patience. Please check back soon.</p>
                <a href="{{ route('home') }}" class="btn-primary mt-8 inline-flex">Check availability</a>
                <div class="mt-8 border-t border-slate-100 pt-5 text-xs text-slate-500">
                    @auth
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <button class="font-semibold text-brand-700 underline">Sign out</button>
                        </form>
                    @else
                        <a href="{{ route('admin.login') }}" class="font-semibold text-brand-700 underline">System Admin sign in</a>
                    @endauth
                </div>
            </section>
        </main>
    </body>
</html>
