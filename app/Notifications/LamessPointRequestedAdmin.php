<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Domain\Points\Countries;
use App\Filament\Resources\LamessPointRequests\LamessPointRequestResource;
use App\Models\LamessPointRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Avviso agli admin e ai super admin: qualcuno ha chiesto di diventare Lamèss Point dalla pagina pubblica. */
class LamessPointRequestedAdmin extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 3;

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function __construct(public readonly LamessPointRequest $request) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $r = $this->request;
        $mail = (new MailMessage)->subject('Richiesta Lamèss Point: '.$r->business_name)
            ->greeting('Nuova richiesta «Diventa Lamèss Point»')
            ->line('Locale: '.$r->business_name.' · '.$r->city.' ('.Countries::name($r->country).')')
            ->line('Referente: '.$r->contact_name.' · '.$r->phone.' · '.$r->email);
        if (filled($r->message)) {
            $mail->line('Messaggio: '.$r->message);
        }

        return $mail->line('Ricontatta la persona per l\'accordo; poi aggiorna lo stato della richiesta.')
            ->action('Apri le richieste Lamèss Point', LamessPointRequestResource::getUrl('index'));
    }
}
