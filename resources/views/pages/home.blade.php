<?php

use Livewire\Component;

new class extends Component
{
    public int $count = 0;

    /**
     * Increment the example counter.
     *
     * @return void
     */
    public function increment(): void
    {
        $this->count++;
    }
};
?>

<main class="relative flex min-h-screen items-center justify-center bg-slate-50 p-6 font-sans text-slate-900">
    <div class="absolute top-6 right-6 flex items-center gap-4">
        <span class="text-sm text-slate-600">{{ auth()->user()->name }}</span>
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-100">Sign out</button>
        </form>
    </div>
    <div class="w-full max-w-lg rounded-xl bg-white p-8 shadow-sm">
        <h1 class="text-3xl font-semibold">Welcome to mpp</h1>
        <p class="mt-3 text-slate-600">Your Laravel application is ready with Livewire 4.</p>
        <div class="mt-6 flex items-center gap-4">
            <button type="button" wire:click="increment" class="rounded-lg bg-slate-900 px-4 py-2 text-white">
                Click me
            </button>
            <span>Count: {{ $count }}</span>
        </div>
    </div>
</main>