<?php namespace Niainteractive\PenCatalog\Updates;

use Db;
use Schema;
use Winter\Storm\Database\Updates\Migration;

/**
 * Models sort as text by default, so "1841" lands before "231" and "M1000"
 * before "M200". This adds a natural-sort key — digit runs zero-padded to a
 * fixed width — so the catalogue reads the way a person reads the numbers.
 * The value is maintained by Item::beforeSave(); this migration fills it for
 * everything already in the table.
 */
class AddModelSortKey extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('niainteractive_pencatalog_items')) {
            return;
        }

        if (!Schema::hasColumn('niainteractive_pencatalog_items', 'model_sort')) {
            Schema::table('niainteractive_pencatalog_items', function ($table) {
                $table->string('model_sort', 220)->nullable()->after('model');
                $table->index('model_sort', 'niainteractive_pencatalog_items_model_sort_index');
            });
        }

        $this->backfill();
    }

    /**
     * Write the key for every existing row. Goes through the query builder, not
     * the model, so no events or validation fire on a migration.
     */
    protected function backfill()
    {
        $key = '\Niainteractive\PenCatalog\Models\Item';

        Db::table('niainteractive_pencatalog_items')
            ->select('id', 'model')
            ->orderBy('id')
            ->chunk(200, function ($rows) use ($key) {
                foreach ($rows as $row) {
                    Db::table('niainteractive_pencatalog_items')
                        ->where('id', $row->id)
                        ->update(['model_sort' => $key::naturalSortKey($row->model)]);
                }
            });
    }

    public function down()
    {
        if (!Schema::hasTable('niainteractive_pencatalog_items')) {
            return;
        }

        if (Schema::hasColumn('niainteractive_pencatalog_items', 'model_sort')) {
            Schema::table('niainteractive_pencatalog_items', function ($table) {
                $table->dropIndex('niainteractive_pencatalog_items_model_sort_index');
                $table->dropColumn('model_sort');
            });
        }
    }
}
