<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ChildSafetyDocumentTest extends TestCase
{
    public function test_settings_link_serves_published_html_from_the_admin_editor(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        (require database_path('migrations/2026_11_26_000000_create_legal_documents_table.php'))->up();

        $path = '/documents/child-safety-standards';
        $this->get($path)->assertNotFound();
        $this->withSession(['user_name' => 'viewer', 'user_type' => 2]);
        $this->post($path, ['content' => '<p>Unauthorized</p>'])->assertForbidden();
        $this->withSession(['user_name' => 'admin', 'user_type' => 1]);
        $this->get($path.'/edit')->assertOk()->assertSee('summernote-simple')->assertSee('name="content"', false);

        foreach (['<p>Standards</p>', '<p><strong>Updated standards</strong></p>'] as $html) {
            $this->post($path, ['content' => $html, 'published' => 1])->assertRedirect($path.'/edit');
            $this->get($path)->assertOk()->assertSee('Child Safety Standards')->assertSee($html, false);
            $this->get($path.'/edit')->assertOk()->assertSee($html);
        }
        $this->post($path, ['content' => $html])->assertRedirect($path.'/edit');
        $this->get($path)->assertNotFound();
    }
}
