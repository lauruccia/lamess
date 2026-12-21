<?php

declare(strict_types=1);

namespace App\Domain\Orders;

use App\Domain\Audit\AuditLog;
use App\Domain\Billing\InvoiceService;
use App\Domain\Customers\AddressCheck;
use App\Domain\Engine\Support\Num;
use App\Domain\Ledger\PvLedger;
use App\Domain\Periods\LiveRecalcDispatcher;
use App\Domain\Plan\LegacyPlan;
use App\Domain\Wallet\TascaPurchase;
use App\Models\BundleRule;
use App\Models\Consultant;
use App\Models\Customer;
use App\Models\Discount;
use App\Models\DiscountRedemption;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Period;
use App\Models\Product;
use App\Models\PvMovement;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\ClientOrderForConsultant;
use App\Notifications\NewOrderAdmin;
use App\Notifications\OrderCancelled;
use App\Notifications\OrderDelivered;
use App\Notifications\OrderPaid;
use App\Notifications\OrderPaymentDetails;
use App\Notifications\OrderPaymentFailed;
use App\Notifications\OrderProcessing;
use App\Notifications\OrderShipped;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Ordini: composizione (prezzi, omaggi, kit, spedizione), pagamento e conferma dei punti.
 * I PV nascono solo a pagamento confermato (RF-051) nel mese del pagamento (OPEN-25);
 * per i bonifici esiste prima un movimento «pending_payment» che blocca la chiusura del periodo.
 */
final class OrderService
{
    public function __construct(
        private readonly PeriodResolver $periods,
        private readonly InvoiceService $invoices,
        private readonly PaymentProvider $payments,
        private readonly KMoneyProvider $kmoney,
        private readonly CartPricer $pricer,
        private readonly TascaPurchase $tasca,
    ) {}

