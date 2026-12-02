<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Contest e bonus temporanei: la regola (contests) e i premi maturati dagli incaricati (contest_awards). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contests', function (Blueprint $t) {
            $t->id();
            $t->string('name', 120);
            $t->text('description')->nullable();
            $t->string('goal_type', 24);                       // rank | new_customers | revenue | new_team
            $t->string('scope', 12)->default('direct');        // direct | team (solo per il fatturato)
            $t->decimal('min_order', 15, 2)->nullable();       // nuovi clienti: minimo del primo ordine, IVA inclusa
            $t->string('tier_mode', 12)->default('highest');   // highest | cumulative
            $t->json('tiers');                                 // [{threshold, rank, amount, label}]
            $t->dateTime('starts_at');
            $t->dateTime('ends_at');
            $t->boolean('active')->default(false);
            $t->text('notes')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->index('active');
            $t->index(['starts_at', 'ends_at']);
        });

        Schema::create('contest_awards', function (Blueprint $t) {
            $t->id();
            $t->foreignId('contest_id')->constrained('contests')->cascadeOnDelete();
            $t->foreignId('consultant_id')->constrained('consultants');
            $t->string('tier_key', 40);                        // soglia (es. «10») o codice qualifica (es. «CRYSTAL»)
            $t->string('tier_label', 120)->nullable();
            $t->decimal('reached_value', 15, 2)->default(0);
            $t->decimal('amount', 15, 2);
            $t->string('status', 12)->default('calculated');   // calculated | confirmed | paid | cancelled
            $t->json('explanation')->nullable();
            $t->dateTime('calculated_at')->nullable();
            $t->dateTime('confirmed_at')->nullable();
            $t->unsignedBigInteger('confirmed_by')->nullable();
            $t->dateTime('paid_at')->nullable();
            $t->dateTime('wallet_credited_at')->nullable();
            $t->string('payment_reference', 120)->nullable();
            $t->string('note', 200)->nullable();
            $t->timestamps();
            $t->unique(['contest_id', 'consultant_id', 'tier_key'], 'contest_awards_unique');
            $t->index(['consultant_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contest_awards');
        Schema::dropIfExists('contests');
    }
};
