<x-auth.layout title="Confirm your password" subtitle="Please confirm your password to continue.">
    <form method="POST" action="{{ route('password.confirm') }}" class="space-y-5">
        @csrf
        <div>
            <label for="password" class="auth-label">Password</label>
            <input id="password" name="password" type="password" required autofocus autocomplete="current-password"
                class="auth-input" placeholder="Enter your password" @error('password') aria-invalid="true" aria-describedby="password-error" @enderror>
            @error('password') <p id="password-error" class="auth-error" role="alert">{{ $message }}</p> @enderror
        </div>
        <button type="submit" class="auth-button">Confirm password <span aria-hidden="true">&rarr;</span></button>
    </form>
</x-auth.layout>
