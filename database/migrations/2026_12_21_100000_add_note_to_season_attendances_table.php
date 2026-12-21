<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A few words beside an answer: "later, from work", "only if the kids are well".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('season_attendances', function (Blueprint $table) {
            $table->string('note', 140)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('season_attendances', function (Blueprint $table) {
            $table->dropColumn('note');
        });
    }
};
