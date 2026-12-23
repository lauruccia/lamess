<?php

declare(strict_types=1);

namespace App\Domain\Wallet;

use App\Domain\Access\Actor;
use App\Domain\Access\Impersonation;
use App\Domain\Access\Roles;
use App\Domain\Audit\AuditLog;
use App\Domain\Engine\Support\Num;
use App\Domain\Payouts\FiscalCalculator;
use App\Models\CompPlanVersion;
use App\Models\Consultant;
use App\Models\Payout;
use App\Models\Period;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\WithdrawalRequest;
use App\Notifications\WithdrawalRequestedAdmin;
use App\Notifications\WithdrawalStatusMail;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Prelievi dal wallet su richiesta (RF-086…087). Attivi solo se il piano in vigore ha la modalità di pagamento «su richiesta».
 *
 *  richiesto → approvato (nasce il pagamento «da pagare», con SEPA e CSV come gli altri) → pagato | respinto | annullato
 *
 * Soglia minima del piano (15 €), importo ≤ quota disponibile, commissione bonifico (2,50 €) e trattenute fiscali sono
 * calcolate alla richiesta e ricalcolate all'approvazione. Il pagamento va fatto entro 5 giorni lavorativi dalla richiesta.
 *
 * Due valute con saldi separati: «eur» (flusso sopra, con Pagamento SEPA) e «ky» (KMoney, 1 KY = 1 €): in KY non ci sono IBAN, trattenute né
 * commissioni; l'approvazione conferma la richiesta, l'admin accredita a mano in KMoney e preme «Segna come pagato» (`markPaid`).
 * Il movimento che scala il saldo si scrive una sola volta per richiesta: stato controllato con la richiesta bloccata e indice unico nel database.
 */
final class WithdrawalService
{
    public const BUSINESS_DAYS = 5;

    public function __construct(private readonly WalletService $wallet) {}

    /** Importo minimo di un prelievo in KY (impostazione «ky_min_withdrawal», default 15). */
    public static function kyMinimum(): BigDecimal
    {
        return Num::money(BigDecimal::of((string) config('lamess.ky_min_withdrawal', '15')));
    }

    /** True se il piano in vigore prevede i prelievi su richiesta. */
    public static function enabled(): bool
    {
        return CompPlanVersion::inForce()?->plan()->payoutMode === 'on_request';
    }

    /** Scadenza di pagamento: N giorni lavorativi (sabato e domenica esclusi) dalla richiesta. */
    public static function dueBy(CarbonImmutable $from, int $days = self::BUSINESS_DAYS): CarbonImmutable
    {
        $d = $from->setTimezone('Europe/Rome')->startOfDay();
        while ($days > 0) {
            $d = $d->addDay();
            if (! $d->isWeekend()) {
                $days--;
            }
        }

        return $d;
    }

    public function request(Consultant $c, BigDecimal|string $amount, string $currency = WalletTransaction::EUR): WithdrawalRequest
    {
        if (! in_array($currency, WalletTransaction::CURRENCIES, true)) {
            throw new WalletException('Valuta non valida.');
        }
        if (! self::enabled()) {
            throw new WalletException('I prelievi su richiesta non sono attivi: i compensi vengono pagati ogni mese in automatico.');
        }
        $amount = Num::money($amount);
        if (! $amount->isPositive()) {
            throw new WalletException('Indica un importo maggiore di zero.');
        }
        $ky = $currency === WalletTransaction::KY;

        // Controllo del saldo e creazione della richiesta nella stessa transazione, con il consulente bloccato:
        // due richieste simultanee non possono impegnare entrambe la stessa quota disponibile.
        $r = DB::transaction(function () use ($c, $amount, $currency, $ky): WithdrawalRequest {
            $c = Consultant::whereKey($c->id)->lockForUpdate()->firstOrFail();
            $sit = $this->wallet->situation($c, null, $currency);
            if ($sit['reasons'] !== []) {
                throw new WalletException('Non puoi prelevare: '.implode(', ', $sit['reasons']).'.');
            }
            $min = $ky ? self::kyMinimum() : CompPlanVersion::inForce()->plan()->minPayout;
            if ($amount->isLessThan($min)) {
                throw new WalletException($ky ? 'Il prelievo minimo è di '.WalletTransaction::format($min, $currency).'.' : "Il prelievo minimo è di {$min} €.");
            }
            if ($amount->isGreaterThan($sit['available'])) {
                throw new WalletException($ky ? 'Puoi prelevare al massimo '.WalletTransaction::format($sit['available'], $currency).'.' : "Puoi prelevare al massimo {$sit['available']} €.");
            }
            $f = $ky ? ['withholding' => '0.00', 'inps_worker' => '0.00', 'fee' => '0.00', 'net' => (string) $amount] : $this->fiscal($c, $amount);

            $r = WithdrawalRequest::create([
                'consultant_id' => $c->id, 'currency' => $currency, 'gross' => (string) $amount, 'withholding' => $f['withholding'], 'inps' => $f['inps_worker'], 'fee' => $f['fee'], 'net' => $f['net'],
                'iban' => $ky ? '' : (string) $c->iban, 'iban_holder' => $ky ? null : $c->iban_holder, 'bic' => $ky ? null : $c->bic, 'status' => WithdrawalRequest::REQUESTED, 'requested_at' => now(),
                'due_by' => self::dueBy(CarbonImmutable::now())->format('Y-m-d'),
            ]);
            $by = Impersonation::impersonator();
            AuditLog::record('withdrawal.requested', 'Prelievo di '.WalletTransaction::format($amount, $currency).($by === null ? " richiesto da {$c->code}" : " richiesto da {$by->email} per conto di {$c->code}"), $r, ['netto' => $f['net'], 'valuta' => $currency]);

            return $r;
        });
        $this->notifyRequested($r);

        return $r;
    }

