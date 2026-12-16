<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Box componibile (es. «Box Tisane Mista 200 pz»): il cliente sceglie quante scatole di ogni gusto mettere, fino al totale fissato.
 * - products.mix_boxes: scatole per box (vuoto = prodotto normale); mix_box_pieces: pezzi per scatola (solo per le etichette);
 *   mix_choices: id dei prodotti «scatola» selezionabili.
 * - order_items.mix / subscriptions.mixes: composizione scelta, salvata con l'ordine e con l'abbonamento.
 * - Descrizione delle righe di fattura e note di credito più lunga: contiene la composizione della box.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->unsignedSmallInteger('mix_boxes')->nullable();
            $t->unsignedSmallInteger('mix_box_pieces')->nullable();
            $t->json('mix_choices')->nullable();
        });
        Schema::table('order_items', function (Blueprint $t) {
            $t->json('mix')->nullable();
        });
        Schema::table('subscriptions', function (Blueprint $t) {
            $t->json('mixes')->nullable();
        });
        Schema::table('invoice_lines', function (Blueprint $t) {
            $t->text('description')->change();
        });
        Schema::table('credit_note_lines', function (Blueprint $t) {
            $t->text('description')->change();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->dropColumn(['mix_boxes', 'mix_box_pieces', 'mix_choices']);
        });
        Schema::table('order_items', function (Blueprint $t) {
            $t->dropColumn('mix');
        });
        Schema::table('subscriptions', function (Blueprint $t) {
            $t->dropColumn('mixes');
        });
    }
};
