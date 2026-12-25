<x-auth.layout title="Forgot password?" subtitle="Enter your email and we'll send you a link to reset your password.">
    <form method="POST" action="{{ route('password.email') }}" class="space-y-5">
        @csrf
        <div>
            <label for="email" class="auth-label">Email address</label>
            <input id="email" name="email" type="email" value="{{ old('email') }}" required autofocus autocomplete="email"
                class="auth-input" placeholder="you@example.com" @error('email') aria-invalid="true" aria-describedby="email-error" @enderror>
            @error('email') <p id="email-error" class="auth-error" role="alert">{{ $message }}</p> @enderror
        </div>
        <button type="submit" class="auth-button">Send reset link <span aria-hidden="true">&rarr;</span></button>
    </form>
    <p class="mt-7 text-center text-sm text-slate-500"><a href="{{ route('login') }}" class="auth-link">&larr; Back to sign in</a></p>
</x-auth.layout>
