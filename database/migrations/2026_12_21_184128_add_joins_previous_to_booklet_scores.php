<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a row belongs to the one printed above it.
 *
 * Words written to go with a score were set apart from it like a score of their
 * own: the same gap above, a page turn free to fall between them, a card of
 * their own on the shared link. A joined row stands right under the row above.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('booklet_scores', function (Blueprint $table) {
            $table->boolean('joins_previous')->default(false)->after('start_on_new_page');
        });
    }

    public function down(): void
    {
        Schema::table('booklet_scores', function (Blueprint $table) {
            $table->dropColumn('joins_previous');
        });
    }
};
