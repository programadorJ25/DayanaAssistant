<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     */
    public function test_the_application_returns_a_successful_response(): void
    {
        // La vista de bienvenida usa @vite; en pruebas no hay assets.
        $this->withoutVite();

        $response = $this->get('/');

        $response->assertStatus(200);
    }
}
