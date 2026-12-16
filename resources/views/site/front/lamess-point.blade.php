@extends('site.front.layout')
@section('title', __('Lamèss Point: dove trovare Lamèss'))
@section('description', __('La mappa dei Lamèss Point: i locali dove assaggiare e acquistare Lamèss Cosmetic Coffee sul posto, in Italia e all’estero.'))
@push('head')
<link rel="stylesheet" href="/vendor/leaflet/leaflet.css">
<link rel="stylesheet" href="/vendor/leaflet/MarkerCluster.css">
<link rel="stylesheet" href="/css/lamess-points.css?v={{ @filemtime(public_path('css/lamess-points.css')) ?: 1 }}">
@endpush
@section('content')
<section class="dark pagehead"><div class="wrap"><p class="crumbs"><a href="/">{{ __('Home') }}</a> {{ __('/ Lamèss Point') }}</p><h1>{{ __('Lamèss Point.') }}</h1><p>{{ __('I locali dove assaggiare Lamèss e acquistarlo sul posto. Cerca la tua città o trova il punto più vicino a te.') }}</p></div></section>

<section class="light lp-band">
  <div class="wrap">
  @if($points->isEmpty())
    <div class="lp-empty">
      <h2>{{ __('I primi Lamèss Point stanno arrivando.') }}</h2>
      <p>{{ __('Stiamo aprendo i primi punti: torna a trovarci presto.') }}@if($requestOpen) {{ __('Hai un locale? Puoi diventare tu il primo.') }} <a href="#diventa">{{ __('Scopri come') }}</a>@endif</p>
    </div>
  @else
    <form class="lp-tools" role="search" onsubmit="return false">
      <label class="lp-search"><span class="lp-sr">{{ __('Cerca per città, CAP o nome') }}</span><input id="lp-q" type="search" placeholder="{{ __('Cerca per città, CAP o nome del locale') }}" autocomplete="off"></label>
      @if(count($countries) > 1)
      <label class="lp-country"><span class="lp-sr">{{ __('Paese') }}</span><select id="lp-country"><option value="">{{ __('Tutti i paesi') }}</option>@foreach($countries as $code => $name)<option value="{{ $code }}">{{ $name }}</option>@endforeach</select></label>
      @endif
      <button type="button" class="btn solid lp-near" id="lp-near"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3"/><circle cx="12" cy="12" r="7"/></svg>{{ __('Vicino a me') }}</button>
    </form>
    <p class="lp-status" id="lp-status" aria-live="polite"></p>
    <div class="lp-grid">
      <div class="lp-mapwrap"><div id="lp-map" class="lp-map" role="region" aria-label="{{ __('Mappa dei Lamèss Point') }}"></div></div>
      <ol class="lp-list" id="lp-list" aria-label="{{ __('Elenco dei Lamèss Point') }}"></ol>
    </div>
  @endif
  </div>
</section>

@if($requestOpen)
<section class="dark band" id="diventa">
  <div class="wrap formgrid">
    <div>
      <h2>{{ __('Diventa Lamèss Point.') }}</h2>
      <p class="lead" style="margin-top:22px">{{ __('Hai un bar, un negozio, un centro estetico o un altro locale e vuoi offrire Lamèss ai tuoi clienti? Lasciaci i tuoi dati: ti contattiamo noi per conoscerci e definire insieme l’accordo.') }}</p>
      <ol class="lp-steps"><li>{{ __('Compili il modulo.') }}</li><li>{{ __('Ti chiamiamo per conoscere il tuo locale.') }}</li><li>{{ __('Facciamo l’accordo e il tuo locale compare sulla mappa.') }}</li></ol>
    </div>
    <div>
      @if(session('point_request_sent'))
        <p class="msg lp-ok" role="status">{{ __('Grazie! Abbiamo ricevuto la tua richiesta: ti contatteremo al più presto.') }}</p>
      @else
      <form method="post" action="/lamess-point/richiesta" class="lp-form" novalidate>
        @csrf
        <div style="position:absolute;left:-9999px" aria-hidden="true"><label>{{ __('Sito web') }} <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
        <label>{{ __('Nome del locale') }}<input name="business_name" value="{{ old('business_name') }}" maxlength="150" required autocomplete="organization">@error('business_name')<span class="err">{{ $message }}</span>@enderror</label>
        <label>{{ __('Nome e cognome') }}<input name="contact_name" value="{{ old('contact_name') }}" maxlength="150" required autocomplete="name">@error('contact_name')<span class="err">{{ $message }}</span>@enderror</label>
        <div class="lp-pair">
          <label>{{ __('Email') }}<input type="email" name="email" value="{{ old('email') }}" maxlength="190" required autocomplete="email" autocapitalize="none" inputmode="email">@error('email')<span class="err">{{ $message }}</span>@enderror</label>
          <label>{{ __('Telefono') }}<input type="tel" name="phone" value="{{ old('phone') }}" maxlength="40" required autocomplete="tel">@error('phone')<span class="err">{{ $message }}</span>@enderror</label>
        </div>
        <div class="lp-pair">
          <label>{{ __('Città') }}<input name="city" value="{{ old('city') }}" maxlength="100" required autocomplete="address-level2">@error('city')<span class="err">{{ $message }}</span>@enderror</label>
          <label>{{ __('Paese') }}<select name="country" required autocomplete="country">@foreach($requestCountries as $code => $name)<option value="{{ $code }}" @selected(old('country', 'IT') === $code)>{{ $name }}</option>@endforeach</select>@error('country')<span class="err">{{ $message }}</span>@enderror</label>
        </div>
        <label>{{ __('Raccontaci il tuo locale (facoltativo)') }}<textarea name="message" maxlength="2000" rows="4">{{ old('message') }}</textarea>@error('message')<span class="err">{{ $message }}</span>@enderror</label>
        <label class="lp-check"><input type="checkbox" name="privacy" value="1" @checked(old('privacy')) required><span>{!! __('Ho letto l’<a href="/privacy" target="_blank" rel="noopener">informativa privacy</a> e acconsento a essere ricontattato.') !!}</span></label>
        @error('privacy')<span class="err">{{ $message }}</span>@enderror
        <button type="submit" class="btn solid">{{ __('Invia la richiesta') }}</button>
      </form>
      @endif
    </div>
  </div>
</section>
@endif

@if($points->isNotEmpty())
<script type="application/json" id="lp-data">{!! json_encode([
  'points' => $points,
  'tiles' => config('lamess.points.tiles_url'),
  'attribution' => config('lamess.points.tiles_attribution'),
  't' => [
    'directions' => __('Indicazioni'), 'call' => __('Chiama'), 'website' => __('Sito web'), 'email' => __('Email'),
    'hours' => __('Orari'), 'km' => __(':d km da te'), 'none' => __('Nessun Lamèss Point corrisponde alla ricerca.'),
    'count' => __(':n Lamèss Point'), 'one' => __('1 Lamèss Point'), 'locating' => __('Cerco la tua posizione…'),
    'located' => __('Ordinati dal più vicino a te.'), 'denied' => __('Non riusciamo a leggere la tua posizione: cerca la tua città qui sopra.'),
    'showOnMap' => __('Mostra sulla mappa'),
  ],
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) !!}</script>
@endif
@endsection
@if($points->isNotEmpty())
@push('scripts')
<script src="/vendor/leaflet/leaflet.js"></script>
<script src="/vendor/leaflet/leaflet.markercluster.js"></script>
<script src="/js/lamess-points.js?v={{ @filemtime(public_path('js/lamess-points.js')) ?: 1 }}"></script>
@endpush
@endif