    /**
     * @param  array<int,int>  $lines  product_id => quantità
     * @param  array<string,mixed>  $billing  dati di fatturazione/spedizione
     * @param  array<int,array<int,int>>  $forOthers  ordine multiplo: user_id destinatario => [product_id => quantità]; una sola spedizione, fattura al pagante
     * @param  Subscription|null  $subscription  ordine generato da un abbonamento (spedizione gratuita se prevista)
     * @param  list<string>  $discountCodes  codici sconto inseriti dal cliente (gli sconti automatici si applicano da soli)
     * @param  string|null  $kmoneyRest  con pagamento KMoney: metodo per il resto (card|transfer) quando la % KMoney dei prodotti non copre tutto
     * @param  bool  $useTasca  paga con i compensi della Tasca (+ maggiorazione) quanto possibile; il resto col metodo scelto (card|transfer). Non insieme a KMoney.
     * @param  array<string,array<int,int>>  $mixes  box componibili: «me:{product_id}» o «{user_id}:{product_id}» => [id scatola => scatole] (vedi MixBox)
     */
    public function place(User $buyer, array $lines, string $country, string $method, array $billing, ?DateTimeImmutable $now = null, ?string $notes = null, array $forOthers = [], ?Subscription $subscription = null, array $discountCodes = [], ?string $kmoneyRest = null, bool $useTasca = false, array $mixes = []): Order
    {
        $now ??= CarbonImmutable::now();
        if (! in_array($method, ['card', 'transfer', 'kmoney'], true)) {
            throw new OrderException('Metodo di pagamento non valido.');
        }
        if ($method === 'kmoney' && ! $this->kmoney->enabled()) {
            throw new OrderException('Il pagamento con KMoney non è attivo.');
        }
        if (! in_array($country, (array) config('lamess.shop_countries'), true)) {
            throw new OrderException('Il servizio non è ancora attivo nel paese selezionato.');
        }
        $lines = array_filter($lines, fn ($q) => (int) $q > 0);
        $forOthers = array_filter(array_map(fn ($l) => array_filter((array) $l, fn ($q) => (int) $q > 0), $forOthers), fn ($l) => $l !== []);
        if ($lines === [] && $forOthers === []) {
            throw new OrderException('Il carrello è vuoto.');
        }
        $snapshot = $this->billingSnapshot($buyer, $billing, $country);
        [$type, $beneficiary] = $this->resolveBuyer($buyer);

        // Assegnazioni: chi ordina (se ha righe) e, per l'ordine multiplo, ogni destinatario con le sue righe.
        $allocations = [];
        if ($lines !== []) {
            $allocations[] = ['user' => $buyer, 'lines' => $lines, 'key' => 'me'];
        }
        foreach ($forOthers as $uid => $l) {
            $recipient = User::find($uid) ?? throw new OrderException('Destinatario non trovato.');
            $this->assertCanOrderFor($buyer, $recipient);
            $allocations[] = ['user' => $recipient, 'lines' => $l, 'key' => (string) $uid];
        }

        $allIds = collect($allocations)->flatMap(fn ($a) => array_keys($a['lines']))->unique()->all();
        $products = Product::with('components.component')->whereIn('id', $allIds)->get()->keyBy('id');
        $mixChoices = Product::whereIn('id', $products->flatMap(fn (Product $p) => $p->mixChoiceIds())->unique()->all())->get()->keyBy('id');
        $rules = BundleRule::with('gift')->where('active', true)->get();
        $items = [];
        foreach ($allocations as $alloc) {
            [$rType, $rBeneficiary] = $this->resolveBuyer($alloc['user']);
            $meta = ['recipient' => $alloc['user'], 'beneficiary' => $rBeneficiary, 'kind' => $rType === 'consultant' ? 'pvc' : 'pvf'];
            foreach ($alloc['lines'] as $pid => $qty) {
                $p = $products[$pid] ?? throw new OrderException('Prodotto non trovato.');
                if (! Num::of($p->net_price)->isPositive()) {
                    throw new OrderException("«{$p->name}» non è acquistabile direttamente.");
                }
                if ($p->hasVariants()) {
                    throw new OrderException("«{$p->name}» ha delle varianti: scegline una.");
                }
                if (! $p->sellableIn($country)) {
                    throw new OrderException("«{$p->name}» non è disponibile.");
                }
                // Box componibile: la composizione scelta dal cliente deve riempire esattamente le scatole della box.
                $mix = null;
                if ($p->isMix()) {
                    $mix = MixBox::normalize($mixes[$alloc['key'].':'.$pid] ?? []);
                    if (($why = MixBox::problem($p, $mix, (int) $qty)) !== null) {
                        throw new OrderException($why);
                    }
                    $mix = MixBox::snapshot($mix, $mixChoices);
                }
                $items[] = ['product' => $p, 'qty' => (int) $qty, 'gift' => false, 'parent' => null, 'mix' => $mix] + $meta;
            }
            // Omaggi automatici (RF-042): in base alle quantità del singolo destinatario.
            foreach ($rules as $rule) {
                $n = $rule->giftsFor((int) ($alloc['lines'][$rule->trigger_product_id] ?? 0), $now);
                if ($n > 0 && $rule->gift->active) {
                    $items[] = ['product' => $rule->gift, 'qty' => $n, 'gift' => true, 'parent' => null] + $meta;
                }
            }
        }

        // Sconti e prezzi: stessa logica del carrello, ricalcolata qui sul server.
        $entries = [];
        foreach ($items as $i => $it) {
            if (! $it['gift']) {
                $entries[(string) $i] = ['product' => $it['product'], 'qty' => $it['qty']];
            }
        }
        $priced = $this->pricer->price($entries, $buyer, $discountCodes, $now, $country, $subscription !== null && $subscription->free_shipping, $method === 'kmoney');
        foreach (array_map(fn ($c) => strtoupper(trim((string) $c)), $discountCodes) as $code) {
            if (isset($priced->messages[$code]) && ! str_starts_with($priced->messages[$code], 'Non applicato:')) {
                throw new OrderException("Codice {$code}: ".$priced->messages[$code]);
            }
        }

        // Tasca (Regolamento 6.2): compensi dei mesi chiusi; con la Tasca la spedizione è gratuita.
        // Per gli ordini degli abbonamenti, se la Tasca non basta o non si può usare, si paga tutto col metodo dell'abbonamento (carta).
        $tascaConsultant = null;
        $cover = ['amount' => Num::zero(), 'used' => Num::zero(), 'bonus' => Num::zero()];
        if ($useTasca) {
            if ($method === 'kmoney') {
                throw new OrderException('I compensi della Tasca si usano con carta o bonifico, non insieme a KMoney.');
            }
            $why = match (true) {
                ! TascaPurchase::enabled() => 'Il pagamento con i compensi della Tasca non è attivo.',
                $type !== 'consultant' || $beneficiary === null => 'La Tasca è riservata agli incaricati attivi.',
                default => null,
            };
            if ($why === null) {
                $usable = $this->tasca->usable($beneficiary);
                if (! $usable->isPositive()) {
                    $why = 'Nella Tasca non ci sono compensi utilizzabili: contano i mesi chiusi, con estratto conto non più contestabile.';
                } else {
                    $free = $priced->shippingNet->isPositive() ? $this->pricer->price($entries, $buyer, $discountCodes, $now, $country, true) : null;
                    $plan = $this->tasca->plan($usable, $priced, $free);
                    if (! $plan['amount']->isPositive()) {
                        $why = 'Nessun prodotto del carrello si può pagare con i compensi della Tasca.';
                    } else {
                        $priced = $plan['priced'];
                        $cover = ['amount' => $plan['amount'], 'used' => $plan['used'], 'bonus' => $plan['bonus']];
                        $tascaConsultant = $beneficiary;
                    }
                }
            }
            if ($why !== null && $subscription === null) {
                throw new OrderException($why);
            }
        }
        $tascaCoversAll = $cover['amount']->isPositive() && $cover['amount']->isEqualTo(Num::of($priced->totals()['total']));
        $storedMethod = $tascaCoversAll ? 'tasca' : $method;

        // Pagamento KMoney: la quota dipende dalla % impostata su ogni prodotto; con tutti i prodotti al 100% anche la spedizione è in KMoney; altrimenti il resto (spedizione inclusa) si paga con carta o bonifico.
        $kmoneyAmount = '0.00';
        if ($method === 'kmoney') {
            $total = Num::of($priced->totals()['total']);
            if (! $priced->kmoneyGross()->isPositive()) {
                throw new OrderException('Nessun prodotto del carrello può essere pagato con KMoney.');
            }
            $share = $priced->kmoneyShare();
            $kmoneyAmount = (string) Num::money($share);
            if (Num::of($kmoneyAmount)->isLessThan($total)) {
                // Ordine singolo: il resto si sceglie dopo l'addebito della quota KMoney (chooseKMoneyRest). Abbonamenti: il resto è sempre indicato (carta).
                if ($kmoneyRest !== null || $subscription !== null) {
                    if (! in_array($kmoneyRest, ['card', 'transfer'], true)) {
                        throw new OrderException('Scegli come pagare il resto: carta o bonifico.');
                    }
                }
            } else {
                $kmoneyRest = null;
            }
        } else {
            $kmoneyRest = null;
        }

        $order = DB::transaction(function () use ($buyer, $items, $country, $method, $snapshot, $now, $notes, $type, $beneficiary, $subscription, $priced, $kmoneyAmount, $kmoneyRest, $cover, $tascaConsultant, $storedMethod, $tascaCoversAll): Order {
            $this->reserveStock($items);
            $order = Order::create([
                'number' => 'tmp', 'buyer_user_id' => $buyer->id, 'buyer_type' => $type, 'beneficiary_consultant_id' => $beneficiary?->id,
                'country_code' => $country, 'payment_method' => $storedMethod, 'subtotal_net' => 0, 'vat_total' => 0, 'total' => 0,
                'billing' => $snapshot, 'notes' => $notes, 'subscription_id' => $subscription?->id,
            ]);
            $pvTotal = Num::zero();
            $cvTotal = Num::zero();
            foreach ($items as $idx => $it) {
                /** @var Product $p */
                $p = $it['product'];
                $gift = $it['gift'];
                $pl = $gift ? null : $priced->lines[(string) $idx];
                $pvUnit = $gift ? '0.00' : $this->pricer->discountedPoints($pl, $p->pvUnit(), $now);
                $cvUnit = $gift ? '0.00' : $this->pricer->discountedPoints($pl, $p->cvUnit(), $now);
                $parent = OrderItem::create([
                    'order_id' => $order->id, 'product_id' => $p->id, 'sku' => $p->sku, 'name' => $p->name, 'qty' => $it['qty'],
                    'unit_net' => $gift ? '0.00' : (string) $pl->unitNet, 'list_unit_net' => $gift ? null : (string) $pl->listUnitNet, 'vat_rate' => $p->vat_rate,
                    'pv_unit_frozen' => $pvUnit, 'cv_unit_frozen' => $cvUnit, 'is_gift' => $gift,
                    'vap_mode' => $gift ? null : $p->vapSetting()[0] ?? null, 'vap_value' => $gift ? null : $p->vapSetting()[1] ?? null,
                    'validity_months' => $gift ? null : $p->customerValidityMonthsFor((int) $it['qty']), 'client_count' => $gift ? null : $p->customerCount(), 'makes_client' => ! $gift && $p->makesClient(),
                    'recipient_user_id' => $it['recipient']->id, 'beneficiary_consultant_id' => $it['beneficiary']?->id, 'pv_kind' => $it['kind'],
                    'mix' => $it['mix'] ?? null,
                ]);
                if (! $gift) {
                    $pvTotal = $pvTotal->plus(Num::of($pvUnit)->multipliedBy($it['qty']));
                    $cvTotal = $cvTotal->plus(Num::of($cvUnit)->multipliedBy($it['qty']));
                }
                // Kit (RF-043): componenti a prezzo e PV zero, collegati al padre.
                if ($p->is_kit && ! $gift) {
                    foreach ($p->components as $c) {
                        OrderItem::create([
                            'order_id' => $order->id, 'product_id' => $c->component_product_id, 'sku' => $c->component->sku, 'name' => $c->component->name,
                            'qty' => $c->qty * $it['qty'], 'unit_net' => '0.00', 'vat_rate' => $c->component->vat_rate,
                            'pv_unit_frozen' => '0.00', 'cv_unit_frozen' => '0.00', 'is_gift' => false, 'parent_item_id' => $parent->id,
                        ]);
                    }
                }
            }
            // Spedizione (RF-046, OPEN-18): non genera PV. Gratuita sugli ordini ripetitivi (RF-A03) o per sconto.
            $t = $priced->totals();
            $shipNet = (string) Num::netExact($priced->shippingNet);
            $order->update([
                'number' => sprintf('%s-%d-%05d', config('lamess.order_prefix'), (int) $now->format('Y'), $order->id),
                'subtotal_net' => Num::money(Num::of($t['net'])->minus($shipNet)), 'shipping_net' => $shipNet, 'shipping_vat_rate' => $priced->shippingVatRate,
                'shipping_waived' => $priced->shippingWaivedBySubscription, 'discount_net' => Num::money($priced->itemsDiscountNet()),
                'shipping_discount_net' => $priced->shippingWaivedBySubscription ? 0 : Num::netExact($priced->shippingDiscountNet()),
                'discounts' => $priced->applied === [] ? null : $priced->appliedSnapshot(),
                'vat_total' => $t['vat'], 'total' => $t['total'], 'pv_total' => $pvTotal, 'cv_total' => $cvTotal,
                'kmoney_amount' => $kmoneyAmount, 'kmoney_rest_method' => $kmoneyRest,
                'tasca_amount' => (string) $cover['amount'], 'tasca_used' => (string) $cover['used'], 'tasca_bonus' => (string) $cover['bonus'],
            ]);
            $this->recordRedemptions($order, $buyer, $priced);
            OrderEvent::log($order, 'created', 'Ordine creato · pagamento: '.self::methodLabel($storedMethod).($kmoneyRest ? ' + '.self::methodLabel($kmoneyRest) : '').($cover['amount']->isPositive() && ! $tascaCoversAll ? ' + '.self::methodLabel('tasca') : '')
                .($cover['amount']->isPositive() ? ' (compensi usati € '.$cover['used'].', maggiorazione € '.$cover['bonus'].')' : ''));
            if ($cover['amount']->isPositive()) {
                $this->tasca->debit($tascaConsultant, $order, $cover['used']);
                Payment::create(['order_id' => $order->id, 'provider' => 'tasca', 'method' => 'tasca', 'amount' => (string) $cover['amount'],
                    'status' => $tascaCoversAll ? 'pending' : 'paid', 'paid_at' => $tascaCoversAll ? null : now()]);
            }
            if ($method === 'kmoney') {
                Payment::create(['order_id' => $order->id, 'provider' => $this->kmoney->name(), 'method' => 'kmoney', 'amount' => $kmoneyAmount]);
                if ($kmoneyRest !== null) {
                    Payment::create(['order_id' => $order->id, 'provider' => $kmoneyRest === 'card' ? $this->payments->name() : 'bank_transfer', 'method' => $kmoneyRest, 'amount' => $order->restDue()]);
                }
            } elseif (! $tascaCoversAll) {
                Payment::create(['order_id' => $order->id, 'provider' => $method === 'card' ? $this->payments->name() : 'bank_transfer', 'method' => $method, 'amount' => $order->restDue()]);
            }

            // Bonifico: movimento in attesa nel periodo già aperto del mese corrente (se esiste).
            if ($method === 'transfer' || $kmoneyRest === 'transfer') {
                $period = $this->periods->forDate($now, open: false);
                if ($period) {
                    $this->createMovements($order->load('items'), $beneficiary, $period, $now, 'pending_payment');
                }
            }

            return $order->refresh()->load('items');
        });

        // Ordine coperto interamente dalla Tasca: è già pagato (fattura, provvigioni, avvisi come per ogni pagamento).
        if ($tascaCoversAll) {
            return $this->markPaid($order);
        }
        // Abbonamento: l'amministrazione riceve l'avviso a pagamento riuscito (pacco da spedire), non alla creazione dell'ordine.
        if ($order->subscription_id === null || ! config('lamess.subscription.notify_admin_paid')) {
            $this->notifyAdminsNewOrder($order);
        }

        return $order;
    }

