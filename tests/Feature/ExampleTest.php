<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    public function test_neprijavljen_korisnik_ide_na_prijavu(): void
    {
        $response = $this->get('/');

        $response->assertRedirect('/login');
    }
}
