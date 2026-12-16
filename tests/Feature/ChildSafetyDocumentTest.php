<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ChildSafetyDocumentTest extends TestCase
{
    public function test_settings_link_tracks_only_published_https_destinations(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        (require database_path('migrations/2026_11_26_000000_create_legal_documents_table.php'))->up();

        $path = '/documents/child-safety-standards';
        $this->get($path)->assertNotFound();
        $this->withSession(['user_name' => 'viewer', 'user_type' => 2]);
        $this->post($path, ['url' => 'https://example.org'])->assertForbidden();
        $this->withSession(['user_name' => 'admin', 'user_type' => 1]);
        $this->get($path.'/edit')->assertOk()->assertSee('Public HTTPS URL');
        $this->post($path, ['url' => 'http://example.org/safety', 'published' => 1])
            ->assertSessionHasErrors('url');
        $this->get($path)->assertNotFound();

        foreach (['https://example.org/safety', 'https://example.org/updated'] as $url) {
            $this->post($path, ['url' => $url, 'published' => 1])->assertRedirect($path.'/edit');
            $this->get($path)->assertRedirect($url);
        }
        $this->post($path, ['url' => $url])->assertRedirect($path.'/edit');
        $this->get($path)->assertNotFound();
    }
}
