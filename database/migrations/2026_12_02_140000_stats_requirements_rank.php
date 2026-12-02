<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Statistiche del periodo: qualifica per requisiti veri (senza protezioni), usata dai contest sulla qualifica. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('consultant_period_stats', function (Blueprint $t) {
            $t->string('requirements_rank', 40)->nullable()->after('effective_rank');
        });
    }

    public function down(): void
    {
        Schema::table('consultant_period_stats', fn (Blueprint $t) => $t->dropColumn('requirements_rank'));
    }
};
