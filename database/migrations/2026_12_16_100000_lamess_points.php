<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Lamèss Point (locali dove si acquista sul posto, mostrati sulla mappa pubblica) e richieste «Diventa Lamèss Point». */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lamess_points', function (Blueprint $t): void {
            $t->id();
            $t->string('name', 150);
            $t->text('description')->nullable();
            $t->string('address', 190);
            $t->string('postcode', 20)->nullable();
            $t->string('city', 100);
            $t->string('province', 60)->nullable();
            $t->string('country', 2)->default('IT');
            $t->decimal('latitude', 10, 7)->nullable();
            $t->decimal('longitude', 10, 7)->nullable();
            $t->string('phone', 40)->nullable();
            $t->string('email', 190)->nullable();
            $t->string('website', 255)->nullable();
            $t->string('instagram', 255)->nullable();
            $t->string('facebook', 255)->nullable();
            $t->text('opening_hours')->nullable();
            $t->string('photo_path', 255)->nullable();
            $t->foreignId('consultant_id')->nullable()->constrained('consultants')->nullOnDelete();
            $t->boolean('active')->default(false)->index();
            $t->integer('sort_order')->default(0);
            $t->text('notes')->nullable();
            $t->timestamps();
            $t->index(['country', 'city']);
        });

        Schema::create('lamess_point_requests', function (Blueprint $t): void {
            $t->id();
            $t->string('business_name', 150);
            $t->string('contact_name', 150);
            $t->string('email', 190)->index();
            $t->string('phone', 40);
            $t->string('city', 100);
            $t->string('country', 2)->default('IT');
            $t->text('message')->nullable();
            $t->timestamp('privacy_at');
            $t->string('status', 20)->default('pending')->index(); // pending | contacted | accepted | rejected
            $t->text('notes')->nullable();
            $t->foreignId('lamess_point_id')->nullable()->constrained('lamess_points')->nullOnDelete();
            $t->string('ip', 45)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lamess_point_requests');
        Schema::dropIfExists('lamess_points');
    }
};
