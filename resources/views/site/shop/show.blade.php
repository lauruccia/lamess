@extends('site.layout')
@php
 $withVariants = $variants->isNotEmpty();
 $current = $withVariants ? $chosen : $product;
 $title = $product->seo_title ?: $product->displayName();
 $desc = $product->seo_description ?: ($product->description ?: 'Scopri '.$product->name.' su Lamèss.');
 $images = $product->imagePaths();
 $firstImage = $withVariants && $chosen->imagePaths() ? $chosen->imagePaths()[0] : ($images[0] ?? null);
 $saving = $showPrices ? $current->savingPercent(auth()->user()) : null;
 $max = $current->availableQty();
@endphp
@section('title', $title.' — Lamèss')
@section('width', 'full')
@push('head')
<meta name="description" content="{{ \Illuminate\Support\Str::limit($desc, 160) }}">
<meta property="og:title" content="{{ $title }}"><meta property="og:description" content="{{ \Illuminate\Support\Str::limit($desc, 200) }}"><meta property="og:type" content="product">
@if($product->coverUrl())<meta property="og:image" content="{{ $product->coverUrl() }}">@endif
<script type="application/ld+json">{!! json_encode(array_filter([
 '@context' => 'https://schema.org', '@type' => 'Product', 'name' => $product->name, 'sku' => $product->sku, 'description' => $desc,
 'image' => array_map(fn ($p) => \App\Models\Product::mediaUrl($p), $images) ?: null,
 'offers' => ! $showPrices ? null : ($withVariants
  ? $variants->map(fn ($v) => ['@type' => 'Offer', 'name' => $v->variant_label, 'sku' => $v->sku, 'priceCurrency' => 'EUR', 'price' => $v->grossPriceFor(auth()->user()), 'availability' => $v->isSoldOut() ? 'https://schema.org/OutOfStock' : 'https://schema.org/InStock', 'url' => $v->shopUrl()])->all()
  : ['@type' => 'Offer', 'priceCurrency' => 'EUR', 'price' => $product->grossPriceFor(auth()->user()), 'availability' => $product->isSoldOut() ? 'https://schema.org/OutOfStock' : 'https://schema.org/InStock', 'url' => url('/negozio/'.$product->slug)]),
]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !!}</script>
@endpush
@section('content')
<nav class="crumbs" aria-label="{{ __('Percorso') }}"><a href="/negozio">{{ __('Negozio') }}</a>@if($product->category)@if($product->category->parent) <span>/</span> <a href="/negozio?categoria={{ $product->category->parent->slug }}">{{ $product->category->parent->name }}</a>@endif <span>/</span> <a href="/negozio?categoria={{ $product->category->slug }}">{{ $product->category->name }}</a>@endif <span>/</span> <span aria-current="page">{{ $product->displayName() }}</span></nav>

<div class="pdp">
 <div class="gallery" data-gallery>
  <div class="gallery-main">
   <img id="gallery-img" @if($firstImage) src="{{ \App\Models\Product::mediaUrl($firstImage) }}" @else hidden @endif alt="{{ $product->displayName() }}" decoding="async"><span class="ph" aria-hidden="true" @if($firstImage) hidden @endif>L</span>
   <span class="tags" data-v-tags>@if($current->isSoldOut())<span class="tag dark">{{ __('Esaurito') }}</span>@elseif($saving)<span class="tag hot">−{{ $saving }}%</span>@endif @if($product->badge)<span class="tag">{{ $product->badge }}</span>@endif @if(($kmPct = $product->kmoneyPercent()) > 0)<span class="tag km">{{ __(':p% in KMoney', ['p' => $kmPct]) }}</span>@endif</span>
  </div>
  @if(count($images) > 1)
  <div class="gallery-thumbs" role="list">
   @foreach($images as $i => $img)<button type="button" class="{{ $i === 0 ? 'on' : '' }}" data-src="{{ \App\Models\Product::mediaUrl($img) }}" aria-label="{{ __('Immagine :p', ['p' => $i + 1]) }}"><img src="{{ \App\Models\Product::mediaUrl($img) }}" alt="" loading="lazy"></button>@endforeach
  </div>
  @endif
 </div>

 <div class="pdp-info">
  @if($product->category)<a class="pcard-cat" href="/negozio?categoria={{ $product->category->slug }}">{{ $product->category->name }}</a>@endif
  <h1>{{ $product->displayName() }}</h1>
  @if($showPrices)
  <p class="price big" data-v-price><b>€ {{ \App\Support\Money::eur($current->grossPriceFor(auth()->user())) }}</b>@if($current->compareAtGross()) <s>€ {{ \App\Support\Money::eur($current->compareAtGross()) }}</s> <span class="save">{{ __('Risparmi il :saving%', ['saving' => $saving]) }}</span>@endif</p>
  <p class="muted small vat-line">{{ __('IVA inclusa · spedizione calcolata al checkout') }}</p>
  @endif
  @if($isIncaricato = \App\Support\ShopAccess::viewerIsIncaricato())
  <p class="pdp-inc">{{ __('Vale') }} <b data-v-inc>{{ $current->incaricatoValueLabel() }}</b><span class="muted small" data-v-inc-note @unless($current->monthsAddUpPerPiece()) hidden @endunless> · {{ __('i mesi si sommano per ogni ordine') }}</span></p>
  @endif
  @if($product->description)<p class="pdp-lead">{{ $product->description }}</p>@endif

  @if($offers)
  <div class="offers" aria-label="{{ __('Offerte attive') }}"><b>{{ __('Offerte attive') }}</b><ul>@foreach($offers as $o)<li>{{ $o }}</li>@endforeach</ul></div>
  @endif

  @if($withVariants)
   <div class="opts" data-variants>
    @foreach((array) $product->options as $gi => $group)
    <fieldset class="opt" data-group="{{ $gi }}">
     <legend>{{ $group['name'] }}: <span data-group-value>{{ $chosen->variant_options[$group['name']] ?? '' }}</span></legend>
     <div class="opt-pills">
      @foreach(array_values(array_filter((array) ($group['values'] ?? []), fn ($val) => $variants->contains(fn ($v) => ($v->variant_options[$group['name']] ?? null) === $val))) as $val)
      <label class="pill"><input type="radio" name="opt{{ $gi }}" value="{{ $val }}" @checked(($chosen->variant_options[$group['name']] ?? null) === $val)><span>{{ $val }}</span></label>
      @endforeach
     </div>
    </fieldset>
    @endforeach
   </div>
  @endif
  @php($soldOut = $current->isSoldOut())
  <p class="stock {{ $soldOut ? 'out' : ($current->isLowStock() ? 'low' : 'in') }}" data-v-stock>@if($soldOut){{ __('Esaurito al momento') }} @elseif($current->isLowStock()){{ __('Ultimi :max pezzi disponibili', ['max' => $max]) }} @else {{ __('Disponibile') }} @endif</p>
  @unless($showPrices)
  <div class="buy-login" @if($soldOut) hidden @endif><a class="btn accent buy-btn" href="/accedi?dopo={{ urlencode('/negozio/'.$product->slug.($withVariants ? '?variante='.$chosen->id : '')) }}">{{ __('Accedi per acquistare') }}</a></div>
  @else
  <form method="post" action="/carrello/aggiungi" class="buy" data-add @if($soldOut) hidden @endif>@csrf
   @if($withVariants)
    <select name="product_id" data-js-hide aria-label="{{ __('Variante') }}">@foreach($variants as $v)<option value="{{ $v->id }}" @selected($v->id === $chosen->id)>{{ $v->variant_label }}</option>@endforeach</select>
   @else
    <input type="hidden" name="product_id" value="{{ $product->id }}">
   @endif
   @if(! $withVariants && $product->isMix())
    @php($mixTotal = (int) $product->mix_boxes)
    @php($mixPieces = (int) $product->mix_box_pieces)
    <fieldset class="mixbox" data-mix data-total="{{ $mixTotal }}" data-pieces="{{ $mixPieces }}">
     <legend>{{ __('Componi la tua box') }}</legend>
     <p class="muted small">{{ $mixPieces > 0 ? __('Scegli :n scatole da :p pezzi, anche tutte diverse.', ['n' => $mixTotal, 'p' => $mixPieces]) : __('Scegli :n scatole, anche tutte diverse.', ['n' => $mixTotal]) }}</p>
     @php($mixChoices = $product->mixChoiceProducts())
     @if($mixChoices->isEmpty())<p class="line-warn">{{ __('Al momento non ci sono gusti disponibili per questa box.') }}</p>@endif
     <ul class="mixbox-list">
      @foreach($mixChoices as $choice)
       @php($left = $choice->availableQty())
       @php($cap = $left === null ? $mixTotal : min($mixTotal, $left))
       <li class="mixbox-row @if($left === 0) is-out @endif">
        <span class="mixbox-name">{{ $choice->displayName() }}@if($left === 0) <em class="muted">{{ __('esaurito') }}</em>@endif</span>
        <div class="qty sm" data-qty><button type="button" data-step="-1" aria-label="{{ __('Togli una scatola di :p', ['p' => $choice->displayName()]) }}">−</button><input type="number" name="mix[{{ $choice->id }}]" value="{{ (int) old('mix.'.$choice->id, 0) }}" min="0" max="{{ $cap }}" data-cap="{{ $cap }}" inputmode="numeric" aria-label="{{ __('Scatole di :p', ['p' => $choice->displayName()]) }}"><button type="button" data-step="1" aria-label="{{ __('Aggiungi una scatola di :p', ['p' => $choice->displayName()]) }}">+</button></div>
       </li>
      @endforeach
     </ul>
     <p class="mixbox-count" data-mix-count aria-live="polite">{{ __('Scatole scelte') }}: <b data-mix-done>0</b> / {{ $mixTotal }}@if($mixPieces > 0) · <span data-mix-pz>0</span> / {{ $mixTotal * $mixPieces }} {{ __('pezzi') }}@endif</p>
     <button type="button" class="linkbtn" data-mix-reset>{{ __('Svuota la box') }}</button>
    </fieldset>
    <input type="hidden" name="qty" value="1">
    <button class="btn accent buy-btn" data-mix-submit>{{ __('Aggiungi al carrello') }}</button>
   @else
   <div class="qty" data-qty><button type="button" data-step="-1" aria-label="{{ __('Diminuisci') }}">−</button><input type="number" name="qty" value="1" min="1" max="{{ $max ?? 99 }}" inputmode="numeric" aria-label="{{ __('Quantità') }}"><button type="button" data-step="1" aria-label="{{ __('Aumenta') }}">+</button></div>
   <button class="btn accent buy-btn">{{ __('Aggiungi al carrello') }}</button>
   @endif
  </form>
  @endunless
  @if($withVariants)
   <p class="variant-na" data-v-na hidden>{{ __('Questa combinazione non è disponibile: scegline un\'altra.') }}</p>
   <script type="application/json" id="variants-data">{!! json_encode($variants->map(fn ($v) => [
    'id' => $v->id, 'options' => array_values((array) $v->variant_options), 'sku' => $v->sku,
    'price' => $showPrices ? \App\Support\Money::eur($v->grossPriceFor(auth()->user())) : null, 'was' => $showPrices && $v->compareAtGross() ? \App\Support\Money::eur($v->compareAtGross()) : null, 'saving' => $showPrices ? $v->savingPercent(auth()->user()) : null,
    'inc' => $isIncaricato ? $v->incaricatoValueLabel() : null, 'incPerPiece' => $isIncaricato && $v->monthsAddUpPerPiece(),
    'soldOut' => $v->isSoldOut(), 'low' => $v->isLowStock(), 'max' => $v->availableQty(), 'img' => $v->imagePaths() ? \App\Models\Product::mediaUrl($v->imagePaths()[0]) : null,
   ])->values(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
  @endif
  @if($shippingPromo)<p class="ship-note">{!! __('Spedizione gratuita per ordini da <b>€ :p</b>', ['p' => e($shippingPromo)]) !!}</p>@endif

  <ul class="assure">
   <li><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg><span>{!! __('<b>Pagamento sicuro</b>Paghi con carta, bonifico o KMoney.') !!}</span></li>
   @if(\App\Models\Subscription::isOffered())<li><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 7h11v9H3z"/><path d="M14 10h4l3 3v3h-7"/><circle cx="7.5" cy="17.5" r="1.7"/><circle cx="17.5" cy="17.5" r="1.7"/></svg><span>{!! __('<b>Spedizione a casa</b>Con l’abbonamento la spedizione è gratuita.') !!}</span></li>@endif
   @if(\App\Models\Subscription::isOffered())<li><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 12a8 8 0 0 1 13.7-5.6L20 8.5"/><path d="M20 4v4.5h-4.5"/><path d="M20 12a8 8 0 0 1-13.7 5.6L4 15.5"/><path d="M4 20v-4.5h4.5"/></svg><span>{!! __('<b>Abbonamento flessibile</b>Lo interrompi quando vuoi.') !!}</span></li>@endif
   <li><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l7 3v5c0 4.5-3 8-7 10-4-2-7-5.5-7-10V6l7-3z"/><path d="M9 12l2 2 4-4"/></svg><span><b>{{ __('Garanzia di rimborso di 30 giorni') }}</b></span></li>
   <li><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 7h11v9H3z"/><path d="M14 10h4l3 3v3h-7"/><circle cx="7.5" cy="17.5" r="1.7"/><circle cx="17.5" cy="17.5" r="1.7"/></svg><span><b>{{ __('Spedizione') }}</b>{{ __('2-3 giorni lavorativi') }}</span></li>
   <li><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/><path d="M9 13h6M9 17h6"/></svg><span><a href="https://www.lamess.it/terms" target="_blank" rel="noopener">{{ __('Termini e condizioni') }}</a></span></li>
  </ul>

  @if($product->details)
  <section class="pdp-details"><details class="acc" open><summary>{{ __('Dettagli del prodotto') }}</summary><div class="prose">{!! \Illuminate\Support\Str::markdown($product->details, ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}</div></details></section>
  @endif
  <p class="muted small sku">{{ __('Codice prodotto:') }} <span data-v-sku>{{ $current->sku }}</span></p>
 </div>
</div>

@if($related->isNotEmpty())
<section class="related"><h2>{{ __('Potrebbe piacerti anche') }}</h2>
 <div class="pgrid">@foreach($related as $p)@include('site.shop._card', ['product' => $p])@endforeach</div>
</section>
@endif
@endsection
