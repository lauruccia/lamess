<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\KycRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class KycDocumentsRequested extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 3;

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function __construct(public readonly KycRequest $request, public readonly bool $reminder = false) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject($this->reminder ? __('Promemoria: documenti richiesti per la verifica del tuo profilo') : __('Documenti richiesti per la verifica del tuo profilo'))
            ->line(__('Per completare la verifica del tuo profilo ci servono questi documenti:'));
        foreach ($this->request->labels() as $label) {
            $mail->line('• '.__($label));
        }
        if (filled($this->request->message)) {
            $mail->line(__('Messaggio dell’amministrazione: :m', ['m' => $this->request->message]));
        }
        if ($this->request->due_at !== null) {
            $mail->line(__('Ti chiediamo di caricarli entro il :d.', ['d' => $this->request->due_at->setTimezone('Europe/Rome')->format('d/m/Y')]));
        }

        return $mail->action(__('Carica i documenti'), url('/area/onboarding'));
    }
}
