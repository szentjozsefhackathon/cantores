<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Words may be set as a picture: a quotation, over or beside a photograph.
     *
     * `quote` is how it is set, and a row that has one is a quote picture — its
     * words stay in `text`, as every row of words keeps them. `quote_image` is
     * where the picture lies on the private disk, and null where the words stand
     * alone.
     */
    public function up(): void
    {
        foreach (['booklet_scores', 'projection_slides'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->json('quote')->nullable()->after('text_format');
                $table->string('quote_image')->nullable()->after('quote');
            });
        }
    }

    public function down(): void
    {
        foreach (['booklet_scores', 'projection_slides'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->dropColumn(['quote', 'quote_image']);
            });
        }
    }
};