    /** @return list<string> indirizzi di una voce di config separata da virgole (cc e ccn dell'avviso ordini) */
    public static function mailList(string $key): array
    {
        return OrderNotifier::mailList($key);
    }

    /** @return list<string> LAMESS_ORDINI_MAIL_TO (virgole) oppure, se vuoto, email degli utenti admin e super admin */
    public function newOrderRecipients(): array
    {
        return OrderNotifier::adminRecipients();
    }

    private function notifier(): OrderNotifier
    {
        return app(OrderNotifier::class);
    }

    /** Avvisa l'amministrazione di un nuovo ordine; non blocca mai chi ordina. */
    private function notifyAdminsNewOrder(Order $order, ?string $paymentStatus = null): void
    {
        try {
            if (! config('lamess.mail_enabled')) {
                return;
            }
            $to = $this->newOrderRecipients();
            if ($to !== []) {
                Notification::route('mail', $to)->notify(new NewOrderAdmin($order, $paymentStatus));
            }
        } catch (Throwable $e) {
            Log::warning('Avviso nuovo ordine agli admin non inviato', ['ordine' => $order->number, 'errore' => $e->getMessage()]);
        }
    }

    /**
     * Manda al cliente i dati per completare il pagamento (IBAN, importo e causale per il bonifico; link all'ordine per carta o KMoney).
     * Serve all'invio automatico dopo l'ordine con bonifico e al pulsante admin «Invia di nuovo i dati di pagamento».
     *
     * @return string l'indirizzo email a cui è partito
     */
    public function sendPaymentDetails(Order $order, bool $reminder = false): string
    {
        if ($order->status !== 'pending_payment') {
            throw new OrderException("L'ordine {$order->number} non è in attesa di pagamento: non c'è nulla da pagare.");
        }
        if (! config('lamess.mail_enabled')) {
            throw new OrderException('L\'invio delle email è spento: accendilo in Impostazioni → Email.');
        }
        $buyer = $order->buyer;
        if ($buyer === null || blank($buyer->email)) {
            throw new OrderException('Il cliente non ha un indirizzo email.');
        }
        $transfer = $order->payment_method === 'transfer' || ($order->payment_method === 'kmoney' && $order->kmoney_rest_method === 'transfer');
        $iban = trim((string) config('lamess.bank_transfer_instructions'));
        if ($transfer && ($iban === '' || str_contains(strtolower($iban), 'da configurare'))) {
            throw new OrderException('Scrivi prima l\'IBAN in Impostazioni → Metodi di pagamento → «Istruzioni per il bonifico».');
        }
        Notification::send($buyer, new OrderPaymentDetails($order, $reminder));
        OrderEvent::log($order, 'payment_details_sent', ($reminder ? 'Dati di pagamento inviati di nuovo a ' : 'Dati di pagamento inviati a ').$buyer->email, true);

        return (string) $buyer->email;
    }

