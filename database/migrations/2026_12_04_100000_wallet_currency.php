<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tasca a due valute: euro («eur») e KMoney («ky», 1 KY = 1 €), con saldi separati.
 * Le righe esistenti restano in euro. Un movimento di prelievo per richiesta e per tipo: l'indice unico impedisce di scalare due volte lo stesso pagamento.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wallet_transactions', function (Blueprint $t) {
            $t->string('currency', 3)->default('eur')->after('amount');
            $t->index(['consultant_id', 'currency', 'id'], 'wallet_tx_consultant_currency_idx');
            $t->unique(['withdrawal_request_id', 'type'], 'wallet_tx_request_type_unique');
        });
        Schema::table('withdrawal_requests', function (Blueprint $t) {
            $t->string('currency', 3)->default('eur')->after('consultant_id');
            $t->string('payment_reference', 150)->nullable();   // prelievi in KY: riferimento dell'accredito fatto a mano in KMoney
            $t->string('paid_by')->nullable();
            $t->index(['consultant_id', 'currency', 'status'], 'withdrawal_consultant_currency_status_idx');
        });
    }

    public function down(): void
    {
        Schema::table('withdrawal_requests', function (Blueprint $t) {
            $t->dropIndex('withdrawal_consultant_currency_status_idx');
            $t->dropColumn(['currency', 'payment_reference', 'paid_by']);
        });
        Schema::table('wallet_transactions', function (Blueprint $t) {
            $t->dropUnique('wallet_tx_request_type_unique');
            $t->dropIndex('wallet_tx_consultant_currency_idx');
            $t->dropColumn('currency');
        });
    }
};
