<x-auth.layout title="Welcome back" subtitle="Sign in to continue to your account.">
    <form method="POST" action="{{ route('login') }}" class="space-y-5">
        @csrf
        <div>
            <label for="email" class="auth-label">Email address</label>
            <input id="email" name="email" type="email" value="{{ old('email') }}" required autofocus autocomplete="username"
                class="auth-input" placeholder="you@example.com" @error('email') aria-invalid="true" aria-describedby="email-error" @enderror>
            @error('email') <p id="email-error" class="auth-error" role="alert">{{ $message }}</p> @enderror
        </div>
        <div>
            <div class="mb-2 flex items-center justify-between gap-4">
                <label for="password" class="text-sm font-medium text-slate-700">Password</label>
                <a href="{{ route('password.request') }}" class="auth-link text-sm">Forgot password?</a>
            </div>
            <input id="password" name="password" type="password" required autocomplete="current-password"
                class="auth-input" placeholder="Enter your password" @error('password') aria-invalid="true" aria-describedby="password-error" @enderror>
            @error('password') <p id="password-error" class="auth-error" role="alert">{{ $message }}</p> @enderror
        </div>
        <label class="flex items-center gap-3 text-sm text-slate-600">
            <input name="remember" type="checkbox" value="1" @checked(old('remember')) class="size-4 rounded border-slate-300 accent-indigo-600">
            Remember me
        </label>
        <button type="submit" class="auth-button">Sign in <span aria-hidden="true">&rarr;</span></button>
    </form>
    <p class="mt-7 text-center text-sm text-slate-500">New here? <a href="{{ route('register') }}" class="auth-link">Create an account</a></p>
</x-auth.layout>
