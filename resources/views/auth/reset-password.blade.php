<x-auth.layout title="Choose a new password" subtitle="Create a new password for your account.">
    <form method="POST" action="{{ route('password.update') }}" class="space-y-4">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <div>
            <label for="email" class="auth-label">Email address</label>
            <input id="email" name="email" type="email" value="{{ old('email', $email) }}" required autofocus autocomplete="email"
                class="auth-input" placeholder="you@example.com" @error('email') aria-invalid="true" aria-describedby="email-error" @enderror>
            @error('email') <p id="email-error" class="auth-error" role="alert">{{ $message }}</p> @enderror
        </div>
        <div>
            <label for="password" class="auth-label">New password</label>
            <input id="password" name="password" type="password" required autocomplete="new-password"
                class="auth-input" placeholder="Create a password" aria-describedby="password-hint{{ $errors->has('password') ? ' password-error' : '' }}" @error('password') aria-invalid="true" @enderror>
            <p id="password-hint" class="mt-2 text-xs leading-5 text-slate-500">At least 8 characters.</p>
            @error('password') <p id="password-error" class="auth-error" role="alert">{{ $message }}</p> @enderror
        </div>
        <div>
            <label for="password_confirmation" class="auth-label">Confirm new password</label>
            <input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password"
                class="auth-input" placeholder="Repeat your password">
        </div>
        @error('token') <p class="auth-error" role="alert">{{ $message }}</p> @enderror
        <button type="submit" class="auth-button">Reset password <span aria-hidden="true">&rarr;</span></button>
    </form>
    <p class="mt-7 text-center text-sm text-slate-500"><a href="{{ route('login') }}" class="auth-link">&larr; Back to sign in</a></p>
</x-auth.layout>
