<?php namespace Niainteractive\PenCatalog\Updates;

use Schema;
use Winter\Storm\Database\Updates\Migration;

/**
 * The catalogue carries one rating per model, set by the catalogue's keepers.
 * A member's own opinion of the pen in their hand is a different fact: two
 * copies of the same model can suit their owners differently, and a pen the
 * catalogue rates 6 may be the best writer on someone's shelf. This adds
 * member_pens.member_rating (1-10, half points, like the catalogue rating) so
 * the personal score lives on the row that represents the physical pen.
 */
class AddMemberRating extends Migration
{
    protected $table = 'niainteractive_pencatalog_member_pens';

    public function up()
    {
        if (!Schema::hasTable($this->table)) {
            return;
        }

        if (!Schema::hasColumn($this->table, 'member_rating')) {
            Schema::table($this->table, function ($table) {
                $table->decimal('member_rating', 3, 1)->nullable()->after('notes');
            });
        }
    }

    public function down()
    {
        if (!Schema::hasTable($this->table)) {
            return;
        }

        if (Schema::hasColumn($this->table, 'member_rating')) {
            Schema::table($this->table, function ($table) {
                $table->dropColumn('member_rating');
            });
        }
    }
}
