<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A booklet may print the same score more than once.
     *
     * At vespers the antiphon is sung, then the psalm, then the antiphon again,
     * and the page has to say so. The index took the second one for a mistake;
     * a projection has never had one like it.
     */
    public function up(): void
    {
        DB::statement('drop index if exists booklet_scores_booklet_id_score_id_file_id_unique');
    }

    /**
     * Fails where a booklet already repeats a score, rather than deleting rows
     * to make the index fit.
     */
    public function down(): void
    {
        DB::statement('create unique index booklet_scores_booklet_id_score_id_file_id_unique
            on booklet_scores (booklet_id, score_id, coalesce(score_file_id, 0))');
    }
};