    /** I prelievi del sistema precedente sono solo consultabili. */
    private function assertCurrent(WithdrawalRequest $r): void
    {
        if ($r->isHistorical()) {
            throw new WalletException('È un prelievo del sistema precedente alla Tasca: si può solo consultare.');
        }
    }

    /** L’incaricato ritira la richiesta finché non è approvata. */
    public function cancel(WithdrawalRequest $r): WithdrawalRequest
    {
        $this->assertCurrent($r);
        if ($r->status !== WithdrawalRequest::REQUESTED) {
            throw new WalletException('Solo una richiesta non ancora approvata si può annullare.');
        }
        $r->update(['status' => WithdrawalRequest::CANCELLED]);
        AuditLog::record('withdrawal.cancelled', "Prelievo annullato da {$r->consultant->code}", $r);

        return $r;
    }

    public function reject(WithdrawalRequest $r, string $reason): WithdrawalRequest
    {
        $this->assertCurrent($r);
        if (! in_array($r->status, [WithdrawalRequest::REQUESTED], true)) {
            throw new WalletException('Si respinge solo una richiesta in attesa.');
        }
        if (trim($reason) === '') {
            throw new WalletException('Il motivo è obbligatorio.');
        }
        $r->update(['status' => WithdrawalRequest::REJECTED, 'rejection_reason' => $reason, 'reviewed_by' => Actor::label()]);
        AuditLog::record('withdrawal.rejected', "Prelievo di {$r->consultant->code} respinto", $r, [], $reason);
        $this->notifyConsultant($r->refresh(), WithdrawalStatusMail::REJECTED);

        return $r;
    }

    /** Approva: ricalcola, ricontrolla il saldo e crea il pagamento «da pagare». */
    public function approve(WithdrawalRequest $r): WithdrawalRequest
    {
        $this->assertCurrent($r);
        if ($r->status !== WithdrawalRequest::REQUESTED) {
            throw new WalletException('Si approva solo una richiesta in attesa.');
        }
        if ($r->isKy()) {
            return $this->approveKy($r);
        }

        return DB::transaction(function () use ($r): WithdrawalRequest {
            $c = Consultant::whereKey($r->consultant_id)->lockForUpdate()->firstOrFail();
            if ($r->fresh()?->status !== WithdrawalRequest::REQUESTED) {
                throw new WalletException('Si approva solo una richiesta in attesa.');
            }
            $sit = $this->wallet->situation($c, $r->id);
            if ($sit['reasons'] !== []) {
                throw new WalletException('Non approvabile: '.implode(', ', $sit['reasons']).'.');
            }
            if (Num::of((string) $r->gross)->isGreaterThan($sit['available'])) {
                throw new WalletException("Il saldo disponibile ({$sit['available']} €) non copre più la richiesta.");
            }
            $period = Period::where('status', Period::CLOSED)->orderByDesc('code')->first()
                ?? throw new WalletException('Non c\'è nessun mese chiuso a cui collegare il pagamento.');
            $f = $this->fiscal($c, Num::of((string) $r->gross));
            if (Num::of($f['net'])->isLessThanOrEqualTo(0)) {
                throw new WalletException('Dopo trattenute e commissione non resta nulla da pagare.');
            }
            $payout = Payout::create([
                'consultant_id' => $c->id, 'period_id' => $period->id, 'amount' => $f['net'], 'gross_amount' => $r->gross, 'withholding_amount' => $f['withholding'],
                'inps_amount' => $f['inps_worker'], 'fee_amount' => $f['fee'], 'fiscal_year' => (int) CarbonImmutable::now('Europe/Rome')->format('Y'),
                'iban' => $r->iban, 'iban_holder' => $r->iban_holder, 'bic' => $r->bic, 'status' => Payout::TO_PAY, 'prepared_by' => Actor::label(),
            ]);
            $r->update([
                'status' => WithdrawalRequest::APPROVED, 'payout_id' => $payout->id, 'approved_at' => now(), 'reviewed_by' => Actor::label(),
                'withholding' => $f['withholding'], 'inps' => $f['inps_worker'], 'fee' => $f['fee'], 'net' => $f['net'],
            ]);
            AuditLog::record('withdrawal.approved', "Prelievo di {$r->gross} € di {$c->code} approvato (netto {$f['net']} €)", $r, ['pagamento' => $payout->id]);

            return $r;
        });
    }

