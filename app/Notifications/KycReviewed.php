<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\KycDocument;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class KycReviewed extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 3;

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function __construct(public readonly KycDocument $document, public readonly bool $reminder = false) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $doc = $this->document;
        $label = __((string) (config('lamess.kyc_document_types')[$doc->type] ?? $doc->type));
        if ($doc->status === 'approved') {
            return (new MailMessage)
                ->subject(__('Verifica documenti: approvato'))
                ->line(__('Documento: :l', ['l' => $label]))
                ->line(__('Il documento è stato approvato.'))
                ->action(__('Vai alla tua area'), url('/area/onboarding'));
        }

        $mail = (new MailMessage)
            ->subject($this->reminder ? __('Promemoria: documento da correggere: :l', ['l' => $label]) : __('Documento da correggere: :l', ['l' => $label]))
            ->line($this->reminder
                ? __('Il documento «:l» che ci hai inviato non è stato accettato e non lo abbiamo ancora ricevuto di nuovo.', ['l' => $label])
                : __('Il documento «:l» che ci hai inviato non è stato accettato.', ['l' => $label]))
            ->line(__('Motivo: :m', ['m' => $doc->notes ?: __('ricaricalo seguendo le indicazioni.')]));
        $hint = (string) (config('lamess.kyc_reject_reasons')[$doc->reject_reason]['hint'] ?? '');
        if ($hint !== '') {
            $mail->line(__('Cosa fare: :h', ['h' => __($hint)]));
        }

        return $mail
            ->line(__('Come ricaricarlo: accedi alla tua area, apri «Onboarding» e carica il file al posto di quello rifiutato (JPG, PNG o PDF). Finché non è approvato non puoi ricevere pagamenti.'))
            ->action(__('Ricarica il documento'), url('/area/onboarding'));
    }
}
