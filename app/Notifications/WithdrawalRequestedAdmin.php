<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Filament\Resources\WithdrawalRequests\WithdrawalRequestResource;
use App\Models\WalletTransaction;
use App\Models\WithdrawalRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Avviso agli admin e ai super admin: un incaricato ha chiesto di prelevare € o KMoney (KY). */
class WithdrawalRequestedAdmin extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 3;

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function __construct(public readonly WithdrawalRequest $request) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** «Mario Rossi ha richiesto di prelevare € 120,00» / «… 150 KY». */
    public function summary(): string
    {
        $name = $this->request->consultant?->name ?? 'Un incaricato';

        return "{$name} ha richiesto di prelevare ".WalletTransaction::format($this->request->gross, (string) $this->request->currency);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $r = $this->request;
        $unit = $r->isKy() ? 'KY' : '€';
        $mail = (new MailMessage)->subject("Richiesta di prelievo in {$unit}: ".($r->consultant?->name ?? 'incaricato'))
            ->greeting('Nuova richiesta di prelievo')
            ->line($this->summary().'.')
            ->line('Codice incaricato: '.($r->consultant?->code ?? '—').' · richiesta del '.$r->requested_at->timezone('Europe/Rome')->format('d/m/Y H:i').'.');
        $mail->line($r->isKy()
            ? 'Il pagamento si fa a mano in KMoney: poi, nella richiesta, premi «Segna come pagato» per scalare i KY dalla Tasca.'
            : 'Approvala dal pannello: crea il pagamento «da pagare» (SEPA) e, dopo il bonifico, si segna come pagato.');

        return $mail->action('Apri le richieste di prelievo', WithdrawalRequestResource::getUrl('index'));
    }
}
