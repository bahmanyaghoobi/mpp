@props(['title', 'subtitle'])

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex, nofollow">
        <title>{{ $title }} | Secure access</title>
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="min-h-screen bg-[#f7f8fc] font-sans text-slate-950 antialiased">
        <main class="mx-auto grid min-h-screen max-w-[1600px] lg:grid-cols-[minmax(0,0.93fr)_minmax(0,1.07fr)]">
            <aside class="relative hidden overflow-hidden bg-[#101629] px-12 py-12 text-white lg:flex lg:flex-col lg:justify-between xl:px-16">
                <div aria-hidden="true" class="pointer-events-none absolute -left-32 top-1/4 h-96 w-96 rounded-full bg-indigo-500/25 blur-[100px]"></div>
                <div aria-hidden="true" class="pointer-events-none absolute -right-36 bottom-0 h-[32rem] w-[32rem] rounded-full bg-violet-500/25 blur-[100px]"></div>
                <div class="relative flex items-center gap-3 text-xs font-semibold tracking-[0.24em] text-slate-300 uppercase">
                    <span class="flex size-10 items-center justify-center rounded-xl border border-white/15 bg-white/10">
                        <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" class="size-5">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M7.5 10V7.5a4.5 4.5 0 0 1 9 0V10m-9 0h9m-9 0H6.75A1.75 1.75 0 0 0 5 11.75v5.5C5 18.22 5.78 19 6.75 19h10.5c.97 0 1.75-.78 1.75-1.75v-5.5c0-.97-.78-1.75-1.75-1.75h-.75M12 13.5v2"></path>
                        </svg>
                    </span>
                    Secure access
                </div>
                <div class="relative max-w-lg py-16">
                    <div aria-hidden="true" class="mb-10 flex size-16 items-center justify-center rounded-2xl border border-white/15 bg-white/5 shadow-2xl backdrop-blur-sm">
                        <span class="size-5 rotate-45 rounded-[5px] bg-gradient-to-br from-indigo-200 to-violet-400"></span>
                    </div>
                    <p class="mb-5 text-xs font-semibold tracking-[0.25em] text-indigo-200 uppercase">A little peace of mind</p>
                    <h2 class="max-w-md text-5xl leading-[1.13] font-semibold tracking-[-0.045em] xl:text-6xl">A secure space, just for you.</h2>
                    <p class="mt-6 max-w-sm text-base leading-7 text-slate-300">A simple, secure way to access your account.</p>
                </div>
                <p class="relative text-sm text-slate-400">Your privacy matters.</p>
            </aside>

            <section class="relative flex items-center justify-center overflow-hidden px-6 py-12 sm:px-10 lg:px-14">
                <div aria-hidden="true" class="pointer-events-none absolute -top-32 right-0 h-80 w-80 rounded-full bg-indigo-100/70 blur-3xl"></div>
                <div class="relative w-full max-w-[420px]">
                    <div class="mb-10 flex items-center gap-3 lg:hidden">
                        <span aria-hidden="true" class="flex size-10 items-center justify-center rounded-xl bg-slate-900">
                            <span class="size-3 rotate-45 rounded-[3px] bg-indigo-300"></span>
                        </span>
                        <span class="text-xs font-semibold tracking-[0.2em] text-slate-600 uppercase">Secure access</span>
                    </div>
                    <div class="mb-8">
                        <p class="mb-3 text-xs font-semibold tracking-[0.2em] text-indigo-600 uppercase">Your account</p>
                        <h1 class="text-3xl font-semibold tracking-tight text-slate-950 sm:text-4xl">{{ $title }}</h1>
                        <p class="mt-3 text-sm leading-6 text-slate-500">{{ $subtitle }}</p>
                    </div>
                    @if (session('status'))
                        <div role="status" class="mb-6 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm leading-6 text-emerald-800">
                            {{ session('status') === 'verification-link-sent' ? 'A new verification link has been sent to your email address.' : session('status') }}
                        </div>
                    @endif
                    {{ $slot }}
                    <p class="mt-10 border-t border-slate-200 pt-6 text-xs leading-5 text-slate-400">Protected by secure account access.</p>
                </div>
            </section>
        </main>
    </body>
</html>
