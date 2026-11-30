<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ErrorPagesTest extends TestCase
{
    public function test_unknown_url_renders_the_design_system_404(): void
    {
        $this->get('/does-not-exist')
            ->assertNotFound()
            ->assertSee('Page Not Found')
            ->assertSee('/relief-isolignes-fines.svg', false)
            ->assertSee('/relief-isolignes-accents.svg', false)
            ->assertSee('--rayon-carte', false);
    }

    #[DataProvider('codes')]
    public function test_every_error_view_renders_standalone(string $code, string $title): void
    {
        $html = view("errors.{$code}")->render();

        $this->assertStringContainsString($title, $html);
        $this->assertStringContainsString('class="carte encoche', $html);
        $this->assertStringNotContainsString('fonts.googleapis.com', $html);
    }

    public function test_error_page_still_renders_when_the_theme_stylesheets_are_missing(): void
    {
        $original = $this->app->basePath();
        $empty = sys_get_temp_dir().'/up-no-theme-'.uniqid();
        mkdir($empty);

        try {
            $this->app->setBasePath($empty);
            $html = view('errors.500')->render();
        } finally {
            $this->app->setBasePath($original);
            rmdir($empty);
        }

        $this->assertStringContainsString('Server Error', $html);
        $this->assertStringNotContainsString('--rayon-carte', $html);
    }

    public static function codes(): array
    {
        return [
            ['403', 'Access Denied'],
            ['404', 'Page Not Found'],
            ['419', 'Page Expired'],
            ['429', 'Slow Down'],
            ['500', 'Server Error'],
            ['503', 'Maintenance Mode'],
        ];
    }
}
