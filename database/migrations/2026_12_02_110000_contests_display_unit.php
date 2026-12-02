<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Contest: scelta dell'unità con cui mostrare i premi (euro o KMoney, 1 KY = 1 €). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contests', function (Blueprint $t) {
            $t->string('display_unit', 3)->default('eur')->after('tier_mode');
        });
    }

    public function down(): void
    {
        Schema::table('contests', fn (Blueprint $t) => $t->dropColumn('display_unit'));
    }
};
