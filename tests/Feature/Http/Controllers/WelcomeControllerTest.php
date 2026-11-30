<?php

namespace Tests\Feature\Http\Controllers;

use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class WelcomeControllerTest extends TestCase
{
    public function test_brand_url_is_null_when_not_configured(): void
    {
        config(['app.brand_url' => null]);

        $this->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Welcome')
                ->where('brandUrl', null));
    }

    public function test_brand_url_is_shared_when_configured(): void
    {
        config(['app.brand_url' => 'https://example.com']);

        $this->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Welcome')
                ->where('brandUrl', 'https://example.com'));
    }
}