    /** Avvisa l'amministrazione dell'esito negativo di un addebito (carta rifiutata o errore del circuito). Gli addebiti automatici degli abbonamenti non generano avvisi. */
    private function notifyPaymentFailed(Order $order, ?string $error): void
    {
        if ($order->subscription_id !== null) {
            return;
        }
        $declined = $error !== null && preg_match('/declin|rifiut|insufficient|expired|incorrect|card_/i', $error) === 1;
        $this->notifyAdminsNewOrder($order, $declined ? 'Pagamento rifiutato' : 'Errore di pagamento');
        $this->notifier()->toCustomer($order, 'payment_failed', new OrderPaymentFailed($order, $declined));
    }

    /** Come sendPaymentDetails ma senza mai bloccare chi ordina: se l'invio non riesce resta una riga nel log e l'ordine prosegue (l'admin può rimandarla). */
    public function trySendPaymentDetails(Order $order): void
    {
        try {
            $this->sendPaymentDetails($order);
        } catch (Throwable $e) {
            Log::warning('Dati di pagamento non inviati', ['ordine' => $order->number, 'errore' => $e->getMessage()]);
        }
    }

    /** Motivo del rifiuto dell'ultimo addebito con carta (serve a spiegarlo al cliente negli abbonamenti). */
    public ?string $lastCardError = null;

    /** Pagamento con carta: addebita e, se riuscito, conferma. @return bool pagato */
    public function payByCard(Order $order, array $details = []): bool
    {
        $r = $this->payments->charge($order, $details);
        $this->lastCardError = $r->paid ? null : $r->error;
        if (! $r->paid) {
            $order->payments()->where('status', 'pending')->update(['status' => 'failed']);
            $order->payments()->create(['provider' => $this->payments->name(), 'method' => 'card', 'amount' => $order->restDue(), 'status' => 'pending']);
            $this->notifyPaymentFailed($order, $r->error);

            return false;
        }
        $this->markPaid($order, $r->reference);

        return true;
    }

    /** Compensi della Tasca che l'utente (incaricato attivo) può usare adesso per acquistare; zero per gli altri. */
    public function tascaUsableFor(User $user): BigDecimal
    {
        $c = Consultant::where('user_id', $user->id)->where('status', 'active')->first();

        return $c === null ? Num::zero() : $this->tasca->usable($c);
    }

    public function kmoneyEnabled(): bool
    {
        return $this->kmoney->enabled() && (bool) config('lamess.payments.kmoney', true);
    }

    /** La carta si offre solo se c'è un circuito reale pronto: Stripe con la chiave; il driver di prova mai in produzione. */
    public function cardAvailable(): bool
    {
        return match (true) {
            $this->payments instanceof StripeCheckoutProvider => $this->payments->isConfigured(),
            $this->payments instanceof FakePaymentProvider => ! app()->isProduction(),
            default => true,
        };
    }

    /** @return array{card: bool, transfer: bool, kmoney: bool} metodi di pagamento offerti ora nel checkout */
    public function enabledMethods(): array
    {
        return ['card' => (bool) config('lamess.payments.card', true) && $this->cardAvailable(), 'transfer' => (bool) config('lamess.payments.transfer', true), 'kmoney' => $this->kmoneyEnabled()];
    }

    /**
     * Pagamento con KMoney: addebita la quota KMoney del cliente. Se l'ordine è tutto in KMoney lo conferma;
     * altrimenti resta in attesa del resto (carta/bonifico). Il risultato porta l'eventuale link di conferma su KMoney.
     */
    public function payByKMoney(Order $order): PaymentResult
    {
        if ($order->status !== 'pending_payment') {
            throw new OrderException("L'ordine {$order->number} non è in attesa di pagamento.");
        }
        $kp = $order->payments()->where('method', 'kmoney')->latest('id')->first();
        if ($kp && $kp->status === 'paid') {
            return new PaymentResult(true, $kp->provider_ref);
        }
        $r = $this->kmoney->charge($order, $order->buyer);
        if (! $r->paid) {
            if ($r->redirectUrl === null && $r->error !== 'not_linked') {
                $order->payments()->where('method', 'kmoney')->where('status', 'pending')->update(['status' => 'failed']);
                $order->payments()->create(['provider' => $this->kmoney->name(), 'method' => 'kmoney', 'amount' => $order->kmoney_amount, 'status' => 'pending']);
                $this->notifyPaymentFailed($order, $r->error);
            }

            return $r;
        }

        return $this->settleKMoney($order, $r->reference);
    }

    /** Registra l'incasso della quota KMoney (anche da webhook) e, se non resta nulla da pagare, conferma l'ordine. */
    public function settleKMoney(Order $order, ?string $reference): PaymentResult
    {
        if (Num::of($order->restDue())->isPositive()) {
            $order->payments()->where('method', 'kmoney')->where('status', 'pending')->update(['status' => 'paid', 'provider_ref' => $reference, 'paid_at' => now()]);

            return new PaymentResult(true, $reference);
        }
        $this->markPaid($order, $reference);

        return new PaymentResult(true, $reference);
    }

    /** True se l'ordine ha una quota KMoney già incassata e non ancora rimborsata. */
    public function hasKMoneyToRefund(Order $order): bool
    {
        return $order->payment_method === 'kmoney' && $order->payments()->where('method', 'kmoney')->where('status', 'paid')->exists();
    }

    /**
     * Dopo l'addebito della quota KMoney: il cliente sceglie come pagare il resto, fra i metodi attivi (carta o bonifico).
     */
    public function chooseKMoneyRest(Order $order, string $method, ?DateTimeImmutable $now = null): Order
    {
        $now ??= CarbonImmutable::now();
        if (! in_array($method, ['card', 'transfer'], true) || ! ($this->enabledMethods()[$method] ?? false)) {
            throw new OrderException('Questo metodo di pagamento non è disponibile al momento: scegline un altro.');
        }

        $order = DB::transaction(function () use ($order, $method, $now): Order {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->status !== 'pending_payment' || $order->payment_method !== 'kmoney' || $order->kmoney_rest_method !== null || ! Num::of($order->restDue())->isPositive()) {
                throw new OrderException("Per l'ordine {$order->number} non c'è un resto da scegliere.");
            }
            if (! $order->payments()->where('method', 'kmoney')->where('status', 'paid')->exists()) {
                throw new OrderException('Prima si paga la quota KMoney: poi potrai scegliere come pagare il resto.');
            }
            $order->update(['kmoney_rest_method' => $method]);
            Payment::create(['order_id' => $order->id, 'provider' => $method === 'card' ? $this->payments->name() : 'bank_transfer', 'method' => $method, 'amount' => $order->restDue()]);
            OrderEvent::log($order, 'rest_method', 'Resto da € '.$order->restDue().' da pagare con '.self::methodLabel($method));
            if ($method === 'transfer') {
                $period = $this->periods->forDate($now, open: false);
                if ($period) {
                    $this->createMovements($order->load('items'), $order->beneficiary, $period, $now, 'pending_payment');
                }
            }

            return $order;
        });

