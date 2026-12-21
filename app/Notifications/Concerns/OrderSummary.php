<?php

declare(strict_types=1);

namespace App\Notifications\Concerns;

use App\Domain\Engine\Support\Num;
use App\Domain\Orders\OrderService;
use App\Domain\Orders\PricedLine;
use App\Models\Order;
use App\Support\Money;
use Illuminate\Notifications\Messages\MailMessage;

/** Riepilogo dell'ordine nelle email: articoli con prezzo, spedizione, totale e indirizzo di consegna. */
trait OrderSummary
{
    protected function addOrderSummary(MailMessage $mail, Order $o): MailMessage
    {
        $o->loadMissing('items');
        $mail->line(__('**Riepilogo dell\'ordine :n**', ['n' => $o->number]));
        foreach ($o->items->whereNull('parent_item_id') as $it) {
            $price = $it->is_gift ? __('omaggio') : '€ '.Money::eur((string) OrderService::grossUnit($it)->multipliedBy((int) $it->qty));
            $mix = $it->mixSummary();
            $mail->line("• {$it->qty} × {$it->name}".($mix !== null ? " ({$mix})" : '')." · {$price}");
        }
        $shippingNet = Num::of((string) ($o->shipping_net ?? 0) ?: '0');
        $mail->line(__('Spedizione: :s', ['s' => $shippingNet->isPositive() ? '€ '.Money::eur((string) PricedLine::gross($shippingNet, (string) ($o->shipping_vat_rate ?? 0))) : __('gratuita')]));
        $mail->line(__('**Totale: € :t** (IVA inclusa)', ['t' => Money::eur($o->total)]));

        $address = self::shippingAddressLine($o);
        if ($address !== '—') {
            $mail->line(__('**Consegna a:** :a', ['a' => $address]));
        }

        return $mail;
    }

    /** Indirizzo di spedizione dell'ordine in una riga; se manca, quello di fatturazione. */
    public static function shippingAddressLine(Order $o): string
    {
        $billing = (array) ($o->billing ?? []);
        $a = is_array($billing['shipping'] ?? null) && ! empty($billing['shipping']['address']) ? $billing['shipping'] : $billing;
        if (empty($a['address'])) {
            return '—';
        }
        $name = (string) (($a['recipient'] ?? '') ?: (($a['company_name'] ?? '') ?: trim(($a['first_name'] ?? '').' '.($a['last_name'] ?? ''))));
        $parts = array_filter([$name, (string) $a['address'], trim(($a['zip'] ?? '').' '.($a['city'] ?? '')).(! empty($a['province']) ? ' ('.$a['province'].')' : ''), ! empty($a['phone']) ? 'tel. '.$a['phone'] : null]);

        return implode(', ', $parts);
    }
}
