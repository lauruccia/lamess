<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Billing\InvoiceService;
use App\Domain\Customers\AddressCheck;
use App\Domain\Customers\BillingData;
use App\Domain\Customers\ShippingAddressBook;
use App\Domain\Engine\Support\Num;
use App\Domain\Orders\CartPricer;
use App\Domain\Orders\KMoneyApiProvider;
use App\Domain\Orders\KMoneyProvider;
use App\Domain\Orders\MixBox;
use App\Domain\Orders\OrderException;
use App\Domain\Orders\OrderService;
use App\Domain\Orders\PaymentProvider;
use App\Domain\Orders\PendingCart;
use App\Domain\Orders\PricedCart;
use App\Domain\Orders\ReturnRequestService;
use App\Domain\Orders\StripeCheckoutProvider;
use App\Domain\Orders\StripeWebhook;
use App\Domain\Subscriptions\SubscriptionService;
use App\Domain\Wallet\TascaPurchase;
use App\Models\BundleRule;
use App\Models\Consultant;
use App\Models\CreditNote;
use App\Models\Discount;
use App\Models\KMoneyLink;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Profile;
use App\Models\ShippingAddress;
use App\Models\Subscription;
use App\Models\User;
use App\Support\ItalianProvinces;
use App\Support\Money;
use App\Support\ShopAccess;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/** Negozio: catalogo, scheda prodotto, carrello (in sessione), sconti, checkout, ordini e documenti dell'utente. */
class ShopController extends Controller
{
    private const COUNTRY = 'IT';

    /** Nazione di spedizione scelta nel checkout (in sessione): decide tariffa e prodotti vendibili. Senza scelta o se non aperta: Italia. */
    private function country(Request $r): string
    {
        $c = strtoupper((string) $r->session()->get('checkout_country', $r->user()?->profile?->country_code ?: self::COUNTRY));

        return in_array($c, (array) config('lamess.shop_countries'), true) ? $c : self::COUNTRY;
    }

    /** Righe per pagina nella vista a griglia: i prodotti per pagina sono sempre colonne × righe, così non resta una riga a metà. */
    private const GRID_ROWS = 4;

    /** Righe tra cui il cliente può scegliere («Per pagina»). */
    private const GRID_ROW_OPTIONS = [3, 4, 6, 8];

    private const LIST_PER_PAGE = 10;

    private const COLS_MIN = 3;

    private const COLS_MAX = 6;

    private const SORTS = [
        'consigliati' => 'Consigliati', 'novita' => 'Novità', 'prezzo-asc' => 'Prezzo: dal più basso', 'prezzo-desc' => 'Prezzo: dal più alto', 'nome' => 'Nome A-Z', 'kmoney' => 'KMoney: % più alta',
    ];

    /** Filtro «KMoney» del negozio: soglia minima della % pagabile in KMoney => etichetta. */
    private const KMONEY_FILTERS = [1 => 'Pagabili in KMoney', 25 => 'Almeno 25%', 50 => 'Almeno 50%', 75 => 'Almeno 75%', 100 => 'Solo 100% in KMoney'];

    /** @return array<int,int> */
    private function cart(Request $r): array
    {
        return array_filter((array) $r->session()->get('cart', []), fn ($q) => $q > 0);
    }

    /** @return array<int,array<int,int>> ordine multiplo: user_id destinatario => [product_id => qty] */
    private function others(Request $r): array
    {
        $out = [];
        foreach ((array) $r->session()->get('cart_others', []) as $uid => $lines) {
            $lines = array_filter((array) $lines, fn ($q) => $q > 0);
            if ($lines !== []) {
                $out[(int) $uid] = $lines;
            }
        }

        return $out;
    }

    /** Box componibili nel carrello: «me:{id}» / «{id destinatario}:{id}» => [id scatola => scatole]. @return array<string,array<int,int>> */
    private function mixes(Request $r): array
    {
        $out = [];
        foreach ((array) $r->session()->get('cart_mix', []) as $key => $mix) {
            if (($mix = MixBox::normalize($mix)) !== []) {
                $out[(string) $key] = $mix;
            }
        }

        return $out;
    }

    /** Composizioni delle box nel carrello in una riga di testo, per chiave di riga. @return array<string,string> */
    private function mixTexts(Request $r, Collection $products): array
    {
        $out = [];
        foreach ($this->mixes($r) as $key => $mix) {
            $p = $products[(int) explode(':', $key)[1]] ?? null;
            if ($p !== null && $p->isMix() && ($text = MixBox::summary(MixBox::snapshot($mix, $p->mixChoiceProducts()))) !== null) {
                $out[$key] = $text;
            }
        }

        return $out;
    }

    /** @return list<string> */
    private function codes(Request $r): array
    {
        return array_values(array_filter((array) $r->session()->get('cart_codes', []), 'is_string'));
    }

    /** Prodotti ancora acquistabili. Quelli nascosti o spariti dopo l'inserimento nel carrello vengono tolti. */
    private function sellableProducts(Request $r): Collection
    {
        $ids = array_unique(array_merge(array_keys($this->cart($r)), ...array_map('array_keys', array_values($this->others($r)))));

        return Product::buyable()->with('parent')->whereIn('id', $ids)->get()->filter(fn (Product $p) => $p->sellableIn($this->country($r)))->keyBy('id');
    }

    /** Toglie dal carrello i prodotti non più in vendita e porta le quantità entro la giacenza. @return list<string> avvisi */
    private function tidyCart(Request $r): array
    {
        $products = $this->sellableProducts($r);
        $notes = [];
        $cart = [];
        foreach ($this->cart($r) as $pid => $q) {
            if (! isset($products[$pid])) {
                $notes[] = 'Un prodotto non è più disponibile ed è stato tolto dal carrello.';

                continue;
            }
            $cart[$pid] = $this->clampQty($products[$pid], $q, $notes);
        }
        $others = [];
        foreach ($this->others($r) as $uid => $lines) {
            foreach ($lines as $pid => $q) {
                if (isset($products[$pid])) {
                    $others[$uid][$pid] = $this->clampQty($products[$pid], $q, $notes);
                }
            }
        }
        // Box componibili: la composizione deve riempire esattamente le box della riga, con gusti ancora disponibili.
        $mixes = $this->mixes($r);
        $keep = [];
        foreach (['me' => $cart] + $others as $who => $lines) {
            foreach ($lines as $pid => $q) {
                if (! isset($products[$pid]) || ! $products[$pid]->isMix()) {
                    continue;
                }
                $key = "{$who}:{$pid}";
                if (MixBox::problem($products[$pid], $mixes[$key] ?? [], (int) $q) !== null) {
                    $notes[] = "«{$products[$pid]->name}»: la composizione della box non è più valida, componila di nuovo.";
                    if ($who === 'me') {
                        unset($cart[$pid]);
                    } else {
                        unset($others[$who][$pid]);
                    }

                    continue;
                }
                $keep[$key] = $mixes[$key];
            }
        }
        $r->session()->put('cart', $cart);
        $r->session()->put('cart_others', array_filter($others));
        $r->session()->put('cart_mix', $keep);

        return array_values(array_unique($notes));
    }

    /** @param  list<string>|null  $notes */
    private function clampQty(Product $p, int $qty, ?array &$notes = null): int
    {
        $max = min(99, $p->availableQty() ?? 99);
        if ($qty > $max && $notes !== null) {
            $notes[] = $max > 0 ? "«{$p->name}»: disponibili solo {$max} pezzi." : "«{$p->name}» è esaurito ed è stato tolto dal carrello.";
        }

        return max(0, min($qty, $max));
    }

    /** Nuova quantità di una riga dal carrello. Una box componibile non cambia quantità da qui (la composizione è legata alle box): si toglie o se ne aggiunge un'altra dalla sua pagina. */
    private function mixQty(Product $p, int $qty, int $current, array &$notes): int
    {
        if ($p->isMix() && $current > 0 && $qty !== $current) {
            $notes[] = "Per aggiungere un'altra «{$p->name}» componila dalla sua pagina; per toglierla usa «Rimuovi».";

            return $current;
        }

        return $this->clampQty($p, $qty, $notes);
    }

    private function priced(Request $r, ?Collection $products = null, bool $shippingWaived = false, bool $kmoneyPay = false): PricedCart
    {
        $products ??= $this->sellableProducts($r);
        $entries = [];
        foreach ($this->cart($r) as $pid => $q) {
            if (isset($products[$pid])) {
                $entries["me:{$pid}"] = ['product' => $products[$pid], 'qty' => $q];
            }
        }
        foreach ($this->others($r) as $uid => $lines) {
            foreach ($lines as $pid => $q) {
                if (isset($products[$pid])) {
                    $entries["{$uid}:{$pid}"] = ['product' => $products[$pid], 'qty' => $q];
                }
            }
        }

        return app(CartPricer::class)->price($entries, $r->user(), $this->codes($r), null, $this->country($r), $shippingWaived, $kmoneyPay);
    }