        return $order->refresh();
    }

    /** Il cliente non ha pagato la parte in euro: riaccredita la quota KMoney e annulla l'ordine. */
    public function refundKMoneyAndCancel(Order $order): Order
    {
        if ($order->status !== 'pending_payment') {
            throw new OrderException('Si rimborsa la quota KMoney solo su ordini in attesa di pagamento.');
        }
        $payment = $order->payments()->where('method', 'kmoney')->where('status', 'paid')->latest('id')->first();
        if (! $payment) {
            throw new OrderException('Nessuna quota KMoney incassata da rimborsare.');
        }
        $r = $this->kmoney->refund($order, $order->buyer);
        if (! $r->paid) {
            throw new OrderException($r->error ?: 'Rimborso KMoney non riuscito.');
        }
        $payment->update(['status' => 'refunded', 'provider_ref' => trim(($payment->provider_ref ?? '').' | rimborso '.$r->reference, ' |')]);

        return $this->cancel($order);
    }

    public function usesRedirectCheckout(): bool
    {
        return $this->payments instanceof RedirectPaymentProvider;
    }

    /** Apre la pagina di pagamento esterna e lega la sessione al pagamento in sospeso dell'ordine. */
    public function startCardCheckout(Order $order, string $successUrl, string $cancelUrl): CheckoutSession
    {
        if (! $this->payments instanceof RedirectPaymentProvider) {
            throw new OrderException('Il pagamento con carta non usa una pagina esterna.');
        }
        if ($order->status !== 'pending_payment') {
            throw new OrderException("L'ordine {$order->number} non è in attesa di pagamento.");
        }
        $session = $this->payments->createCheckout($order, $successUrl, $cancelUrl);
        $payment = $order->payments()->where('status', 'pending')->latest('id')->first()
            ?? $order->payments()->create(['provider' => $this->payments->name(), 'method' => 'card', 'amount' => $order->total]);
        $payment->update(['provider' => $this->payments->name(), 'provider_ref' => $session->id]);

        return $session;
    }

    /**
     * Conferma del pagamento (carta riuscita o bonifico riconciliato dall'admin).
     *
     * $at è il momento reale dell'incasso (pagamento, fattura). $competenceAt è il momento che decide il MESE delle provvigioni:
     * di norma coincide con $at, ma l'admin può farlo valere nel mese dell'ordine (controllo bonifici in sospeso).
     */
    public function markPaid(Order $order, ?string $reference = null, ?DateTimeImmutable $at = null, ?DateTimeImmutable $competenceAt = null): Order
    {
        $at ??= CarbonImmutable::now();
        $competenceAt ??= $at;

        $order = DB::transaction(function () use ($order, $reference, $at, $competenceAt): Order {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->status !== 'pending_payment') {
                throw new OrderException("L'ordine {$order->number} non è in attesa di pagamento.");
            }
            $pending = $order->payments()->where('status', 'pending')->get();
            if ($pending->count() > 1 && $pending->contains('method', 'kmoney')) {
                throw new OrderException("Ordine {$order->number}: la quota KMoney non è ancora stata addebitata.");
            }
            $order->load('items');
            if (Num::of($order->pv_total)->isPositive()) {
                $period = $this->periods->forDate($competenceAt);
                $this->confirmMovements($order, $order->beneficiary, $period, $competenceAt);
            }
            $payment = $order->payments()->where('status', 'pending')->latest('id')->first()
                ?? $order->payments()->create(['provider' => 'manual', 'method' => $order->payment_method, 'amount' => $order->total]);
            $payment->update(['status' => 'paid', 'provider_ref' => $reference, 'paid_at' => $at, 'reconciled_at' => $at]);
            $order->update(['status' => 'paid', 'paid_at' => $at]);

            return $order;
        });

        $this->invoices->issueForOrder($order->load('items'));
        OrderEvent::log($order, 'paid', 'Pagamento confermato'.(filled($reference) ? " (rif. {$reference})" : '').(LegacyPlan::hidden() ? ': fattura generata' : ': fattura e punti generati'));
        Notification::send($order->buyer, new OrderPaid($order));
        if ($order->subscription_id === null) {
            $this->notifyAdminsNewOrder($order, 'Pagamento accettato');
        } elseif (config('lamess.subscription.notify_admin_paid')) {
            $this->notifyAdminsNewOrder($order, NewOrderAdmin::SUBSCRIPTION_PAID);
        }
        $this->notifier()->toConsultant($order, 'consultant_order', new ClientOrderForConsultant($order));
        $this->refreshCareerAfterPayment();

        return $order->refresh();
    }

    /**
     * Dopo un pagamento il conteggio clienti e le qualifiche si aggiornano subito (lo stesso calcolo del ricalcolo notturno),
     * a risposta già inviata: chi paga o Stripe (webhook) non aspetta il calcolo, e un errore qui non tocca mai il pagamento.
     */
    private function refreshCareerAfterPayment(): void
    {
        LiveRecalcDispatcher::afterResponse();
    }

    public function cancel(Order $order): Order
    {
        if ($order->status !== 'pending_payment') {
            throw new OrderException('Si possono annullare solo ordini in attesa di pagamento.');
        }
        if ($this->hasKMoneyToRefund($order)) {
            throw new OrderException('La quota KMoney è già stata incassata: usa «Rimborsa KMoney» per riaccreditarla e annullare l\'ordine.');
        }
        DB::transaction(function () use ($order): void {
            DiscountRedemption::where('order_id', $order->id)->delete();
            $this->restoreStock($order);
            PvMovement::where('order_id', $order->id)->where('status', 'pending_payment')->get()->each->update(['status' => 'cancelled']);
            $order->payments()->where('status', 'pending')->update(['status' => 'failed']);
            $this->tasca->release($order);
            $order->update(['status' => 'cancelled']);
            OrderEvent::log($order, 'cancelled', 'Ordine annullato'.(Num::of((string) $order->tasca_used)->isPositive() ? ': compensi della Tasca restituiti (€ '.$order->tasca_used.')' : ''));
        });
        // Gli ordini degli abbonamenti hanno i loro avvisi (addebito fallito, pausa): qui solo gli ordini singoli.
        if ($order->subscription_id === null) {
            $this->notifier()->toCustomer($order, 'cancelled', new OrderCancelled($order->refresh()));
        }

        return $order->refresh();
    }

    /**
     * Riapre un ordine annullato (solo super admin, dal pannello): torna «in attesa di pagamento».
     * Si riprenotano le giacenze (se la merce non c'è più l'ordine resta annullato), si riattivano i codici sconto
     * (se uno è esaurito idem) e i movimenti PV annullati tornano in attesa nel loro mese, o nel mese corrente se quel mese è chiuso.
     * Non si riapre un ordine la cui quota KMoney è già stata riaccreditata, né un ordine di un abbonamento.
     */
    public function reopen(Order $order, string $reason): Order
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new OrderException('Scrivi il motivo della riapertura (almeno 5 caratteri).');
        }

        $order = DB::transaction(function () use ($order, $reason): Order {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->status !== 'cancelled') {
                throw new OrderException("L'ordine {$order->number} non è annullato.");
            }
            if ($order->subscription_id !== null) {
                throw new OrderException("L'ordine {$order->number} appartiene a un abbonamento: si gestisce dall'abbonamento.");
            }
            if ($order->payments()->where('status', 'refunded')->exists()) {
                throw new OrderException("La quota KMoney o Tasca dell'ordine {$order->number} è già stata riaccreditata al cliente: non si può riaprire. Crea un nuovo ordine.");
            }

            $order->load('items.product', 'buyer');
            $stock = [];
            foreach ($order->items->whereNull('parent_item_id') as $it) {
                if ($it->product !== null) {
                    $stock[] = ['product' => $it->product, 'gift' => (bool) $it->is_gift, 'qty' => (int) $it->qty];
                }
            }
            $this->reserveStock($stock);
            $this->restoreRedemptions($order);

            foreach (PvMovement::where('order_id', $order->id)->where('status', 'cancelled')->get() as $m) {
                $period = $m->period_id ? Period::find($m->period_id) : null;
                if ($period === null || $period->isClosed()) {
                    $period = $this->periods->forDate(CarbonImmutable::now());
                }
                $m->update(['status' => 'pending_payment', 'period_id' => $period->id]);
            }

            $order->update(['status' => 'pending_payment', 'deferred_to_period' => null]);
            OrderEvent::log($order, 'reopened', "Ordine riaperto: {$reason}", true);
            AuditLog::record('order.reopened', "Ordine {$order->number} riaperto", $order, [], $reason);

            return $order;
        });

        return $order->refresh();
    }

    /** Riattiva gli utilizzi dei codici sconto di un ordine riaperto, ricontrollando i limiti. */
    private function restoreRedemptions(Order $order): void
    {
        foreach ((array) $order->discounts as $applied) {
            $d = isset($applied['id']) ? Discount::whereKey($applied['id'])->lockForUpdate()->first() : null;
            if ($d === null) {
                continue;
            }
            if ($d->usage_limit !== null && DiscountRedemption::where('discount_id', $d->id)->count() >= $d->usage_limit) {
                throw new OrderException("Lo sconto «{$d->name}» usato da questo ordine è ormai esaurito: l'ordine non si può riaprire.");
            }
            if ($d->usage_limit_per_user !== null && DiscountRedemption::where('discount_id', $d->id)->where('user_id', $order->buyer_user_id)->count() >= $d->usage_limit_per_user) {
                throw new OrderException("Il cliente ha già usato lo sconto «{$d->name}» il numero massimo di volte: l'ordine non si può riaprire.");
            }
            DiscountRedemption::create([
                'discount_id' => $d->id, 'order_id' => $order->id, 'user_id' => $order->buyer_user_id,
                'amount_net' => Num::money(Num::of($applied['items_net'] ?? '0')->plus(Num::of($applied['shipping_net'] ?? '0'))),
            ]);
        }
    }

    /** Etichetta italiana del metodo di pagamento. */
    public static function methodLabel(?string $method): string
    {
        return match ($method) {
            'card' => 'carta', 'kmoney' => 'KMoney', 'transfer' => 'bonifico', 'tasca' => 'compensi della Tasca', default => (string) $method,
        };
    }

    /** Stati in cui il pacco non è ancora partito: l'indirizzo di consegna si può ancora correggere. */
    public const SHIPPING_EDITABLE = ['pending_payment', 'paid', 'processing'];

    /**
     * L'admin corregge dove consegnare un ordine non ancora spedito (es. indirizzo scritto senza la via). Cambia solo la consegna:
     * la fatturazione e le fatture già emesse restano come sono. Il cambio resta scritto nella cronologia (nota interna).
     *
     * @param  array{recipient?:?string,address:string,zip:string,city:string,province?:?string,phone?:?string}  $data
     */
    public function updateShippingAddress(Order $order, array $data): Order
    {
        if (! in_array($order->status, self::SHIPPING_EDITABLE, true)) {
            throw new OrderException('L\'indirizzo di consegna si cambia solo prima della spedizione.');
        }
        $clean = fn (mixed $v): ?string => ($v = trim((string) $v)) === '' ? null : $v;
        $new = ['address' => $clean($data['address'] ?? null), 'zip' => $clean($data['zip'] ?? null), 'city' => $clean($data['city'] ?? null)];
        if (in_array(null, $new, true)) {
            throw new OrderException('Completa l\'indirizzo di consegna: servono indirizzo, città e CAP.');
        }
        if (($problem = AddressCheck::problem($new['address'])) !== null) {
            throw new OrderException($problem);
        }
        $billing = (array) $order->billing;
        $old = is_array($billing['shipping'] ?? null) ? $billing['shipping'] : [];
        $billing['shipping'] = [
            'label' => $old['label'] ?? null, 'recipient' => $clean($data['recipient'] ?? null), 'address' => $new['address'], 'city' => $new['city'], 'zip' => $new['zip'],
            'province' => $clean($data['province'] ?? null), 'phone' => $clean($data['phone'] ?? null),
        ];
        $order->update(['billing' => $billing]);
        $text = fn (array $a): string => trim((string) ($a['address'] ?? '—').', '.trim(($a['zip'] ?? '').' '.($a['city'] ?? '')));
        OrderEvent::log($order, 'shipping_address', 'Indirizzo di consegna corretto da «'.$text($old).'» a «'.$text($billing['shipping']).'»', true);

        return $order->refresh();
    }

    /** L'ordine pagato passa «in preparazione» (magazzino). */
    public function startProcessing(Order $order): Order
    {
        if ($order->status !== 'paid') {
            throw new OrderException('Si prepara solo un ordine pagato e non ancora spedito.');
        }
        $order->update(['status' => 'processing', 'processing_at' => now()]);
        OrderEvent::log($order, 'processing', 'Ordine in preparazione');
        $this->notifier()->toCustomer($order, 'processing', new OrderProcessing($order));

        return $order->refresh();
    }

    public function ship(Order $order, ?string $tracking = null, ?string $carrier = null): Order
    {
        if (! in_array($order->status, ['paid', 'processing', 'shipped'], true)) {
            throw new OrderException('Si spedisce solo un ordine pagato.');
        }
        $first = $order->status !== 'shipped';
        $order->update(['status' => 'shipped', 'tracking_code' => $tracking, 'carrier' => $carrier, 'shipped_at' => $order->shipped_at ?? now()]);
        OrderEvent::log($order, 'shipped', ($first ? 'Ordine spedito' : 'Dati di spedizione aggiornati').($carrier ? " con {$carrier}" : '').(filled($tracking) ? " · tracking {$tracking}" : ''));
        if ($first) {
            Notification::send($order->buyer, new OrderShipped($order->refresh()));
        }

        return $order->refresh();
    }

    public function markDelivered(Order $order, bool $automatic = false): Order
    {
        if ($order->status !== 'shipped') {
            throw new OrderException('Si segna come consegnato solo un ordine spedito.');
        }
        $order->update(['status' => 'delivered', 'delivered_at' => now()]);
        OrderEvent::log($order, 'delivered', $automatic ? 'Ordine segnato come consegnato in automatico (consegna presunta dopo '.(int) config('lamess.orders.auto_deliver_days').' giorni dalla spedizione)' : 'Ordine consegnato');
        $this->notifier()->toCustomer($order, 'delivered', new OrderDelivered($order));

        return $order->refresh();
    }

    /**
     * Consegna presunta: gli ordini spediti da almeno $days giorni e non ancora segnati diventano «consegnato» (con avviso al cliente).
     * Serve finché il corriere non comunica da solo la consegna; nella cronologia resta scritto che è automatica.
     *
     * @return int ordini aggiornati
     */
    public function autoDeliver(int $days): int
    {
        if ($days <= 0) {
            return 0;
        }
        $done = 0;
        $limit = now()->subDays($days);
        foreach (Order::where('status', 'shipped')->whereNotNull('shipped_at')->where('shipped_at', '<=', $limit)->orderBy('id')->get() as $order) {
            try {
                $this->markDelivered($order, automatic: true);
                $done++;
            } catch (Throwable $e) {
                Log::warning('Consegna automatica non riuscita', ['ordine' => $order->number, 'errore' => $e->getMessage()]);
            }
        }

        return $done;
    }

    /** Nota interna: la vede solo il personale, mai il cliente. */
    public function addNote(Order $order, string $note): OrderEvent
    {
        if (trim($note) === '') {
            throw new OrderException('Scrivi la nota.');
        }

        return OrderEvent::log($order, 'note', trim($note), internal: true);
    }

    /**
     * Giacenza: controlla che ci sia disponibilità per ciò che si vende e scala le quantità (omaggi inclusi, senza mai bloccare per un omaggio).
     *
     * @param  list<array<string,mixed>>  $items
     */
    private function reserveStock(array $items): void
    {
        $sold = [];
        $gifted = [];
        foreach ($items as $it) {
            $id = $it['product']->id;
            if ($it['gift']) {
                $gifted[$id] = ($gifted[$id] ?? 0) + $it['qty'];
            } else {
                $sold[$id] = ($sold[$id] ?? 0) + $it['qty'];
            }
            // Box componibile: escono dal magazzino anche le scatole dei gusti scelti.
            foreach ((array) ($it['mix'] ?? []) as $row) {
                $sold[(int) $row['product_id']] = ($sold[(int) $row['product_id']] ?? 0) + (int) $row['boxes'];
            }
        }
        $products = Product::whereIn('id', array_unique(array_merge(array_keys($sold), array_keys($gifted))))->lockForUpdate()->get()->keyBy('id');
        foreach ($sold as $id => $qty) {
            $available = $products[$id]->availableQty();
            if ($available !== null && $qty > $available) {
                throw new OrderException($available === 0 ? "«{$products[$id]->name}» è esaurito." : "«{$products[$id]->name}»: ne restano solo {$available}.");
            }
        }
        foreach ($products as $id => $p) {
            if (! $p->tracksStock()) {
                continue;
            }
            $left = (int) $p->stock_qty - ($sold[$id] ?? 0) - ($gifted[$id] ?? 0);
            Product::whereKey($id)->update(['stock_qty' => $p->allow_backorder ? $left : max(0, $left)]);
        }
    }

    /** Rimette in giacenza le quantità di un ordine annullato (i componenti dei kit non si scalano, quindi non si restituiscono). */
    private function restoreStock(Order $order): void
    {
        $byProduct = [];
        foreach ($order->items()->whereNull('parent_item_id')->get() as $it) {
            $byProduct[$it->product_id] = ($byProduct[$it->product_id] ?? 0) + $it->qty;
            foreach ((array) ($it->mix ?? []) as $row) {
                $byProduct[(int) $row['product_id']] = ($byProduct[(int) $row['product_id']] ?? 0) + (int) $row['boxes'];
            }
        }
        foreach ($byProduct as $id => $qty) {
            Product::whereKey($id)->whereNotNull('stock_qty')->increment('stock_qty', $qty);
        }
    }

    /** Registra gli utilizzi degli sconti, ricontrollando i limiti con la riga dello sconto bloccata (due ordini insieme non superano il tetto). */
    private function recordRedemptions(Order $order, User $buyer, PricedCart $priced): void
    {
        foreach ($priced->applied as $a) {
            $d = Discount::whereKey($a->discount->id)->lockForUpdate()->firstOrFail();
            if ($d->usage_limit !== null && DiscountRedemption::where('discount_id', $d->id)->count() >= $d->usage_limit) {
                throw new OrderException("Lo sconto «{$d->name}» è esaurito: ricontrolla il carrello.");
            }
            if ($d->usage_limit_per_user !== null && DiscountRedemption::where('discount_id', $d->id)->where('user_id', $buyer->id)->count() >= $d->usage_limit_per_user) {
                throw new OrderException("Hai già usato lo sconto «{$d->name}» il numero massimo di volte.");
            }
            DiscountRedemption::create(['discount_id' => $d->id, 'order_id' => $order->id, 'user_id' => $buyer->id, 'amount_net' => Num::money($a->totalNet())]);
        }
    }

    /** @return array{0: string, 1: Consultant|null} */
    private function resolveBuyer(User $buyer): array
    {
        $c = Consultant::where('user_id', $buyer->id)->where('status', 'active')->first();
        if ($c) {
            return ['consultant', $c];
        }
        $assigned = Customer::where('user_id', $buyer->id)->first()?->consultant;

        return ['customer', $assigned && $assigned->status !== 'terminated' ? $assigned : null];
    }

    /** @param array<string,mixed> $b */
    private function billingSnapshot(User $buyer, array $b, string $country): array
    {
        $type = ($b['type'] ?? 'private') === 'company' ? 'company' : 'private';
        foreach (['address', 'city', 'zip'] as $f) {
            if (blank($b[$f] ?? null)) {
                throw new OrderException('Completa l\'indirizzo di fatturazione e spedizione.');
            }
        }
        if ($type === 'private' && $country === 'IT' && blank($b['tax_code'] ?? null)) {
            throw new OrderException('Il codice fiscale è obbligatorio per la fattura.');
        }
        if ($type === 'company') {
            if (blank($b['vat_number'] ?? null) || blank($b['company_name'] ?? null)) {
                throw new OrderException('Per le aziende servono ragione sociale e partita IVA.');
            }
            if ($country === 'IT' && blank($b['sdi_code'] ?? null) && blank($b['pec'] ?? null)) {
                throw new OrderException('Per le aziende italiane serve il codice SDI o la PEC.');
            }
        }

        return [
            'type' => $type,
            'name' => $type === 'company' ? $b['company_name'] : (trim(($b['first_name'] ?? '').' '.($b['last_name'] ?? '')) ?: $buyer->name),
            'first_name' => $type === 'company' ? null : ($b['first_name'] ?? null), 'last_name' => $type === 'company' ? null : ($b['last_name'] ?? null),
            'tax_code' => $b['tax_code'] ?? null, 'vat_number' => $b['vat_number'] ?? null, 'sdi_code' => $b['sdi_code'] ?? null, 'pec' => $b['pec'] ?? null,
            'address' => $b['address'], 'city' => $b['city'], 'zip' => $b['zip'], 'province' => $b['province'] ?? null,
            'country_code' => $country, 'email' => $buyer->email, 'phone' => $b['phone'] ?? null,
            // Dove consegnare: può essere diverso dalla fatturazione; se non indicato, vale l'indirizzo di fatturazione.
            'shipping' => $this->shippingSnapshot($b),
        ];
    }

    /** @param array<string,mixed> $b @return array<string,mixed> */
    private function shippingSnapshot(array $b): array
    {
        $s = is_array($b['shipping'] ?? null) ? $b['shipping'] : [];
        if (blank($s['address'] ?? null) || blank($s['city'] ?? null) || blank($s['zip'] ?? null)) {
            return ['label' => null, 'recipient' => null, 'address' => $b['address'], 'city' => $b['city'], 'zip' => $b['zip'], 'province' => $b['province'] ?? null, 'phone' => null];
        }

        return [
            'label' => $s['label'] ?? null, 'recipient' => $s['recipient'] ?? null, 'address' => $s['address'], 'city' => $s['city'], 'zip' => $s['zip'],
            'province' => $s['province'] ?? null, 'phone' => $s['phone'] ?? null,
        ];
    }

    /** Prezzo unitario IVA inclusa della riga, già al netto degli sconti di prezzo (è l'importo che conta per il cliente). */
    public static function grossUnit(OrderItem $it): BigDecimal
    {
        return Num::of((string) $it->unit_net)->multipliedBy(Num::of('100')->plus(Num::of((string) $it->vat_rate))->dividedBy(100, 10, RoundingMode::HalfUp));
    }

    private function externalRef(Order $order, OrderItem $it): string
    {
        return "order:{$order->number}:{$it->id}";
    }

    /** Un movimento per riga: PV e Team seguono il beneficiario della riga (ordine multiplo); in mancanza, quello dell'ordine. */
    private function createMovements(Order $order, ?Consultant $orderBeneficiary, Period $period, DateTimeImmutable $at, string $status): void
    {
        $orderKind = $order->buyer_type === 'consultant' ? 'pvc' : 'pvf';
        foreach ($order->items as $it) {
            if ($it->is_gift || $it->parent_item_id || ! Num::of($it->pv_unit_frozen)->isPositive()) {
                continue;
            }
            $hasOwn = $it->pv_kind !== null;
            $beneficiary = $hasOwn ? ($it->beneficiary_consultant_id ? Consultant::find($it->beneficiary_consultant_id) : null) : $orderBeneficiary;
            if ($beneficiary === null) {
                continue;
            }
            $m = PvLedger::record(
                $period, $beneficiary, $hasOwn ? $it->pv_kind : $orderKind, (string) Num::of($it->pv_unit_frozen)->multipliedBy($it->qty), $at,
                cv: (string) Num::of($it->cv_unit_frozen)->multipliedBy($it->qty), status: $status, externalRef: $this->externalRef($order, $it),
                amount: (string) Num::money(self::grossUnit($it)->multipliedBy($it->qty)),
                vapAmount: ($vap = $it->vapAmount((int) $it->qty)) === null ? null : (string) $vap, validityMonths: $it->validity_months === null ? null : (int) $it->validity_months, clientCount: $it->client_count === null ? null : (int) $it->client_count, makesClient: (bool) $it->makes_client,
            );
            $m->update(['order_id' => $order->id, 'order_item_id' => $it->id]);
        }
    }

    /**
     * Chi può essere destinatario di un ordine multiplo dell’incaricato (RF-A02): i suoi clienti e gli incaricati diretti.
     *
     * @return array<int,string> user_id => etichetta
     */
    public function recipientsFor(User $buyer): array
    {
        $me = Consultant::where('user_id', $buyer->id)->where('status', 'active')->first();
        if ($me === null || ! config('lamess.order_for_others')) {
            return [];
        }
        $out = [];
        foreach (Customer::with('user')->where('assigned_consultant_id', $me->id)->get() as $c) {
            if ($c->user) {
                $out[$c->user_id] = $c->user->name.' (cliente)';
            }
        }
        foreach (Consultant::with('user')->where('sponsor_id', $me->id)->where('status', 'active')->whereNotNull('user_id')->get() as $c) {
            $out[$c->user_id] = $c->name." [{$c->code}] (incaricato)";
        }

        return $out;
    }

    /** Ordine per conto di altri (RF-A02): clienti assegnati all’incaricato e suoi incaricati diretti. */
    private function assertCanOrderFor(User $buyer, User $recipient): void
    {
        if (! config('lamess.order_for_others')) {
            throw new OrderException('L\'ordine per conto di altri non è attivo.');
        }
        $me = Consultant::where('user_id', $buyer->id)->where('status', 'active')->first();
        $ok = false;
        if ($me !== null) {
            $ok = Customer::where('user_id', $recipient->id)->where('assigned_consultant_id', $me->id)->exists()
                || Consultant::where('user_id', $recipient->id)->where('sponsor_id', $me->id)->where('status', 'active')->exists();
        }
        if (! $ok) {
            throw new OrderException('Puoi ordinare solo per i tuoi clienti o per gli incaricati che hai sponsorizzato direttamente.');
        }
    }

    /** Conferma i movimenti in attesa (spostandoli nel mese del pagamento) oppure li crea. */
    private function confirmMovements(Order $order, ?Consultant $beneficiary, Period $period, DateTimeImmutable $at): void
    {
        $pending = PvMovement::where('order_id', $order->id)->where('status', 'pending_payment')->get();
        if ($pending->isEmpty()) {
            $this->createMovements($order, $beneficiary, $period, $at, 'confirmed');

            return;
        }
        foreach ($pending as $m) {
            $m->update(['period_id' => $period->id, 'event_at' => $at, 'status' => 'confirmed']);
        }
    }
}
