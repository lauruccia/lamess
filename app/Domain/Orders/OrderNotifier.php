<?php

declare(strict_types=1);

namespace App\Domain\Orders;

use App\Domain\Access\Roles;
use App\Models\Order;
use App\Models\User;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Invio delle email legate alla vita di un ordine (cliente, amministrazione, incaricato).
 * Ogni avviso ha un interruttore in Impostazioni → Email (`lamess.orders.notify.<chiave>`, acceso se manca);
 * un invio non riuscito resta solo nel log e non blocca mai l'operazione che l'ha generato.
 * Con «Invio email attivo» spento nessun messaggio esce comunque (blocco globale in AppServiceProvider).
 */
final class OrderNotifier
{
    /** Chiavi degli interruttori: ognuna corrisponde a `lamess.orders.notify.<chiave>`. */
    public const KEYS = [
        'processing', 'delivered', 'cancelled', 'payment_failed', 'return_received', 'return_decision', 'refund_done',
        'admin_return_request', 'admin_dispute', 'consultant_order',
    ];

    public static function enabled(string $key): bool
    {
        return (bool) config("lamess.orders.notify.{$key}", true);
    }

    /** @return list<string> indirizzi di una voce di config separata da virgole (cc e ccn dell'avviso ordini) */
    public static function mailList(string $key): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) config($key)))));
    }

    /** @return list<string> LAMESS_ORDINI_MAIL_TO (virgole) oppure, se vuoto, email degli utenti admin e super admin */
    public static function adminRecipients(): array
    {
        $list = self::mailList('lamess.orders.admin_mail_to');
        if ($list !== []) {
            return $list;
        }

        return User::role([Roles::ADMIN, Roles::SUPER_ADMIN])->whereNotNull('email')->pluck('email')->unique()->values()->all();
    }

    /** Email al cliente che ha fatto l'ordine. @return bool partita */
    public function toCustomer(Order $order, string $key, BaseNotification $notification): bool
    {
        $buyer = $order->buyer;
        if (! self::enabled($key) || $buyer === null || blank($buyer->email)) {
            return false;
        }

        return $this->safely($order, $key, fn () => Notification::send($buyer, $notification));
    }

    /** Email all'amministrazione, agli stessi indirizzi dell'avviso «Nuovo ordine». @return bool partita */
    public function toAdmins(Order $order, string $key, BaseNotification $notification): bool
    {
        if (! config('lamess.mail_enabled') || ! self::enabled($key)) {
            return false;
        }
        $to = self::adminRecipients();
        if ($to === []) {
            return false;
        }

        return $this->safely($order, $key, fn () => Notification::route('mail', $to)->notify($notification));
    }

    /**
     * Email all'incaricato a cui va l'ordine (il beneficiario), solo se non è lui stesso a comprare.
     *
     * @return bool partita
     */
    public function toConsultant(Order $order, string $key, BaseNotification $notification): bool
    {
        $user = $order->beneficiary?->user;
        if (! self::enabled($key) || $user === null || blank($user->email) || $user->id === $order->buyer_user_id) {
            return false;
        }

        return $this->safely($order, $key, fn () => Notification::send($user, $notification));
    }

    private function safely(Order $order, string $key, callable $send): bool
    {
        try {
            $send();

            return true;
        } catch (Throwable $e) {
            Log::warning('Avviso ordine non inviato', ['ordine' => $order->number, 'avviso' => $key, 'errore' => $e->getMessage()]);

            return false;
        }
    }
}