    /** Prelievo in KY: ricontrolla il saldo con l'incaricato bloccato e conferma la richiesta (nessun Pagamento SEPA: si paga a mano in KMoney). */
    private function approveKy(WithdrawalRequest $r): WithdrawalRequest
    {
        return DB::transaction(function () use ($r): WithdrawalRequest {
            $c = Consultant::whereKey($r->consultant_id)->lockForUpdate()->firstOrFail();
            $fresh = WithdrawalRequest::whereKey($r->id)->lockForUpdate()->firstOrFail();
            if ($fresh->status !== WithdrawalRequest::REQUESTED) {
                throw new WalletException('Si approva solo una richiesta in attesa.');
            }
            $sit = $this->wallet->situation($c, $fresh->id, WalletTransaction::KY);
            if ($sit['reasons'] !== []) {
                throw new WalletException('Non approvabile: '.implode(', ', $sit['reasons']).'.');
            }
            if (Num::of((string) $fresh->gross)->isGreaterThan($sit['available'])) {
                throw new WalletException('Il saldo KY disponibile ('.WalletTransaction::format($sit['available'], WalletTransaction::KY).') non copre più la richiesta.');
            }
            $fresh->update(['status' => WithdrawalRequest::APPROVED, 'approved_at' => now(), 'reviewed_by' => Actor::label()]);
            AuditLog::record('withdrawal.approved', 'Prelievo di '.$fresh->grossLabel()." di {$c->code} approvato: da pagare in KMoney", $fresh, ['valuta' => 'ky']);

            return $fresh;
        });
    }

    /**
     * Segna come pagato un prelievo in KY (l'accredito in KMoney è stato fatto a mano): scala i KY dalla Tasca, una sola volta.
     * I prelievi in € si segnano pagati dal Pagamento «da pagare» (PayoutService::markPaid → onPaid): stessa regola, stesso indice unico.
     */
    public function markPaid(WithdrawalRequest $r, ?string $reference = null): WithdrawalRequest
    {
        $this->assertCurrent($r);
        if (! $r->isKy()) {
            throw new WalletException('I prelievi in € si segnano pagati dal pagamento «da pagare» (pagina Pagamenti).');
        }
        $paid = DB::transaction(function () use ($r, $reference): WithdrawalRequest {
            $c = Consultant::whereKey($r->consultant_id)->lockForUpdate()->firstOrFail();
            $fresh = WithdrawalRequest::whereKey($r->id)->lockForUpdate()->firstOrFail();
            if ($fresh->status === WithdrawalRequest::PAID) {
                throw new WalletException('Questa richiesta è già stata pagata: non si paga due volte.');
            }
            if ($fresh->status !== WithdrawalRequest::APPROVED) {
                throw new WalletException('Si segna come pagata solo una richiesta approvata.');
            }
            $gross = Num::of((string) $fresh->gross);
            if ($this->wallet->balance($c->id, WalletTransaction::KY)->isLessThan($gross)) {
                throw new WalletException('Il saldo KY della Tasca ('.WalletTransaction::format($this->wallet->balance($c->id, WalletTransaction::KY), WalletTransaction::KY).') non copre più la richiesta.');
            }
            $when = now('Europe/Rome')->format('d/m/Y');
            $this->wallet->post($c, 'withdrawal', $gross->negated(), "Prelievo in KY pagato il {$when}", ['withdrawal_request_id' => $fresh->id, 'currency' => WalletTransaction::KY]);
            $fresh->update(['status' => WithdrawalRequest::PAID, 'paid_at' => now(), 'paid_by' => Actor::label(), 'payment_reference' => $reference !== null ? mb_substr(trim($reference), 0, 150) : null]);
            AuditLog::record('withdrawal.paid', 'Prelievo di '.$fresh->grossLabel()." di {$c->code} segnato come pagato", $fresh, ['valuta' => 'ky', 'riferimento' => $reference]);

            return $fresh;
        });
        $this->notifyConsultant($paid, WithdrawalStatusMail::PAID);

        return $paid;
    }

