<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Contest «qualifica»: nuove qualifiche dal periodo in poi oppure mantenimento di una qualifica già acquisita per X mesi. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contests', function (Blueprint $t) {
            $t->string('rank_mode', 10)->default('new')->after('display_unit');
            $t->unsignedTinyInteger('hold_months')->default(0)->after('rank_mode');
            $t->string('hold_from', 10)->default('achieved')->after('hold_months');
            $t->boolean('include_granted')->default(false)->after('hold_from');
        });
    }

    public function down(): void
    {
        Schema::table('contests', fn (Blueprint $t) => $t->dropColumn(['rank_mode', 'hold_months', 'hold_from', 'include_granted']));
    }
};
