<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LegalDocumentThemeTest extends TestCase
{
    public function test_legal_pages_use_the_app_theme_and_preserve_editor_markup(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        (require database_path('migrations/2026_11_26_000000_create_legal_documents_table.php'))->up();
        DB::statement('CREATE TABLE tbl_pages (privacy TEXT, termsofuse TEXT)');
        $html = '<strong style="color:black;background:white">Policy</strong>';
        DB::table('tbl_pages')->insert(['privacy' => $html, 'termsofuse' => $html]);
        DB::table('legal_documents')->insert([
            'slug' => 'child-safety-standards', 'published' => true, 'content' => $html,
        ]);

        foreach (['/privacyPolicy', '/termsOfUse', '/documents/child-safety-standards'] as $path) {
            foreach (['light', 'dark'] as $theme) {
                $this->get($path.'?theme='.$theme)->assertOk()
                    ->assertSee('<html data-theme="'.$theme.'"', false)
                    ->assertSee('color: inherit !important')
                    ->assertSee($html, false);
            }
            $this->get($path)->assertOk()->assertSee('prefers-color-scheme: dark');
        }
    }
}
