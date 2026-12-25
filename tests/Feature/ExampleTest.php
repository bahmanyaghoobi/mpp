<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A basic test example.
     */
    public function test_the_application_returns_a_successful_response(): void
    {
        $this->actingAs(User::factory()->create());
        $response = $this->get('/');

        $response->assertStatus(200);
        $response->assertSee('Welcome to mpp');

        Livewire::test('pages::home')
            ->assertSee('Count: 0')
            ->call('increment')
            ->assertSee('Count: 1');
    }
}
