<?php

namespace Tests\Feature\Http;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

class PageManifestTest extends TestCase
{
    public function test_every_page_is_listed_in_the_vite_manifest(): void
    {
        $manifest = json_decode(File::get(public_path('build/manifest.json')), true);

        $missing = collect(File::allFiles(resource_path('js/Pages')))
            ->filter(fn ($file) => $file->getExtension() === 'vue')
            ->map(fn ($file) => 'resources/js/Pages/'.$file->getRelativePathname())
            ->reject(fn (string $page) => isset($manifest[$page]))
            ->values()
            ->all();

        // app.blade.php asks Vite for the current page: a missing entry is a 500.
        $this->assertSame([], $missing);
    }

    public function test_the_html_links_a_stylesheet_at_the_address_the_javascript_looks_for(): void
    {
        $html = $this->get('/login')->assertOk()->getContent();

        // The built code looks for link[href="/build/…"] before it loads a stylesheet.
        $this->assertMatchesRegularExpression('#<link rel="stylesheet" href="/build/assets/[^"]+\.css"#', $html);
        $this->assertStringNotContainsString(url('/build/'), $html);
    }
}
