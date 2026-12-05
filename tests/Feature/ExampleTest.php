<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    /** Началната страница праща невлезлия към входа (05.12.2026). */
    public function test_the_start_page_sends_a_guest_to_the_login(): void
    {
        $this->get('/')->assertRedirect('/login');
    }
}
