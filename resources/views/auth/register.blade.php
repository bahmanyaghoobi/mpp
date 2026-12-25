<x-auth.layout title="Create an account" subtitle="A few details and you're on your way.">
    <form method="POST" action="{{ route('register') }}" class="space-y-4">
        @csrf
        <div>
            <label for="name" class="auth-label">Full name</label>
            <input id="name" name="name" type="text" value="{{ old('name') }}" required autofocus autocomplete="name"
                class="auth-input" placeholder="Your name" @error('name') aria-invalid="true" aria-describedby="name-error" @enderror>
            @error('name') <p id="name-error" class="auth-error" role="alert">{{ $message }}</p> @enderror
        </div>
        <div>
            <label for="email" class="auth-label">Email address</label>
            <input id="email" name="email" type="email" value="{{ old('email') }}" required autocomplete="email"
                class="auth-input" placeholder="you@example.com" @error('email') aria-invalid="true" aria-describedby="email-error" @enderror>
            @error('email') <p id="email-error" class="auth-error" role="alert">{{ $message }}</p> @enderror
        </div>
        <div>
            <label for="password" class="auth-label">Password</label>
            <input id="password" name="password" type="password" required autocomplete="new-password"
                class="auth-input" placeholder="Create a password" aria-describedby="password-hint{{ $errors->has('password') ? ' password-error' : '' }}" @error('password') aria-invalid="true" @enderror>
            <p id="password-hint" class="mt-2 text-xs leading-5 text-slate-500">At least 8 characters.</p>
            @error('password') <p id="password-error" class="auth-error" role="alert">{{ $message }}</p> @enderror
        </div>
        <div>
            <label for="password_confirmation" class="auth-label">Confirm password</label>
            <input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password"
                class="auth-input" placeholder="Repeat your password">
        </div>
        <button type="submit" class="auth-button">Create account <span aria-hidden="true">&rarr;</span></button>
    </form>
    <p class="mt-7 text-center text-sm text-slate-500">Already have an account? <a href="{{ route('login') }}" class="auth-link">Sign in</a></p>
</x-auth.layout>
