<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Contest sulla qualifica: premio provvisorio subito, pagabile solo dopo N mesi di qualifica mantenuta o incrementata. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contests', function (Blueprint $t) {
            $t->unsignedTinyInteger('payout_after_months')->default(0)->after('include_granted');
        });
        Schema::table('contest_awards', function (Blueprint $t) {
            $t->dateTime('matures_at')->nullable()->after('calculated_at');
            $t->dateTime('matured_at')->nullable()->after('matures_at');
        });
    }

    public function down(): void
    {
        Schema::table('contest_awards', fn (Blueprint $t) => $t->dropColumn(['matures_at', 'matured_at']));
        Schema::table('contests', fn (Blueprint $t) => $t->dropColumn('payout_after_months'));
    }
};