    /**
     * Quanto si può pagare con i compensi della Tasca per il carrello attuale (null se la Tasca non è disponibile per l'utente).
     *
     * @return array{usable: BigDecimal, single: array<string,mixed>, sub: array<string,mixed>}|null
     */
    private function tascaQuote(Request $r): ?array
    {
        if (! TascaPurchase::enabled()) {
            return null;
        }
        $usable = app(OrderService::class)->tascaUsableFor($r->user());
        // I compensi bloccati in un ordine rimasto in attesa si liberano appena si conferma: contano già adesso.
        $stale = PendingCart::pending($r);
        if ($stale !== null && $stale->status === 'pending_payment' && (float) $stale->tasca_used > 0) {
            $usable = $usable->plus(Num::of((string) $stale->tasca_used));
        }
        if (! $usable->isPositive()) {
            return null;
        }
        $tasca = app(TascaPurchase::class);
        $standard = $this->priced($r);
        $waived = $this->priced($r, null, true);
        $single = $tasca->plan($usable, $standard, $waived);
        if (! $single['amount']->isPositive()) {
            return null;
        }

        return ['usable' => $usable, 'single' => $single, 'sub' => $tasca->plan($usable, $waived)];
    }

    private function cartCount(Request $r): int
    {
        return array_sum($this->cart($r)) + array_sum(array_map('array_sum', $this->others($r)));
    }

    /** @return array<string,mixed> */
    private function cartViewData(Request $r): array
    {
        $cart = $this->cart($r);
        $products = $this->sellableProducts($r);
        $gifts = [];
        foreach (BundleRule::with('gift')->where('active', true)->get() as $rule) {
            $n = $rule->giftsFor((int) ($cart[$rule->trigger_product_id] ?? 0), now());
            if ($n > 0) {
                $gifts[] = ['name' => $rule->gift->name, 'qty' => $n];
            }
        }
        $others = $this->others($r);
        $user = $r->user();
        $recipients = $user ? app(OrderService::class)->recipientsFor($user) : [];

        return [
            'priced' => $this->priced($r, $products), 'gifts' => $gifts, 'others' => $others, 'recipients' => $recipients, 'codes' => $this->codes($r),
            'names' => User::whereIn('id', array_keys($others))->pluck('name', 'id'), 'count' => $this->cartCount($r), 'mixTexts' => $this->mixTexts($r, $products),
            'catalog' => $recipients ? Product::buyable()->orderBy('sort_order')->orderBy('name')->get() : collect(),
        ];
    }

    private function cartJson(Request $r, string $message = ''): JsonResponse
    {
        PendingCart::pending($r);
        $this->tidyCart($r);

        return response()->json(['count' => $this->cartCount($r), 'message' => $message, 'html' => view('site.shop.drawer', $this->cartViewData($r))->render()]);
    }

    /**
     * Le categorie che il cliente vede: principali con le loro sottocategorie, solo se attive (una sottocategoria sparisce
     * con la madre) e con almeno un prodotto in vetrina. `shop_count` è il numero di prodotti; per una principale include le figlie.
     *
     * @param  Collection<int,int>  $visibleIds
     * @return Collection<int,ProductCategory>
     */
    private function shopCategories(Collection $visibleIds): Collection
    {
        $counts = Product::whereIn('id', $visibleIds)->whereNotNull('category_id')->selectRaw('category_id, count(*) as n')->groupBy('category_id')->pluck('n', 'category_id');
        $active = ProductCategory::with('parent')->where('active', true)->inTreeOrder()->get()
            ->filter(fn (ProductCategory $c) => $c->parent_id === null || $c->parent?->active)
            ->each(fn (ProductCategory $c) => $c->setAttribute('shop_count', (int) ($counts[$c->id] ?? 0)));
        $subs = $active->filter(fn (ProductCategory $c) => $c->isSubcategory())->groupBy('parent_id');

        return $active->filter(fn (ProductCategory $c) => ! $c->isSubcategory())->each(function (ProductCategory $root) use ($subs): void {
            $kids = ($subs->get($root->id) ?? collect())->filter(fn (ProductCategory $k) => $k->shop_count > 0)->values();
            $root->setRelation('children', $kids);
            $root->setAttribute('shop_count', $root->shop_count + $kids->sum('shop_count'));
        })->filter(fn (ProductCategory $c) => $c->shop_count > 0)->values();
    }

    public function index(Request $r)
    {
        $visibleIds = Product::onShelf()->get(['id', 'countries', 'active', 'parent_id'])->filter(fn (Product $p) => $p->sellableIn(self::COUNTRY))->pluck('id');
        $query = Product::onShelf()->with(['category', 'variants'])->whereIn('id', $visibleIds);

        $categories = $this->shopCategories($visibleIds);
        $category = $categories->flatMap(fn (ProductCategory $c) => $c->children->prepend($c))->firstWhere('slug', (string) $r->query('categoria'));
        if ($category) {
            // Una categoria principale mostra anche i prodotti delle sue sottocategorie.
            $query->whereIn('category_id', $category->isSubcategory() ? [$category->id] : $category->children->pluck('id')->prepend($category->id)->all());
        }
        $navRoot = $category ? ($category->isSubcategory() ? $categories->firstWhere('id', $category->parent_id) : $category) : null;
        $term = trim((string) $r->query('q'));
        if ($term !== '') {
            $like = '%'.addcslashes($term, '%_\\').'%';
            $query->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('description', 'like', $like)->orWhere('sku', 'like', $like)
                ->orWhereHas('variants', fn ($v) => $v->where('sku', 'like', $like)->orWhere('variant_label', 'like', $like)));
        }
        // Filtro prezzo (IVA inclusa): net_price × (100 + IVA) equivale al prezzo lordo × 100.
        // Chi non è collegato (negozio «solo dopo l'accesso») non vede prezzi: niente filtro né ordinamento per prezzo, che li farebbero intuire.
        $prices = ShopAccess::canBuy();
        $min = $prices ? $this->priceFilter($r->query('prezzo_min')) : null;
        $max = $prices ? $this->priceFilter($r->query('prezzo_max')) : null;
        $grossExpr = 'net_price * (100 + vat_rate)';
        foreach ([[$min, '>='], [$max, '<=']] as [$bound, $op]) {
            if ($bound !== null) {
                $query->where(fn ($q) => $q->whereRaw("$grossExpr $op ?", [$bound * 100])
                    ->orWhereHas('variants', fn ($v) => $v->whereRaw("$grossExpr $op ?", [$bound * 100])));
            }
        }
        $kmoneyMin = array_key_exists((int) $r->query('kmoney'), self::KMONEY_FILTERS) ? (int) $r->query('kmoney') : null;
        if ($kmoneyMin !== null) {
            $query->where('kmoney_percent', '>=', $kmoneyMin);
        }
        $kmoneyAvailable = $kmoneyMin !== null || Product::whereIn('id', $visibleIds)->where('kmoney_percent', '>', 0)->exists();
        $bounds = Product::whereIn('id', $visibleIds)->selectRaw("min($grossExpr) as lo, max($grossExpr) as hi")->first();
        $priceBounds = $prices && $bounds && $bounds->hi !== null && $bounds->lo != $bounds->hi ? [(int) floor($bounds->lo / 100), (int) ceil($bounds->hi / 100)] : null;
        $sorts = $prices ? self::SORTS : array_filter(self::SORTS, fn (string $key) => ! str_starts_with($key, 'prezzo'), ARRAY_FILTER_USE_KEY);
        $sort = array_key_exists((string) $r->query('ordina'), $sorts) ? (string) $r->query('ordina') : 'consigliati';
        match ($sort) {
            'novita' => $query->orderByDesc('id'),
            'prezzo-asc' => $query->orderByRaw('net_price * (100 + vat_rate) asc'),
            'prezzo-desc' => $query->orderByRaw('net_price * (100 + vat_rate) desc'),
            'nome' => $query->orderBy('name'),
            'kmoney' => $query->orderByDesc('kmoney_percent')->orderByDesc('featured')->orderBy('sort_order')->orderBy('name'),
            default => $query->orderByDesc('featured')->orderBy('sort_order')->orderBy('name'),
        };

        // Vista scelta dal cliente (griglia 3–6 colonne o elenco): resta ricordata in un cookie.
        $cols = max(self::COLS_MIN, min(self::COLS_MAX, (int) ($r->query('colonne') ?? $r->cookie('shop_cols') ?? self::COLS_MIN)));
        $requestedView = (string) ($r->query('vista') ?? $r->cookie('shop_view') ?? 'griglia');
        $view = $requestedView === 'elenco' ? 'elenco' : 'griglia';
        if ($r->query->has('colonne')) {
            cookie()->queue('shop_cols', (string) $cols, 60 * 24 * 365);
        }
        if ($r->query->has('vista')) {
            cookie()->queue('shop_view', $view, 60 * 24 * 365);
        }
        // Prodotti per pagina: in griglia sempre un multiplo delle colonne (3, 4, 6 o 8 righe piene); in elenco 10, 20 o 40.
        $perPageOptions = $view === 'elenco' ? [10, 20, 40] : array_map(fn (int $rows) => $cols * $rows, self::GRID_ROW_OPTIONS);
        $perPage = (int) $r->query('perpagina');
        if (! in_array($perPage, $perPageOptions, true)) {
            $perPage = $view === 'elenco' ? self::LIST_PER_PAGE : $cols * self::GRID_ROWS;
        }