    /** Chiamato da PayoutService::markPaid: scrive i movimenti del wallet e chiude la richiesta. Idempotente: una richiesta già pagata non scrive nulla. */
    public function onPaid(Payout $payout): void
    {
        $r = WithdrawalRequest::where('payout_id', $payout->id)->lockForUpdate()->first();
        if ($r === null || $r->status === WithdrawalRequest::PAID) {
            return;
        }
        $c = $payout->consultant;
        $refs = ['payout_id' => $payout->id, 'withdrawal_request_id' => $r->id];
        $when = $payout->paid_at?->setTimezone('Europe/Rome')->format('d/m/Y') ?? now('Europe/Rome')->format('d/m/Y');
        foreach ([['withholding_tax', $payout->withholding_amount, 'Ritenuta d\'acconto'], ['inps', $payout->inps_amount, 'Contributo INPS (quota incaricato)'], ['transfer_fee', $payout->fee_amount, 'Commissione bonifico']] as [$type, $amount, $label]) {
            if (Num::of((string) $amount)->isPositive()) {
                $this->wallet->post($c, $type, Num::of((string) $amount)->negated(), "{$label} — prelievo del {$when}", $refs);
            }
        }
        $this->wallet->post($c, 'withdrawal', Num::of((string) $payout->amount)->negated(), "Prelievo pagato il {$when}", $refs);
        $r->update(['status' => WithdrawalRequest::PAID, 'paid_at' => $payout->paid_at]);
    }

    /** Chiamato da PayoutService::cancel: la richiesta torna in attesa di una nuova approvazione. */
    public function onPayoutCancelled(Payout $payout): void
    {
        WithdrawalRequest::where('payout_id', $payout->id)->where('status', WithdrawalRequest::APPROVED)
            ->update(['status' => WithdrawalRequest::REQUESTED, 'payout_id' => null]);
    }

    /** Avvisa tutti gli admin e i super admin della nuova richiesta e conferma la ricezione all'incaricato. Best-effort: non blocca mai la richiesta. */
    private function notifyRequested(WithdrawalRequest $r): void
    {
        if (! config('lamess.mail_enabled')) {
            return;
        }
        try {
            $r->loadMissing('consultant');
            $to = collect(User::role([Roles::ADMIN, Roles::SUPER_ADMIN])->whereNotNull('email')->pluck('email'))
                ->map(fn ($e) => strtolower(trim((string) $e)))->filter()->unique()->values()->all();
            if ($to !== []) {
                Notification::route('mail', $to)->notify(new WithdrawalRequestedAdmin($r));
            }
        } catch (\Throwable $e) {
            Log::warning('Avviso agli admin per la richiesta di prelievo non inviato', ['richiesta' => $r->id, 'errore' => $e->getMessage()]);
        }
        $this->notifyConsultant($r, WithdrawalStatusMail::RECEIVED);
    }

    private function notifyConsultant(WithdrawalRequest $r, string $event): void
    {
        if (! config('lamess.mail_enabled')) {
            return;
        }
        try {
            $user = $r->consultant()->first()?->user;
            if ($user !== null) {
                $user->notify(new WithdrawalStatusMail($r, $event));
            }
        } catch (\Throwable $e) {
            Log::warning('Avviso email all’incaricato sul prelievo non inviato', ['richiesta' => $r->id, 'evento' => $event, 'errore' => $e->getMessage()]);
        }
    }

    /** @return array<string,string> */
    private function fiscal(Consultant $c, BigDecimal $gross): array
    {
        $year = (int) CarbonImmutable::now('Europe/Rome')->format('Y');

        return FiscalCalculator::compute($c->fiscal_regime ?? 'occasional', $gross, FiscalCalculator::ytdGross($c, $year), (string) config('lamess.fiscal.bank_fee'));
    }
}
