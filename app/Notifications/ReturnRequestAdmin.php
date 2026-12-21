<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Domain\Orders\OrderNotifier;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\ReturnRequest;
use Illuminate\Notifications\Messages\MailMessage;

/** All'amministrazione: un cliente ha chiesto un reso dalla sua area; si approva o rifiuta dall'ordine. */
class ReturnRequestAdmin extends OrderMailNotification
{
    public function __construct(public ReturnRequest $request)
    {
        parent::__construct($request->order);
    }

    /** @return list<string> una riga per prodotto chiesto in reso */
    public static function itemLines(ReturnRequest $request): array
    {
        $items = $request->order->items;
        $out = [];
        foreach ((array) $request->items as $id => $qty) {
            $it = $items->firstWhere('id', (int) $id);
            $out[] = '• '.(int) $qty.' × '.($it?->name ?? 'prodotto #'.$id);
        }

        return $out;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $o = $this->order;
        $mail = (new MailMessage)->subject("Richiesta di reso - ordine {$o->number}")
            ->greeting('Nuova richiesta di reso')
            ->line("**Ordine:** {$o->number}")
            ->line('**Cliente:** '.($o->buyer?->name ?? '—').($o->buyer?->email ? " ({$o->buyer->email})" : ''))
            ->line('**Motivo:** '.$this->request->reason);
        foreach (self::itemLines($this->request) as $line) {
            $mail->line($line);
        }
        if (($cc = OrderNotifier::mailList('lamess.orders.admin_mail_cc')) !== []) {
            $mail->cc($cc);
        }

        return $mail->line('Approva o rifiuta la richiesta dalla pagina dell\'ordine: il cliente riceve l\'esito per email.')
            ->action('Apri l\'ordine', OrderResource::getUrl('view', ['record' => $o]));
    }
}