        $page = $query->paginate($perPage)->withQueryString();
        $r->attributes->set('analytics.results', $page->total());   // per le statistiche: ricerche senza risultati

        return view('site.shop.index', [
            'products' => $page, 'cols' => $cols, 'view' => $view, 'perPage' => $perPage, 'perPageOptions' => $perPageOptions, 'categories' => $categories, 'category' => $category, 'navRoot' => $navRoot,
            'term' => $term, 'sort' => $sort, 'sorts' => $sorts, 'showPrices' => $prices, 'totalVisible' => $visibleIds->count(),
            'priceMin' => $min, 'priceMax' => $max, 'priceBounds' => $priceBounds,
            'kmoneyMin' => $kmoneyMin, 'kmoneyFilters' => self::KMONEY_FILTERS, 'kmoneyAvailable' => $kmoneyAvailable,
            'shippingPromo' => $prices ? $this->shippingPromo() : null,
        ]);
    }

    /** Valore del filtro prezzo: numero positivo (anche con la virgola) oppure null. */
    private function priceFilter(mixed $value): ?float
    {
        $v = str_replace(',', '.', trim((string) $value));

        return is_numeric($v) && (float) $v >= 0 && (float) $v < 100000 ? round((float) $v, 2) : null;
    }

    /** Soglia di spedizione gratuita più bassa tra gli sconti automatici attivi, per la fascia in cima al negozio. */
    private function shippingPromo(): ?string
    {
        $d = Discount::whereNull('code')->where('active', true)->where('type', Discount::FREE_SHIPPING)->whereNotNull('min_subtotal')->where('applies_to', 'all')->whereNull('min_qty')->get()
            ->filter(fn (Discount $x) => $x->isWithinDates(now()) && $x->audience === 'all')->sortBy('min_subtotal')->first();

        return $d ? Money::eur($d->min_subtotal) : null;
    }

    public function show(Request $r, string $slug)
    {
        $found = Product::with('parent')->where('slug', $slug)->first();
        // Il link di una variante porta alla pagina del prodotto principale, con quella variante già scelta.
        if ($found?->parent_id !== null && $found->parent) {
            return redirect($found->shopUrl());
        }
        $product = Product::onShelf()->with(['category.parent', 'variants'])->where('slug', $slug)->first();
        abort_unless($product && $product->sellableIn(self::COUNTRY), 404);

        $variants = $product->sellableVariants();
        $chosen = $variants->firstWhere('id', (int) $r->query('variante')) ?? $variants->first(fn (Product $v) => ! $v->isSoldOut()) ?? $variants->first();

        $related = Product::onShelf()->with('variants')->where('id', '!=', $product->id)
            ->when($product->category_id, fn ($q) => $q->where('category_id', $product->category_id))
            ->orderByDesc('featured')->orderBy('sort_order')->limit(8)->get()->filter(fn (Product $p) => $p->sellableIn(self::COUNTRY))->take(4);

        return view('site.shop.show', ['product' => $product, 'variants' => $variants, 'chosen' => $chosen, 'related' => $related, 'offers' => ShopAccess::canBuy() ? $this->offersFor($product) : [], 'shippingPromo' => ShopAccess::canBuy() ? $this->shippingPromo() : null, 'showPrices' => ShopAccess::canBuy()]);
    }

    /**
     * Offerte automatiche che toccano questo prodotto, in parole semplici (es. «Da 3 pezzi: −10%»).
     *
     * @return list<string>
     */
    private function offersFor(Product $p): array
    {
        $out = [];
        foreach (Discount::whereNull('code')->where('active', true)->where('audience', 'all')->get() as $d) {
            if (! $d->isWithinDates(now()) || $d->type === Discount::FREE_SHIPPING) {
                continue;
            }
            $applies = match ($d->applies_to) {
                'products' => in_array($p->id, array_map('intval', (array) $d->product_ids), true),
                'categories' => $p->category_id !== null && in_array((int) $p->category_id, ProductCategory::withChildIds((array) $d->category_ids), true),
                default => true,
            };
            if (! $applies) {
                continue;
            }
            $pct = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', ''), '0'), ',');
            if ($d->type === Discount::TIERED) {
                foreach (collect((array) $d->tiers)->sortBy('min_qty') as $t) {
                    $out[] = 'Da '.(int) ($t['min_qty'] ?? 0).' pezzi: −'.$pct($t['percent'] ?? 0).'%';
                }
            } else {
                $cond = collect([$d->min_qty ? 'da '.$d->min_qty.' pezzi' : null, $d->min_subtotal ? 'spendendo almeno € '.Money::eur($d->min_subtotal) : null])->filter()->implode(', ');
                $out[] = ($d->type === Discount::PERCENT ? '−'.$pct($d->value).'%' : '−€ '.Money::eur($d->value)).($cond !== '' ? ' '.$cond : '');
            }
        }

        return array_values(array_unique($out));
    }

    /** Immagini del negozio: si servono da /media/… perché su cPanel senza terminale non si può creare il collegamento «storage». */
    public function media(Request $request, string $path)
    {
        abort_unless(str_starts_with($path, 'shop/') && ! str_contains($path, '..') && preg_match('/\.(jpe?g|png|webp)$/i', $path) === 1, 404);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($path), 404);

        $response = $disk->response($path, null, ['Cache-Control' => 'public, max-age=2592000']);
        $response->setEtag(md5($path.'|'.$disk->lastModified($path).'|'.$disk->size($path)));
        $response->setLastModified(\DateTimeImmutable::createFromFormat('U', (string) $disk->lastModified($path)) ?: null);
        $response->isNotModified($request);   // se il browser ha già l'immagine risponde 304, senza rinviare i byte

        return $response;
    }

    public function add(Request $r)
    {
        $d = $r->validate(['product_id' => 'required|exists:products,id', 'qty' => 'required|integer|min:1|max:99']);
        PendingCart::pending($r); // se l'ordine precedente è ormai pagato, il carrello riparte vuoto
        $product = Product::buyable()->find($d['product_id']);
        if ($product === null || ! $product->sellableIn(self::COUNTRY)) {
            $why = Product::find($d['product_id'])?->hasVariants() ? 'Scegli prima una variante (formato, taglia, colore…).' : 'Prodotto non disponibile.';

            return $r->expectsJson() ? response()->json(['message' => $why], 422) : redirect('/negozio')->withErrors(['order' => $why]);
        }
        $cart = $this->cart($r);
        $notes = [];
        // Box componibile: arriva con la composizione scelta, che si somma a quella delle box uguali già nel carrello.
        if ($product->isMix()) {
            $mix = MixBox::normalize($r->input('mix', []));
            if (($why = MixBox::problem($product, $mix, (int) $d['qty'])) !== null) {
                return $r->expectsJson() ? response()->json(['message' => $why], 422) : back()->withInput()->withErrors(['order' => $why]);
            }
            $mixes = $this->mixes($r);
            $mixes["me:{$product->id}"] = MixBox::merge($mixes["me:{$product->id}"] ?? [], $mix);
            $r->session()->put('cart_mix', $mixes);
        }
        $want = ($cart[$product->id] ?? 0) + (int) $d['qty'];
        $cart[$product->id] = $this->clampQty($product, $want, $notes);
        if ($cart[$product->id] <= 0) {
            unset($cart[$product->id]);
        }
        $r->session()->put('cart', $cart);
        $message = $notes[0] ?? "«{$product->name}» aggiunto al carrello.";

        return $r->expectsJson() ? $this->cartJson($r, $message) : redirect('/carrello')->with('status', $message);
    }

    public function addForOther(Request $r, OrderService $orders)
    {
        $d = $r->validate(['recipient_id' => 'required|integer', 'product_id' => 'required|exists:products,id', 'qty' => 'required|integer|min:1|max:99']);
        abort_unless(array_key_exists((int) $d['recipient_id'], $orders->recipientsFor($r->user())), 403);
        $product = Product::buyable()->findOrFail($d['product_id']);
        if ($product->isMix()) {
            return redirect('/carrello')->withErrors(['order' => 'Le box da comporre (es. le box miste) si ordinano dalla loro pagina, solo per sé.']);
        }
        $others = $this->others($r);
        $others[(int) $d['recipient_id']][$product->id] = $this->clampQty($product, ($others[(int) $d['recipient_id']][$product->id] ?? 0) + (int) $d['qty']);
        $r->session()->put('cart_others', $others);

        return redirect('/carrello')->with('status', 'Aggiunto all\'ordine per conto di altri.');
    }

    public function update(Request $r)
    {
        $products = $this->sellableProducts($r);
        $notes = [];
        $others = [];
        $was = $this->others($r);
        foreach ((array) $r->input('qty_others', []) as $uid => $lines) {
            foreach ((array) $lines as $pid => $q) {
                if ((int) $q > 0 && isset($products[(int) $pid])) {
                    $others[(int) $uid][(int) $pid] = $this->mixQty($products[(int) $pid], (int) $q, $was[(int) $uid][(int) $pid] ?? 0, $notes);
                }
            }
        }
        $r->session()->put('cart_others', $others);
        $cart = [];
        $before = $this->cart($r);
        foreach ((array) $r->input('qty', []) as $pid => $q) {
            if ((int) $q > 0 && isset($products[(int) $pid])) {
                $cart[(int) $pid] = $this->mixQty($products[(int) $pid], (int) $q, $before[(int) $pid] ?? 0, $notes);
            }
        }
        $r->session()->put('cart', $cart);
        $this->tidyCart($r);

        return redirect('/carrello')->with('status', $notes[0] ?? null);
    }

    /** Cambia la quantità di una riga dal carrello a cassetto (0 = rimuovi). */
    public function line(Request $r): JsonResponse
    {
        $d = $r->validate(['product_id' => 'required|integer', 'qty' => 'required|integer|min:0|max:99', 'for' => 'nullable|integer']);
        $product = Product::buyable()->find($d['product_id']);
        $notes = [];
        if (! empty($d['for'])) {
            $others = $this->others($r);
            $q = $product && (int) $d['qty'] > 0 ? $this->mixQty($product, (int) $d['qty'], $others[(int) $d['for']][$d['product_id']] ?? 0, $notes) : 0;
            if ($q > 0) {
                $others[(int) $d['for']][$d['product_id']] = $q;
            } else {
                unset($others[(int) $d['for']][$d['product_id']]);
            }
            $r->session()->put('cart_others', $others);
        } else {
            $cart = $this->cart($r);
            $q = $product && (int) $d['qty'] > 0 ? $this->mixQty($product, (int) $d['qty'], $cart[(int) $d['product_id']] ?? 0, $notes) : 0;
            if ($q > 0) {
                $cart[(int) $d['product_id']] = $q;
            } else {
                unset($cart[(int) $d['product_id']]);
            }
            $r->session()->put('cart', $cart);
        }

        return $this->cartJson($r, $notes[0] ?? '');
    }

    public function mini(Request $r): JsonResponse
    {
        return $this->cartJson($r);
    }

    public function applyCode(Request $r)
    {
        $d = $r->validate(['code' => 'required|string|max:40'], ['required' => 'Scrivi il codice sconto.']);
        $code = strtoupper(preg_replace('/\s+/', '', $d['code']));
        $codes = $this->codes($r);
        $this->tidyCart($r);
        $trial = array_values(array_unique(array_merge($codes, [$code])));
        $entries = [];
        foreach ($this->sellableProducts($r) as $p) {
            $entries["x:{$p->id}"] = ['product' => $p, 'qty' => max(1, $this->cart($r)[$p->id] ?? 1)];
        }
        $priced = app(CartPricer::class)->price($entries, $r->user(), $trial, null, $this->country($r));
        $why = $priced->messages[$code] ?? null;
        if ($why !== null && ! str_starts_with($why, 'Non applicato:')) {
            return back()->withInput()->withErrors(['code' => $why]);
        }
        $r->session()->put('cart_codes', $trial);

        return back()->with('status', $why ?? "Codice {$code} applicato.");
    }

    public function removeCode(Request $r)
    {
        $code = strtoupper((string) $r->input('code'));
        $r->session()->put('cart_codes', array_values(array_diff($this->codes($r), [$code])));

        return back()->with('status', 'Codice rimosso.');
    }

    public function cartView(Request $r)
    {
        $pendingOrder = PendingCart::pending($r);
        $notes = $this->tidyCart($r);
        $data = $this->cartViewData($r);
        // Un codice che nel frattempo non vale più (scaduto, esaurito…) si toglie e si avvisa.
        $kept = [];
        foreach ($this->codes($r) as $c) {
            if (isset($data['priced']->messages[$c]) && ! str_starts_with($data['priced']->messages[$c], 'Non applicato:')) {
                $notes[] = "Codice {$c}: ".$data['priced']->messages[$c];
            } else {
                $kept[] = $c;
            }
        }
        if ($kept !== $this->codes($r)) {
            $r->session()->put('cart_codes', $kept);
            $data = $this->cartViewData($r);
        }

        return view('site.shop.cart', $data + ['notes' => $notes, 'pendingOrder' => $pendingOrder]);
    }

    /** Passi del checkout, ognuno su una pagina propria: numero => [indirizzo, titolo]. */
    public const STEPS = [
        1 => ['/area/checkout', 'Fatturazione'],
        2 => ['/area/checkout/spedizione', 'Spedizione'],
        3 => ['/area/checkout/pagamento', 'Pagamento e consegna'],
        4 => ['/area/checkout/riepilogo', 'Riepilogo e conferma'],
    ];

    public function checkoutForm(Request $r)
    {
        if ($r->boolean('nuovo')) {
            $r->session()->forget(self::DRAFT);
        }

        return $this->checkoutStep($r, 1);
    }

    public function checkoutShipping(Request $r)
    {
        return $this->checkoutStep($r, 2);
    }

    public function checkoutPayment(Request $r)
    {
        return $this->checkoutStep($r, 3);
    }

    public function checkoutReview(Request $r)
    {
        return $this->checkoutStep($r, 4);
    }

    /** Il modulo messo da parte finora (tutti i passi), senza i campi che non si portano avanti. */
    private function draft(Request $r): array
    {
        return (array) $r->session()->get(self::DRAFT, []);
    }

    private function checkoutStep(Request $r, int $step)
    {
        PendingCart::pending($r);
        $this->tidyCart($r);
        if ($this->cart($r) === [] && $this->others($r) === []) {
            return redirect('/negozio');
        }
        $u = $r->user()->load('profile');
        $saved = $u->profile;
        $draft = $this->draft($r);
        $cadences = Subscription::offeredCadences();
        // Si arriva a un passo solo dopo aver completato i precedenti.
        if ($step >= 2 && ($missing = BillingData::missing($saved)) !== []) {
            return redirect(self::STEPS[1][0])->withErrors($missing);
        }
        if ($step >= 4 && (blank($draft['payment_method'] ?? null) || ($cadences !== [] && blank($draft['subscribe'] ?? null)))) {
            return redirect(self::STEPS[3][0])->withErrors(['order' => 'Scegli come vuoi pagare e come vuoi riceverla per proseguire.']);
        }
        // Dati del cliente già registrato: se nel profilo manca il nome, si parte da quello dell'account (senza salvare nulla).
        $profile = $u->profile ?? new Profile(['type' => 'private']);
        if (blank($profile->first_name) && blank($profile->last_name) && blank($profile->company_name) && filled($u->name)) {
            $parts = preg_split('/\s+/', trim($u->name));
            $profile->last_name = count($parts) > 1 ? array_pop($parts) : null;
            $profile->first_name = implode(' ', $parts);
        }

        $book = app(ShippingAddressBook::class);
        // Il modulo già compilato nei passi precedenti (o al ritorno da KMoney / dal salvataggio dei dati) si ritrova com'era.
        if ($draft !== [] && ! $r->session()->hasOldInput()) {
            $r->session()->now('_old_input', $draft);
        }
        $addresses = $book->list($u);
        $tasca = $this->tascaQuote($r);
        $hidden = [];
        $review = [];
        if ($step === 4) {
            // Il passo finale reinvia in un colpo solo quanto scelto prima; i dati di fatturazione salvati nel profilo hanno la precedenza.
            $locked = BillingData::lockedData($saved);
            foreach (array_merge($draft, array_filter($locked, fn ($v) => $v !== null)) as $k => $v) {
                if (is_scalar($v) && ! in_array($k, ['privacy', '_step', '_token'], true)) {
                    $hidden[$k] = (string) $v;
                }
            }
            $review = $this->review($u, $saved, $draft, $addresses, $tasca);
        }

        return view('site.shop.checkout', ['step' => $step, 'hidden' => $hidden, 'review' => $review, 'billingMissing' => BillingData::missing($saved), 'addressLocked' => BillingData::addressLocked($saved), 'kmoneyNeedsLink' => $this->kmoneyNotLinked($r), 'addresses' => $addresses, 'maxAddresses' => $book->max(), 'profile' => $profile, 'user' => $u, 'priced' => $this->priced($r), 'mixTexts' => $this->mixTexts($r, $this->sellableProducts($r)), 'pricedSub' => $this->priced($r, null, true), 'pricedKm' => $this->priced($r, null, false, true), 'codes' => $this->codes($r), 'count' => $this->cartCount($r), 'kmoneyEnabled' => app(OrderService::class)->kmoneyEnabled(), 'kmoneyConnectable' => app(KMoneyProvider::class) instanceof KMoneyApiProvider, 'kmoneyRegisterUrl' => $this->kmoneyRegisterUrl(), 'methods' => app(OrderService::class)->enabledMethods(), 'pendingOrder' => PendingCart::pending($r), 'country' => $this->country($r), 'countries' => $this->openCountries(), 'cadences' => $cadences, 'tasca' => $tasca, 'tascaOn' => $tasca !== null && ($draft['use_tasca'] ?? '0') === '1' && ($draft['payment_method'] ?? '') !== 'kmoney', 'tascaBonus' => TascaPurchase::bonusPercent()]);
    }

    /**
     * Le scelte fatte nei passi precedenti, in parole, per il riepilogo finale.
     *
     * @param  array<string,mixed>  $draft
     * @param  iterable<mixed>  $addresses
     * @return array<string,string>
     */
    private function review(User $u, ?Profile $saved, array $draft, iterable $addresses, ?array $tasca = null): array
    {
        $name = $saved?->type === 'company' ? (string) $saved->company_name : trim($saved?->first_name.' '.$saved?->last_name);
        $ship = (string) ($draft['ship_to'] ?? 'billing');
        $shipText = 'Allo stesso indirizzo della fatturazione';
        if ($ship === 'new') {
            $shipText = trim(($draft['ship_recipient'] ?? '').' — '.($draft['ship_address'] ?? '').', '.($draft['ship_zip'] ?? '').' '.($draft['ship_city'] ?? ''), ' —,');
        } elseif (ctype_digit($ship)) {
            foreach ($addresses as $a) {
                if ((int) $a->id === (int) $ship) {
                    $shipText = trim(($a->recipient ? $a->recipient.' — ' : '').$a->address.', '.$a->zip.' '.$a->city);
                }
            }
        }
        $pay = ['card' => 'Carta di credito o debito', 'transfer' => 'Bonifico bancario', 'kmoney' => 'KMoney'][$draft['payment_method'] ?? ''] ?? '—';
        $tascaAll = $tasca !== null && ($draft['use_tasca'] ?? '0') === '1' && ($draft['payment_method'] ?? '') !== 'kmoney' && ($draft['subscribe'] ?? 'none') === 'none' && $tasca['single']['covers_all'];
        if ($tascaAll) {
            $pay = 'Compensi della Tasca';
        }
        $cad = Subscription::offeredCadences();
        $delivery = match ($draft['subscribe'] ?? 'none') {
            'monthly' => 'Abbonamento mensile', 'bimonthly' => 'Abbonamento bimestrale', default => 'Ordine singolo',
        };

        $rows = ['Fatturazione' => $name.' — '.$saved?->address.', '.$saved?->zip.' '.$saved?->city, 'Spedizione' => $shipText, 'Pagamento' => $pay, 'Consegna' => $cad === [] ? 'Ordine singolo' : $delivery];
        if ($tasca !== null && ($draft['use_tasca'] ?? '0') === '1' && ($draft['payment_method'] ?? '') !== 'kmoney') {
            $plan = ($draft['subscribe'] ?? 'none') === 'none' ? $tasca['single'] : $tasca['sub'];
            $rows['Compensi della Tasca'] = '€ '.Money::eur($plan['used']).' dalla Tasca = € '.Money::eur($plan['amount']).' di prodotti'.($plan['covers_all'] ? ' (ordine pagato per intero)' : '; il resto con '.mb_strtolower($pay));
        }

        return $rows;
    }

    /** «Avanti» dai passi 1-3: il passo si salva nel modulo messo da parte, si controlla e si passa al successivo. */
    public function checkoutAdvance(Request $r, int $step)
    {
        abort_unless(in_array($step, [1, 2, 3], true), 404);
        $this->keepDraft($r);
        $saved = $r->user()->profile;
        if ($step === 1 && ($missing = BillingData::missing($saved)) !== []) {
            return redirect(self::STEPS[1][0])->withErrors($missing + ['order' => 'Salva i dati di fatturazione per proseguire.']);
        }
        if ($step === 2) {
            $to = (string) $r->input('ship_to', 'billing');
            if ($to === 'new') {
                $err = [];
                foreach (['ship_address' => 'indirizzo', 'ship_city' => 'città', 'ship_zip' => 'CAP'] as $f => $label) {
                    if (blank($r->input($f))) {
                        $err[$f] = "Per la spedizione serve: {$label}.";
                    }
                }
                if (! isset($err['ship_address']) && ($problem = AddressCheck::problem((string) $r->input('ship_address'))) !== null) {
                    $err['ship_address'] = $problem;
                }
                if ($err !== []) {
                    return redirect(self::STEPS[2][0])->withErrors($err);
                }
            } elseif (ctype_digit($to)) {
                $savedAddress = ShippingAddress::where('user_id', $r->user()->id)->find((int) $to);
                if ($savedAddress === null) {
                    return redirect(self::STEPS[2][0])->withErrors(['ship_to' => 'Indirizzo di spedizione non trovato.']);
                }
                if (($problem = AddressCheck::problem($savedAddress->address)) !== null) {
                    return redirect(self::STEPS[2][0])->withErrors(['ship_to' => 'L\'indirizzo salvato «'.($savedAddress->label ?: $savedAddress->address).'» non è completo. '.$problem.' Correggilo in «I miei dati» oppure scegli un altro indirizzo.']);
                }
            }
            if ($to === 'billing' && ($problem = AddressCheck::problem((string) $saved?->address)) !== null) {
                return redirect(self::STEPS[2][0])->withErrors(['ship_to' => 'Spediamo allo stesso indirizzo della fatturazione, ma non è completo. '.$problem.' Correggilo nei dati di fatturazione oppure scegli «Un nuovo indirizzo».']);
            }
        }
        if ($step === 3) {
            $cadences = Subscription::offeredCadences();
            $err = [];
            // Se i compensi coprono tutto l'ordine singolo gli altri metodi non si mostrano: il metodo di riserva è carta o bonifico.
            if ($r->input('use_tasca') === '1' && ! in_array($r->input('subscribe', 'none'), array_keys($cadences), true) && ($quote = $this->tascaQuote($r)) !== null && $quote['single']['covers_all']) {
                $enabled = app(OrderService::class)->enabledMethods();
                $fallback = collect(['card', 'transfer'])->first(fn ($m) => $enabled[$m] ?? false);
                if ($fallback !== null && (blank($r->input('payment_method')) || $r->input('payment_method') === 'kmoney')) {
                    $r->merge(['payment_method' => $fallback]);
                    $this->keepDraft($r);
                }
            }
            if (! ($r->input('payment_method') && (app(OrderService::class)->enabledMethods()[$r->input('payment_method')] ?? false))) {
                $err['payment_method'] = 'Scegli come vuoi pagare.';
            }
            if ($cadences !== [] && ! in_array($r->input('subscribe'), ['none', ...array_keys($cadences)], true)) {
                $err['subscribe'] = 'Scegli come vuoi riceverla.';
            }
            if ($err !== []) {
                return redirect(self::STEPS[3][0])->withErrors($err);
            }
            if ($r->input('use_tasca') === '1' && $r->input('payment_method') !== 'kmoney' && $this->tascaQuote($r) === null) {
                $r->session()->put(self::DRAFT, array_merge($this->draft($r), ['use_tasca' => '0']));

                return redirect(self::STEPS[3][0])->withErrors(['order' => 'Al momento non ci sono compensi della Tasca utilizzabili per questo carrello.']);
            }
            if ($r->input('payment_method') === 'kmoney') {
                $r->session()->put(self::DRAFT, array_merge($this->draft($r), ['use_tasca' => '0']));
            }
            if ($r->input('payment_method') === 'kmoney' && $this->kmoneyNotLinked($r, ($r->input('subscribe') ?: 'none') !== 'none')) {
                return redirect(self::STEPS[3][0])->withErrors(['order' => 'Per pagare con KMoney collega il tuo conto.'])
                    ->with('kmoney_unlinked', ['connect' => url('/area/kmoney/collega'), 'register' => $this->kmoneyRegisterUrl()]);
            }
        }

        return redirect(self::STEPS[$step + 1][0]);
    }

    /** @return array<string,string> codice => nome delle nazioni aperte nello shop */
    private function openCountries(): array
    {
        $names = (array) config('lamess.country_names');

        return collect((array) config('lamess.shop_countries'))->mapWithKeys(fn ($c) => [$c => $names[$c] ?? $c])->all();
    }

    /**
     * Cambio nazione nel checkout: ricalcola spedizione e prodotti vendibili senza perdere quanto già scritto nel modulo.
     * La nazione è quella dell'indirizzo salvato scelto, oppure quella indicata per fatturazione/nuovo indirizzo.
     */
    public function checkoutCountry(Request $r)
    {
        $this->keepDraft($r);
        $all = $this->draft($r);
        $to = (string) ($all['ship_to'] ?? 'billing');
        if (ctype_digit($to)) {
            $c = ShippingAddress::where('user_id', $r->user()->id)->find((int) $to)?->country_code;
        } else {
            $c = $to === 'new' ? ($all['ship_country'] ?? null) : ($all['country'] ?? null);
        }
        $country = app(ShippingAddressBook::class)->country($c);
        // La nazione di fatturazione è l'unico dato bloccato che si cambia dal checkout (es. cliente dai Paesi Bassi registrata come Italia): si salva nel profilo.
        $profile = $r->user()->profile;
        if ($to === 'billing' && $profile !== null && BillingData::addressLocked($profile) && filled($all['country'] ?? null) && $country === strtoupper((string) $all['country']) && $country !== ($profile->country_code ?: 'IT')) {
            $profile->update(['country_code' => $country]);
        }
        $r->session()->put('checkout_country', $country);
        $step = (int) $r->input('_step', 1);

        return redirect((self::STEPS[$step] ?? self::STEPS[1])[0]);
    }

    /** Chiave di sessione con il modulo del checkout messo da parte mentre il cliente esce (salva dati, collega KMoney). */
    private const DRAFT = 'checkout_draft';

    private function keepDraft(Request $r): void
    {
        $r->session()->put(self::DRAFT, array_merge($this->draft($r), $r->except(['_token', '_step', 'privacy'])));
    }

    /**
     * «Salva i dati»: i dati di fatturazione vanno nel profilo prima di poter confermare l'ordine.
     * Se l'indirizzo è già salvato non si cambia da qui (si cambia da «I miei dati»).
     */
    public function saveBilling(Request $r)
    {
        ItalianProvinces::applyTo($r);
        $d = $r->validate([
            'type' => 'required|in:private,company',
            'first_name' => [Rule::requiredIf(fn () => $r->input('type') === 'private')], 'last_name' => [Rule::requiredIf(fn () => $r->input('type') === 'private')],
            'company_name' => [Rule::requiredIf(fn () => $r->input('type') === 'company')], 'vat_number' => [Rule::requiredIf(fn () => $r->input('type') === 'company')],
            'tax_code' => [Rule::requiredIf(fn () => ($r->input('country') ?: 'IT') === 'IT')], 'phone' => 'required',
            'sdi_code' => 'nullable', 'pec' => 'nullable|email',
            'address' => 'required', 'city' => 'required', 'zip' => 'required', 'province' => 'nullable', 'country' => 'nullable|string|size:2',
        ], SiteController::MESSAGES, SiteController::ATTRIBUTES + ['tax_code' => 'codice fiscale', 'phone' => 'telefono', 'address' => 'indirizzo di fatturazione', 'city' => 'città', 'zip' => 'CAP']);
        $profile = $r->user()->profile ?? new Profile(['user_id' => $r->user()->id]);
        if (BillingData::missing($profile) === []) {
            $this->keepDraft($r);

            return redirect(self::STEPS[2][0])->with('status', 'I dati di fatturazione sono già quelli della tua registrazione: per modificarli vai su «I miei dati».');
        }
        if (BillingData::addressLocked($profile)) {
            $d = array_merge($d, array_intersect_key(BillingData::lockedAddress($profile), array_flip(BillingData::ADDRESS)));
        } else {
            $d['country_code'] = in_array($d['country'] ?? 'IT', array_keys((array) config('lamess.country_names')), true) ? ($d['country'] ?? 'IT') : 'IT';
        }
        unset($d['country']);
        $profile->fill(array_map(fn ($v) => $v === '' ? null : $v, $d))->save();
        $missing = BillingData::missing($profile);
        if ($missing !== []) {
            $this->keepDraft($r);

            return redirect('/area/checkout')->withErrors($missing);
        }
        $this->keepDraft($r);

        return redirect(self::STEPS[2][0])->with('status', 'Dati di fatturazione salvati.');
    }

    /** Il cliente esce per collegare KMoney: il modulo resta in sessione e al ritorno ritrova tutto com'era. */
    public function checkoutConnectKMoney(Request $r)
    {
        $this->keepDraft($r);

        return redirect('/area/kmoney/collega');
    }

    /**
     * Con il driver reale: il cliente non ha ancora collegato il conto KMoney, o gli manca il mandato di pagamento dove serve.
     * Il mandato serve sempre per un abbonamento; per l'ordine singolo basta il conto collegato, se il portale può
     * far confermare il pagamento su KMoney (chi ha scelto «preferisco confermare ogni volta»).
     */
    private function kmoneyNotLinked(Request $r, bool $subscription = true): bool
    {
        if (! app(KMoneyProvider::class) instanceof KMoneyApiProvider) {
            return false;
        }
        $link = KMoneyLink::where('user_id', $r->user()->id)->first();
        if ($link === null) {
            return true;
        }

        return $link->mandate_uuid === null && ($subscription || ! KMoneyApiProvider::confirmsEachPayment());
    }

    private function kmoneyRegisterUrl(): string
    {
        return (string) (config('lamess.kmoney.register_url') ?: 'https://kmoney.it/register');
    }

    public function checkout(Request $r, OrderService $orders, SubscriptionService $subs)
    {
        ItalianProvinces::applyTo($r);
        $d = $r->validate([
            'type' => 'required|in:private,company',
            // Dati obbligatori per la fattura: senza non si crea né l'ordine né l'abbonamento.
            'first_name' => [Rule::requiredIf(fn () => $r->input('type') === 'private')], 'last_name' => [Rule::requiredIf(fn () => $r->input('type') === 'private')],
            'company_name' => [Rule::requiredIf(fn () => $r->input('type') === 'company')], 'vat_number' => [Rule::requiredIf(fn () => $r->input('type') === 'company')],
            'tax_code' => [Rule::requiredIf(fn () => ($r->input('country') ?: 'IT') === 'IT')], 'phone' => 'required',
            'sdi_code' => 'nullable', 'pec' => 'nullable|email',
            'address' => 'required', 'city' => 'required', 'zip' => 'required', 'province' => 'nullable', 'country' => 'nullable|string|size:2',
            'payment_method' => 'required|in:card,transfer,kmoney', 'kmoney_rest' => 'nullable|in:card,transfer', 'use_tasca' => 'nullable|in:0,1', 'privacy' => 'accepted', 'subscribe' => [Subscription::offeredCadences() === [] ? 'nullable' : 'required', Rule::in(['none', ...array_keys(Subscription::offeredCadences())])],
        ], SiteController::MESSAGES, SiteController::ATTRIBUTES + ['tax_code' => 'codice fiscale', 'phone' => 'telefono', 'address' => 'indirizzo di fatturazione', 'city' => 'città', 'zip' => 'CAP', 'payment_method' => 'metodo di pagamento', 'subscribe' => 'modalità di consegna']);
        // I dati di fatturazione si salvano prima («Salva i dati»): l'ordine usa quelli salvati e l'indirizzo di fatturazione non si cambia da qui.
        $saved = $r->user()->profile;
        $unsaved = BillingData::missing($saved);
        if ($unsaved !== []) {
            return back()->withInput()->withErrors($unsaved + ['order' => 'Prima salva i dati di fatturazione con il pulsante «Salva i dati»: poi potrai confermare l\'ordine.']);
        }
        // Dati completi nel profilo: la fattura è intestata come sono registrati, nulla di quanto arriva dal modulo li cambia.
        $d = array_merge($d, BillingData::lockedData($saved));
        $subscribe = $d['subscribe'] ?? 'none';
        if (! ($orders->enabledMethods()[$d['payment_method']] ?? false)) {
            return back()->withInput()->withErrors(['order' => 'Questo metodo di pagamento non è disponibile al momento: scegline un altro.']);
        }
        if ($d['payment_method'] === 'kmoney' && ! $orders->kmoneyEnabled()) {
            return back()->withInput()->withErrors(['order' => 'Il pagamento con KMoney non è disponibile al momento: scegli un altro metodo.']);
        }
        // KMoney senza conto collegato (con mandato): l'ordine non si crea e non resta in sospeso; il cliente riceve l'avviso con i link per collegare o aprire il conto.
        if ($d['payment_method'] === 'kmoney' && $this->kmoneyNotLinked($r, $subscribe !== 'none')) {
            return back()->withInput()
                ->withErrors(['order' => 'Per pagare con KMoney collega il tuo conto.'])
                ->with('kmoney_unlinked', ['connect' => url('/area/kmoney/collega'), 'register' => $this->kmoneyRegisterUrl()]);
        }
        $useTasca = ($d['use_tasca'] ?? '0') === '1';
        if ($useTasca && $d['payment_method'] === 'kmoney') {
            return back()->withInput()->withErrors(['order' => 'I compensi della Tasca si usano con carta o bonifico, non insieme a KMoney.']);
        }
        if ($useTasca && ! $r->boolean('tasca_consent')) {
            return back()->withInput()->withErrors(['tasca_consent' => 'Per usare i compensi della Tasca conferma che la scelta è definitiva.']);
        }
        if ($subscribe !== 'none' && ! in_array($d['payment_method'], ['card', 'kmoney'], true)) {
            return back()->withInput()->withErrors(['order' => 'L\'abbonamento si paga con carta o con KMoney: scegli uno dei due.']);
        }
        if ($subscribe !== 'none' && $d['payment_method'] === 'kmoney' && $r->input('kmoney_rest') === 'transfer') {
            return back()->withInput()->withErrors(['order' => 'Con l\'abbonamento il resto, se c\'è, si paga con carta: il bonifico non può essere automatico.']);
        }
        if ($subscribe !== 'none' && $this->codes($r) !== []) {
            return back()->withInput()->withErrors(['order' => 'I codici sconto valgono sugli ordini singoli: rimuovi il codice dal carrello o scegli «ordine singolo». Gli sconti automatici si applicano comunque.']);
        }

        try {
            $d['shipping'] = app(ShippingAddressBook::class)->resolve($r->user(), $r->all(), $d);
        } catch (OrderException $e) {
            return back()->withInput()->withErrors(['order' => $e->getMessage()]);
        }
        // L'ordine è venduto e spedito nella nazione dell'indirizzo di spedizione scelto (Italia se non indicata).
        $country = (string) $d['shipping']['country_code'];
        $r->session()->put('checkout_country', $country);
        // Dati di fatturazione obbligatori: con la nazione di spedizione definitiva si ricontrollano prima di creare qualsiasi ordine o abbonamento.
        $missing = [];
        if ($country === 'IT' && blank($d['tax_code'] ?? null)) {
            $missing['tax_code'] = 'Il campo «codice fiscale» è obbligatorio.';
        }
        if ($d['type'] === 'company' && $country === 'IT' && blank($d['sdi_code'] ?? null) && blank($d['pec'] ?? null)) {
            $missing['sdi_code'] = 'Per le aziende italiane serve il codice SDI o la PEC.';
        }
        if ($missing !== []) {
            return back()->withInput()->withErrors($missing + ['order' => 'Completa i campi obbligatori (*) per confermare l\'ordine.']);
        }

        // Un ordine rimasto in attesa (pagina di pagamento abbandonata, poi «torna al carrello») si chiude prima di crearne uno nuovo: la merce non resta bloccata.
        if (($stale = PendingCart::pending($r)) !== null) {
            try {
                $staleSub = $stale->subscription_id !== null ? Subscription::find($stale->subscription_id) : null;
                if ($staleSub !== null && $subs->awaitingFirstPayment($staleSub)) {
                    $subs->cancel($staleSub, 'Pagamento iniziale non completato');
                } else {
                    $orders->cancel($stale);
                }
                $r->session()->forget(PendingCart::KEY);
            } catch (OrderException) {
                return redirect("/area/ordini/{$stale->id}")->withErrors(['order' => "Hai già un pagamento in corso per l'ordine {$stale->number}: completalo da qui, oppure contatta l'assistenza prima di riordinare."]);
            }
        }

        if ($subscribe !== 'none') {
            try {
                $sub = $subs->subscribe($r->user(), $this->cart($r), $country, $d, 12, $this->others($r), null, $d['payment_method'], $subscribe === 'bimonthly' ? 2 : 1, $useTasca, $this->mixes($r));
            } catch (OrderException $e) {
                return back()->withInput()->withErrors(['order' => $e->getMessage()]);
            }
            // Carta su pagina esterna: il primo pagamento si fa lì (e salva la carta per i mesi successivi). Il carrello resta finché non è pagato.
            if ($orders->usesRedirectCheckout() && $subs->awaitingFirstPayment($sub)) {
                $first = $sub->orders()->where('status', 'pending_payment')->latest('id')->first();
                if ($first !== null && ($first->payment_method === 'card' || $first->kmoney_rest_method === 'card')) {
                    PendingCart::hold($r, $first);

                    return $this->toCardCheckout($first, $orders);
                }
            }
            // «Pagato» solo se il primo ordine lo è davvero (cicli fatti ≥ 1).
            if ($sub->status === 'active' && $sub->cycles_done >= 1) {
                PendingCart::clear($r);

                return redirect('/area/abbonamenti')->with('status', 'Abbonamento attivato: primo ordine pagato.');
            }
            PendingCart::clear($r);

            return redirect('/area/abbonamenti')->with('status', 'Abbonamento creato: attendiamo la tua conferma su KMoney per il primo addebito (ti abbiamo inviato l\'email col pulsante).');
        }
        try {
            $order = $orders->place($r->user(), $this->cart($r), $country, $d['payment_method'], $d, forOthers: $this->others($r), discountCodes: $this->codes($r), kmoneyRest: $d['kmoney_rest'] ?? null, useTasca: $useTasca, mixes: $this->mixes($r));
        } catch (OrderException $e) {
            return back()->withInput()->withErrors(['order' => $e->getMessage()]);
        }
        if ((float) $order->tasca_used > 0) {
            OrderEvent::log($order, 'tasca_consent', 'Consenso registrato: compensi della Tasca usati per acquisto (€ '.$order->tasca_used.'), scelta irreversibile');
        }
        // Ordine pagato per intero con i compensi: nessun altro pagamento da fare.
        if ($order->payment_method === 'tasca') {
            PendingCart::clear($r);

            return redirect("/area/ordini/{$order->id}")->with('status', 'Ordine pagato con i compensi della Tasca. Grazie!');
        }
        // Bonifico: l'ordine è registrato e il carrello si svuota. Carta o KMoney: il carrello resta finché l'ordine non risulta pagato.
        if ($d['payment_method'] === 'transfer') {
            PendingCart::clear($r);
            $orders->trySendPaymentDetails($order);   // email con IBAN, importo e causale
        } else {
            PendingCart::hold($r, $order);
        }

        if ($d['payment_method'] === 'card') {
            if ($orders->usesRedirectCheckout()) {
                return $this->toCardCheckout($order, $orders);
            }
            try {
                $paid = $orders->payByCard($order);
            } catch (OrderException $e) {
                return redirect("/area/ordini/{$order->id}")->withErrors(['order' => $e->getMessage()]);
            }

            return redirect("/area/ordini/{$order->id}")->with('status', $paid ? 'Pagamento ricevuto. Grazie!' : 'Pagamento non riuscito: puoi riprovare dall\'ordine.');
        }

        if ($d['payment_method'] === 'kmoney') {
            // «Conferma ordine» è già la conferma del cliente: con il conto collegato e il mandato concesso si addebita subito, in un clic.
            // Se l'importo supera il tetto del mandato, KMoney chiede una sola conferma e si torna all'ordine.
            return $this->payKMoneyOrder($r, $order, $orders);
        }

        return redirect("/area/ordini/{$order->id}")->with('status', 'Ordine registrato: segui le istruzioni per il bonifico.');
    }

    public function subscriptions(Request $r)
    {
        $book = app(ShippingAddressBook::class);

        return view('site.shop.subscriptions', ['addresses' => $book->list($r->user()), 'maxAddresses' => $book->max(), 'subs' => Subscription::where('user_id', $r->user()->id)->latest('id')->get(), 'products' => Product::pluck('name', 'id'), 'canUpdateCard' => app(PaymentProvider::class) instanceof StripeCheckoutProvider, 'canTasca' => TascaPurchase::enabled() && Consultant::where('user_id', $r->user()->id)->where('status', 'active')->exists()]);
    }

    public function subscriptionAction(Request $r, Subscription $subscription, string $action, SubscriptionService $subs)
    {
        abort_unless($subscription->user_id === $r->user()->id, 404);
        try {
            match ($action) {
                'pausa' => $subs->pause($subscription),
                'riprendi' => $subs->resume($subscription),
                'annulla' => $subs->cancel($subscription),
                'salta' => $subs->skipNext($subscription),
                'tasca-si' => $subs->setUseTasca($subscription, true),
                'tasca-no' => $subs->setUseTasca($subscription, false),
                default => abort(404),
            };
        } catch (OrderException $e) {
            return redirect('/area/abbonamenti')->withErrors(['order' => $e->getMessage()]);
        }

        return redirect('/area/abbonamenti')->with('status', ['pausa' => 'Abbonamento in pausa.', 'riprendi' => 'Abbonamento ripreso.', 'annulla' => 'Abbonamento annullato.', 'salta' => 'Fatto: il prossimo addebito è stato spostato al mese successivo.', 'tasca-si' => 'Dai prossimi rinnovi useremo i compensi della Tasca; se non bastano, il resto va sulla carta.', 'tasca-no' => 'I prossimi rinnovi si pagano solo con la carta.'][$action]);
    }

    /** Cambio carta: il cliente inserisce la nuova carta sulla pagina sicura di Stripe (nessun addebito). */
    public function subscriptionCard(Request $r, Subscription $subscription)
    {
        abort_unless($subscription->user_id === $r->user()->id, 404);
        $stripe = app(PaymentProvider::class);
        if (! $stripe instanceof StripeCheckoutProvider || ! in_array($subscription->status, [Subscription::ACTIVE, Subscription::PAUSED], true)) {
            return redirect('/area/abbonamenti')->withErrors(['order' => 'Non è possibile cambiare la carta di questo abbonamento.']);
        }
        try {
            $session = $stripe->createCardUpdate($subscription, url('/area/abbonamenti?carta=ok'), url('/area/abbonamenti'));
        } catch (OrderException $e) {
            return redirect('/area/abbonamenti')->withErrors(['order' => $e->getMessage()]);
        }

        return redirect()->away($session->url);
    }

    /** Il cliente cambia la composizione di una box componibile del suo abbonamento (vale dal prossimo addebito). */
    public function subscriptionMix(Request $r, Subscription $subscription, SubscriptionService $subs)
    {
        abort_unless($subscription->user_id === $r->user()->id, 404);
        $d = $r->validate(['key' => 'required|string|max:40', 'mix' => 'required|array']);
        try {
            $subs->updateMix($subscription, $d['key'], (array) $d['mix']);
        } catch (OrderException $e) {
            return redirect('/area/abbonamenti')->withErrors(['order' => $e->getMessage()]);
        }

        return redirect('/area/abbonamenti')->with('status', 'Composizione della box aggiornata: vale dal prossimo addebito.');
    }

    public function subscriptionAddress(Request $r, Subscription $subscription, SubscriptionService $subs)
    {
        abort_unless($subscription->user_id === $r->user()->id, 404);
        try {
            $shipping = app(ShippingAddressBook::class)->resolve($r->user(), $r->all(), (array) $subscription->billing);
            $subs->updateShipping($subscription, $shipping);
        } catch (OrderException $e) {
            return redirect('/area/abbonamenti')->withErrors(['order' => $e->getMessage()]);
        }

        return redirect('/area/abbonamenti')->with('status', 'Indirizzo di consegna aggiornato: vale dal prossimo ordine.');
    }

    public function orders(Request $r)
    {
        return view('site.shop.orders', ['orders' => Order::where('buyer_user_id', $r->user()->id)->latest('id')->get()]);
    }

    private function own(Request $r, Order $order): Order
    {
        abort_unless($order->buyer_user_id === $r->user()->id, 404);

        return $order->load('items', 'invoice', 'creditNotes');
    }

    private function toCardCheckout(Order $order, OrderService $orders)
    {
        try {
            $session = $orders->startCardCheckout($order, url("/area/ordini/{$order->id}?da=carta"), url("/area/ordini/{$order->id}"));
        } catch (OrderException $e) {
            return redirect("/area/ordini/{$order->id}")->withErrors(['order' => $e->getMessage()]);
        }

        return redirect()->away($session->url);
    }

    public function order(Request $r, Order $order)
    {
        $r->session()->forget(self::DRAFT);
        $order = $this->own($r, $order);
        // Ritorno dalla pagina di pagamento a pagamento riuscito: gli articoli sono stati acquistati, il carrello si svuota.
        if ($r->query('da') === 'carta' && (int) $r->session()->get(PendingCart::KEY) === $order->id) {
            PendingCart::clear($r);
        }
        // Ritorno da Stripe: si chiede a Stripe l'esito invece di aspettare il webhook (che resta comunque la via principale).
        if ($r->query('da') === 'carta' && $order->status === 'pending_payment' && ($stripe = app(PaymentProvider::class)) instanceof StripeCheckoutProvider) {
            app(StripeWebhook::class)->reconcile($order, $stripe);
            $order->refresh();
        }
        if ($r->query('da') === 'carta' && $order->status === 'pending_payment') {
            session()->now('status', 'Stiamo confermando il pagamento: l\'ordine si aggiorna entro pochi istanti.');
        }

        // Dopo la conferma su KMoney l'esito arriva dal webhook: per qualche minuto non si rimostra «Conferma e paga» e la pagina si aggiorna da sola.
        $confirming = (array) $r->session()->get('kmoney_confirming');
        $kmoneyConfirming = $order->status === 'pending_payment' && ($confirming['id'] ?? null) === $order->id && time() - (int) ($confirming['at'] ?? 0) < 180;
        if (! $kmoneyConfirming && $confirming !== [] && ($confirming['id'] ?? null) === $order->id) {
            $r->session()->forget('kmoney_confirming');
        }

        return view('site.shop.order', ['order' => $order, 'kmoneyConfirming' => $kmoneyConfirming]);
    }

    /** Il cliente annulla un proprio ordine con bonifico non ancora pagato (carta e KMoney si chiudono da soli o con l'assistenza). */
    public function cancelOwn(Request $r, Order $order, OrderService $orders)
    {
        $order = $this->own($r, $order);
        abort_unless($order->status === 'pending_payment' && ($order->payment_method === 'transfer' || ((float) $order->tasca_used > 0 && $order->payment_method !== 'kmoney')), 404);
        try {
            $orders->cancel($order);
        } catch (OrderException $e) {
            return redirect("/area/ordini/{$order->id}")->withErrors(['order' => $e->getMessage()]);
        }

        return redirect("/area/ordini/{$order->id}")->with('status', 'Ordine annullato.');
    }

    /** Il cliente chiede il reso di una o più righe dell'ordine: la decisione (e il rimborso) spetta all'admin. */
    public function requestReturn(Request $r, Order $order, ReturnRequestService $returns)
    {
        $order = $this->own($r, $order);
        $data = $r->validate(['qty' => ['array'], 'qty.*' => ['nullable', 'integer', 'min:0', 'max:999'], 'reason' => ['required', 'string', 'max:2000']]);
        try {
            $returns->request($order, $r->user(), $data['qty'] ?? [], $data['reason']);
        } catch (OrderException $e) {
            return redirect("/area/ordini/{$order->id}")->withErrors(['return' => $e->getMessage()])->withInput();
        }

        return redirect("/area/ordini/{$order->id}")->with('status', 'Richiesta di reso inviata. Ti rispondiamo il prima possibile.');
    }

    public function retryCard(Request $r, Order $order, OrderService $orders)
    {
        $order = $this->own($r, $order);
        abort_unless($order->status === 'pending_payment' && in_array($order->payment_method, ['card', 'kmoney'], true), 404);
        if ($order->payment_method === 'kmoney') {
            return $this->payKMoneyOrder($r, $order, $orders);
        }
        if ($orders->usesRedirectCheckout()) {
            return $this->toCardCheckout($order, $orders);
        }
        $paid = $orders->payByCard($order);

        return redirect("/area/ordini/{$order->id}")->with('status', $paid ? 'Pagamento ricevuto. Grazie!' : 'Pagamento non riuscito.');
    }

    /** Dopo la quota KMoney il cliente sceglie come pagare il resto (carta o bonifico, se attivi). */
    public function chooseRest(Request $r, Order $order, OrderService $orders)
    {
        $order = $this->own($r, $order);
        abort_unless($order->status === 'pending_payment' && $order->payment_method === 'kmoney', 404);
        $d = $r->validate(['kmoney_rest' => 'required|in:card,transfer'], SiteController::MESSAGES);
        try {
            $order = $orders->chooseKMoneyRest($order, $d['kmoney_rest']);
            if ($d['kmoney_rest'] === 'transfer') {
                $orders->trySendPaymentDetails($order);
            }
        } catch (OrderException $e) {
            return redirect("/area/ordini/{$order->id}")->withErrors(['order' => $e->getMessage()]);
        }

        return $this->payKMoneyOrder($r, $order, $orders);
    }

    /** Ordine pagato (anche in parte) con KMoney: addebita la quota, poi passa al resto con carta se serve. */
    private function payKMoneyOrder(Request $r, Order $order, OrderService $orders)
    {
        $url = "/area/ordini/{$order->id}";
        try {
            $res = $orders->payByKMoney($order);
        } catch (OrderException $e) {
            return redirect($url)->withErrors(['order' => $e->getMessage()]);
        }
        if (! $res->paid) {
            if ($res->error === 'not_linked' || $res->redirectUrl !== null) {
                $r->session()->put('kmoney_order', $order->id);

                return $res->redirectUrl !== null ? redirect()->away($res->redirectUrl) : redirect('/area/kmoney/collega');
            }

            return redirect($url)->withErrors(['order' => $res->error ?: 'Pagamento con KMoney non riuscito: riprova dall\'ordine.']);
        }
        $order->refresh();
        if ($order->status === 'pending_payment' && $order->kmoney_rest_method === null && (float) $order->restDue() > 0) {
            return redirect($url)->with('status', 'Quota KMoney addebitata. Ora scegli come pagare il resto.');
        }
        if ($order->status === 'pending_payment' && $order->kmoney_rest_method === 'card') {
            if ($orders->usesRedirectCheckout()) {
                return $this->toCardCheckout($order, $orders);
            }
            $paid = $orders->payByCard($order);

            return redirect($url)->with('status', $paid ? 'Pagamento ricevuto. Grazie!' : 'Quota KMoney addebitata; il pagamento del resto con carta non è riuscito: riprova dall\'ordine.');
        }
        if ($order->status === 'pending_payment') {
            return redirect($url)->with('status', 'Quota KMoney addebitata. Per completare l\'ordine, paga il resto con bonifico seguendo le istruzioni.');
        }

        return redirect($url)->with('status', 'Pagamento con KMoney ricevuto. Grazie!');
    }

    public function invoicePdf(Request $r, Order $order, InvoiceService $svc)
    {
        $order = $this->own($r, $order);
        abort_unless($order->invoice, 404);

        return response($svc->pdf($order->invoice), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.str_replace('/', '-', $order->invoice->number).'.pdf"']);
    }

    public function creditNotePdf(Request $r, CreditNote $note, InvoiceService $svc)
    {
        $this->own($r, $note->order);

        return response($svc->pdf($note), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.str_replace('/', '-', $note->number).'.pdf"']);
    }
}
