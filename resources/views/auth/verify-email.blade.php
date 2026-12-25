<x-auth.layout title="Check your inbox" subtitle="We've sent you a verification link. Please verify your email address to continue.">
    <div class="rounded-2xl border border-indigo-100 bg-indigo-50/70 p-5 text-sm leading-6 text-slate-600">
        The link is on its way to <span class="font-semibold text-slate-900">{{ auth()->user()->email }}</span>. Check your spam folder if you don't see it.
    </div>
    <form method="POST" action="{{ route('verification.send') }}" class="mt-6">
        @csrf
        <button type="submit" class="auth-button">Resend verification link <span aria-hidden="true">&rarr;</span></button>
    </form>
    <form method="POST" action="{{ route('logout') }}" class="mt-6 text-center">
        @csrf
        <button type="submit" class="auth-link text-sm">Sign out</button>
    </form>
</x-auth.layout>
