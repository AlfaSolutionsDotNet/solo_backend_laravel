<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // SQLite stores variable-length text without enforcing VARCHAR sizes.
        $driver = DB::getDriverName();
        if (!in_array($driver, ['mysql', 'pgsql'], true)) {
            return;
        }

        foreach (['posts' => ['desc', 'tags'], 'reels' => ['description', 'hashtags']] as $table => $columns) {
            foreach ($columns as $column) {
                $name = DB::getTablePrefix().$table;
                $definition = DB::table('information_schema.columns')
                    ->whereRaw($driver === 'mysql' ? 'table_schema = DATABASE()' : 'table_schema = current_schema()')
                    ->where('table_name', $name)
                    ->where('column_name', $column)
                    ->whereIn('data_type', ['varchar', 'character varying', 'tinytext'])
                    ->first(['is_nullable as nullable', 'character_set_name as charset', 'collation_name as collation']);
                if (!$definition) {
                    continue;
                }
                if ($driver === 'pgsql') {
                    DB::statement("ALTER TABLE \"$name\" ALTER COLUMN \"$column\" TYPE TEXT");
                } else {
                    $null = $definition->nullable === 'YES' ? 'NULL' : 'NOT NULL';
                    DB::statement("ALTER TABLE `$name` MODIFY `$column` TEXT CHARACTER SET {$definition->charset} COLLATE {$definition->collation} $null");
                }
            }
        }
    }

    public function down(): void
    {
        // Keep wider columns so rollback cannot truncate existing captions.
    }
};
