@php
 [$scope, $pid] = explode(':', $key);
 $for = $scope === 'me' ? null : (int) $scope;
 $p = $line->product;
 $unitGross = \App\Domain\Orders\PricedLine::gross($line->unitNet, (string) $p->vat_rate);
 $listGross = \App\Domain\Orders\PricedLine::gross($line->listUnitNet, (string) $p->vat_rate);
 $max = min(99, $p->availableQty() ?? 99);
@endphp
<div class="line" data-line>
 <a class="line-img" href="{{ $p->shopUrl() }}">@include('site.shop._thumb', ['product' => $p])</a>
 <div class="line-main">
  <a class="line-name" href="{{ $p->shopUrl() }}">{{ $p->displayName() }}</a>
  <p class="line-price">€ {{ \App\Support\Money::eur($unitGross) }}@if($line->isDiscounted()) <s>€ {{ \App\Support\Money::eur($listGross) }}</s>@endif <span class="muted">{{ __('cad. · IVA inclusa') }}</span></p>
  @php($mixText = $mixTexts[$key] ?? null)
  @if($mixText)<p class="line-mix muted">{{ __('Composizione') }}: {{ $mixText }}</p>@endif
  @if($max < 99 && $line->qty >= $max)<p class="line-warn">{{ __('Massimo disponibile') }}</p>@endif
  <div class="line-ctl">
   @if($p->isMix())
   {{-- Box componibile: la quantità non si cambia da qui (la composizione è legata alle box); si rimuove o se ne compone un'altra. --}}
   <div data-qty @if($variant === 'drawer') data-line-update data-product="{{ $pid }}" @if($for) data-for="{{ $for }}" @endif @endif>
    <input type="hidden" value="{{ $line->qty }}" @if($variant === 'cart') name="{{ $for ? 'qty_others['.$for.']['.$pid.']' : 'qty['.$pid.']' }}" @endif>
    <span class="muted">{{ trans_choice(':n box|:n box', $line->qty, ['n' => $line->qty]) }}</span>
   </div>
   @else
   <div class="qty sm" data-qty @if($variant === 'drawer') data-line-update data-product="{{ $pid }}" @if($for) data-for="{{ $for }}" @endif @endif>
    <button type="button" data-step="-1" aria-label="{{ __('Diminuisci') }}">−</button>
    <input type="number" value="{{ $line->qty }}" min="0" max="{{ $max }}" inputmode="numeric" aria-label="{{ __('Quantità di :p', ['p' => $p->displayName()]) }}" @if($variant === 'cart') name="{{ $for ? 'qty_others['.$for.']['.$pid.']' : 'qty['.$pid.']' }}" @endif>
    <button type="button" data-step="1" aria-label="{{ __('Aumenta') }}">+</button>
   </div>
   @endif
   <button type="button" class="linkbtn" data-remove aria-label="{{ __('Rimuovi :p', ['p' => $p->displayName()]) }}">{{ __('Rimuovi') }}</button>
  </div>
 </div>
 <p class="line-total">€ {{ \App\Support\Money::eur($line->grossLine()) }}</p>
</div>
