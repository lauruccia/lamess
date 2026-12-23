<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
<meta name="color-scheme" content="light">
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>@yield('title', 'Lamèss')</title>
@stack('head')
<link rel="icon" href="/favicon.ico?v=2">
<link rel="stylesheet" href="/css/lamess-tokens.css?v={{ @filemtime(public_path('css/lamess-tokens.css')) ?: 1 }}">
<link rel="stylesheet" href="/css/lamess-site.css?v={{ @filemtime(public_path('css/lamess-site.css')) ?: 1 }}">
<link rel="stylesheet" href="/css/lamess-area.css?v={{ @filemtime(public_path('css/lamess-area.css')) ?: 1 }}">
<link rel="stylesheet" href="/css/lamess-shop.css?v={{ @filemtime(public_path('css/lamess-shop.css')) ?: 1 }}">
<link rel="stylesheet" href="/css/lamess-lang.css?v={{ @filemtime(public_path('css/lamess-lang.css')) ?: 1 }}">
@include('partials.i18n-head')
@stack('styles')
<script src="/js/lamess-shop.js?v={{ @filemtime(public_path('js/lamess-shop.js')) ?: 1 }}" defer></script>
<script src="/js/lamess-pw.js?v={{ @filemtime(public_path('js/lamess-pw.js')) ?: 1 }}" defer></script>
</head>
@php($isAuth = trim($__env->yieldContent('width')) === 'auth')
@php($minimalHeader = trim($__env->yieldContent('header')) === 'minimal')
@php($isFull = trim($__env->yieldContent('width')) === 'full')
<body class="{{ $isAuth ? 'is-auth' : '' }} {{ $isFull ? 'is-full' : '' }} @yield('bodyclass')">
@php($nav = request()->path())
@php($me = auth()->user())
@php($isConsultant = $me?->consultant && $me->consultant->status !== 'terminated')
@php(\App\Domain\Orders\PendingCart::pending(request()))
@php($cartCount = array_sum((array) session('cart', [])) + array_sum(array_map('array_sum', (array) session('cart_others', []))))
@if(\App\Domain\Access\Impersonation::active(request()) && $me)
<div class="impersonation-bar" role="status" style="background:#b45309;color:#fff;padding:.5rem 1rem">
 <span>{!! __('Stai usando il portale come <b>:p</b> (:p2). Sono bloccati: pagamenti e ordini, abbonamenti, KMoney, profilo e password, firme, documenti e dati bancari.', ['p' => e($me->name ?: $me->email), 'p2' => e($me->email)]) !!}@if($isConsultant && \App\Domain\Wallet\WithdrawalService::enabled() && \App\Domain\Access\Impersonation::canRequestWithdrawal(request())) {{ __('Puoi chiedere un prelievo per questa persona dalla sua Tasca.') }}@endif</span>
 <form method="POST" action="{{ route('impersonation.stop') }}" style="margin:0">@csrf<button type="submit" style="background:#fff;color:#92400e;border:0;border-radius:6px;margin:0;padding:.3rem .8rem;font-weight:600;white-space:nowrap;cursor:pointer">{{ __('Torna al mio account') }}</button></form>
</div>
@endif
<header class="site-header">
 <div class="bar">
  <a class="brand" href="/" aria-label="Lamèss">
   <img src="/img/lamess-logo.png" width="38" height="38" alt="">
   <b>{{ __('Lamèss') }}</b>
  </a>
  @if($minimalHeader)
  <nav class="top-links">
   <span class="muted" style="display:inline-flex;align-items:center;gap:6px"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg>{{ __('Pagamento sicuro') }}</span>
   <a href="/carrello">{{ __('← Torna al carrello') }}</a>
  </nav>
  @else
  <nav class="top-links">
   @hasSection('nav_extra')
    @yield('nav_extra')
   @else
    @guest
     <a class="hide-lg" href="/">{{ __('Home') }}</a>@feature('site.front.prodotto')<a class="hide-lg" href="/il-prodotto">{{ __('Prodotto') }}</a>@endfeature @feature('site.front.perche')<a class="hide-lg" href="/perche-lamess">{{ __('Perché Lamèss') }}</a>@endfeature @feature('site.front.scienza')<a class="hide-lg" href="/la-scienza">{{ __('La scienza') }}</a>@endfeature @feature('site.front.point')<a class="hide-lg" href="/lamess-point">{{ __('Lamèss Point') }}</a>@endfeature @feature('site.front.lavora')<a class="hide-lg" href="/lavora-con-noi">{{ __('Lavora con noi') }}</a>@endfeature @feature('site.front.chi_siamo')<a class="hide-lg" href="/chi-siamo">{{ __('Chi siamo') }}</a>@endfeature @feature('site.front.faq')<a class="hide-lg" href="/domande">{{ __('Domande') }}</a>@endfeature
    @endguest
   @endif
   @if(\App\Support\ShopAccess::canBuy())
   <a href="/negozio" class="{{ str_starts_with($nav, 'negozio') ? 'on' : '' }}">{{ __('Negozio') }}</a>
   <a class="cart-btn" href="/carrello" data-cart-open aria-label="{{ __('Carrello, :p prodotti', ['p' => $cartCount]) }}">
    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 7h12l-1 13H7L6 7Z"/><path d="M9 7a3 3 0 0 1 6 0"/></svg>
    <span class="cart-count" data-cart-count @if($cartCount < 1) hidden @endif>{{ $cartCount }}</span>
   </a>
   @endif
   @include('partials.language-switcher')
   @auth
    <a class="hide-sm" href="/area">{{ __('La mia area') }}</a>
    <form method="post" action="/esci">@csrf<button class="link">{{ __('Esci') }}</button></form>
   @else
    <a href="/accedi">{{ __('Accedi') }}</a>@if(\App\Domain\Customers\RegistrationGate::linksVisible())<a class="cta" href="/registrazione">{{ __('Registrati') }}</a>@else @feature('site.apply')<a class="cta" href="/candidati">{{ __('Candidati') }}</a>@endfeature @endif
   @endauth
  </nav>
  @endif
 </div>
 @unless($minimalHeader)
 @if(request()->is('area', 'area/*', 'piano-compensi'))
 @auth
 <div class="subnav" aria-label="{{ __('Area personale') }}">
  @php($items = array_filter([
    ['/area', 'Panoramica', fn ($p) => $p === 'area', null],
    $isConsultant ? ['/area/rete', 'Il mio ramo', fn ($p) => str_starts_with($p, 'area/rete'), 'La mia rete'] : null,
    $isConsultant ? ['/area/clienti', 'I miei clienti', fn ($p) => str_starts_with($p, 'area/clienti'), 'La mia rete'] : null,
    $isConsultant ? ['/area/compensi', 'Dettaglio compensi', fn ($p) => str_starts_with($p, 'area/compensi'), 'Compensi'] : null,
    $isConsultant && \App\Domain\Contests\ContestProgress::hasAny($me->consultant) ? ['/area/contest', 'Contest', fn ($p) => str_starts_with($p, 'area/contest'), 'Compensi'] : null,
    $isConsultant ? ['/area/statini', 'Statini', fn ($p) => str_starts_with($p, 'area/statini'), 'Compensi'] : null,
    $isConsultant && \App\Domain\Wallet\WithdrawalService::enabled() ? ['/area/wallet', 'Tasca', fn ($p) => str_starts_with($p, 'area/wallet'), 'Compensi'] : null,
    $isConsultant && (config('lamess.fiscal.receipts_enabled') || \App\Models\CommissionReceipt::where('consultant_id', $me->consultant->id)->where('issued_at', '>=', \App\Support\PortalStart::at())->exists()) ? ['/area/ricevute', 'Ricevute', fn ($p) => str_starts_with($p, 'area/ricevute'), 'Compensi'] : null,
    $me?->canAskToBecomeConsultant() ? ['/area/diventa-incaricato', 'Diventa incaricato', fn ($p) => str_starts_with($p, 'area/diventa-incaricato'), null] : null,
    ['/area/ordini', 'Ordini', fn ($p) => str_starts_with($p, 'area/ordini'), 'Acquisti'],
    ['/area/abbonamenti', 'Abbonamenti', fn ($p) => str_starts_with($p, 'area/abbonamenti'), 'Acquisti'],
    ['/area/novita', 'Novità', fn ($p) => str_starts_with($p, 'area/novita'), 'Consorzio'],
    $isConsultant ? ['/area/materiali', 'Materiali', fn ($p) => str_starts_with($p, 'area/materiali'), 'Consorzio'] : null,
    ['/area/eventi', 'Eventi', fn ($p) => str_starts_with($p, 'area/eventi'), 'Consorzio'],
    $isConsultant ? ['/area/conformita', 'Conformità', fn ($p) => str_starts_with($p, 'area/conformita'), 'Consorzio'] : null,
    $isConsultant ? ['/area/referral', 'Referral', fn ($p) => str_starts_with($p, 'area/referral'), 'La mia rete'] : null,
    $isConsultant && app(\App\Domain\Pages\PersonalPageService::class)->areaAvailable($me) ? ['/area/pagina', 'La mia pagina', fn ($p) => str_starts_with($p, 'area/pagina'), 'La mia rete'] : null,
    $isConsultant ? ['/area/onboarding', 'Documenti', fn ($p) => str_starts_with($p, 'area/onboarding'), 'Consorzio'] : null,
    $isConsultant ? ['/piano-compensi', 'Il piano compensi', fn ($p) => $p === 'piano-compensi', 'Compensi'] : null,
    ['/area/assistenza', 'Assistenza', fn ($p) => str_starts_with($p, 'area/assistenza'), 'Account'],
    ['/area/profilo', 'I miei dati', fn ($p) => str_starts_with($p, 'area/profilo'), 'Account'],
  ]))
  @php($items = array_filter($items, fn ($i) => \App\Domain\Features\AreaMenu::allows($i[0])))
  {{-- PHP puro: con un blocco Blade lungo i php di riga sopra ne inghiottirebbero il contenuto. --}}
  <?php
      $navGroups = [];
      foreach ($items as [$href, $label, $on, $group]) {
          $navGroups[$group ?? $label][] = ['href' => $href, 'label' => $label, 'on' => (bool) $on($nav)];
      }
  ?>
  @foreach($navGroups as $gName => $links)
   @if(count($links) === 1)
    <a href="{{ $links[0]['href'] }}" class="{{ $links[0]['on'] ? 'on' : '' }}">{{ $links[0]['label'] }}</a>
   @else
    <div class="sn-group">
     <button type="button" class="sn-btn {{ collect($links)->contains('on', true) ? 'on' : '' }}" aria-haspopup="true" aria-expanded="false">{{ $gName }} <span class="sn-car" aria-hidden="true">▾</span></button>
     <div class="sn-menu">@foreach($links as $l)<a href="{{ $l['href'] }}" class="{{ $l['on'] ? 'on' : '' }}">{{ $l['label'] }}</a>@endforeach</div>
    </div>
   @endif
  @endforeach
 </div>
 <script>
 (function () {
   var bar = document.querySelector('.subnav'); if (!bar) { return; }
   var groups = [].slice.call(bar.querySelectorAll('.sn-group'));
   function closeAll(except) { groups.forEach(function (g) { if (g !== except) { g.classList.remove('open'); g.querySelector('.sn-btn').setAttribute('aria-expanded', 'false'); } }); }
   groups.forEach(function (g) {
     var b = g.querySelector('.sn-btn');
     b.addEventListener('click', function (e) { e.stopPropagation(); var o = !g.classList.contains('open'); closeAll(g); g.classList.toggle('open', o); b.setAttribute('aria-expanded', o ? 'true' : 'false'); });
   });
   document.addEventListener('click', function () { closeAll(null); });
   document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { closeAll(null); } });
 })();
 </script>
 @endauth
 @endif
 @endunless
</header>
@if(! $minimalHeader && ! $isAuth && ! request()->is('i/*', 'anteprima-pagina/*', 'area*', 'admin*') && session()->has('pp_back') && ($ppBack = app(\App\Domain\Pages\PersonalPageService::class)->backLink(request())))
<div class="pp-back" id="pp-back" role="navigation" aria-label="{{ __('Torna alla pagina dell\'Incaricato') }}" hidden>
 <a href="{{ $ppBack['url'] }}">{{ __('← Torna alla pagina di :p', ['p' => $ppBack['name']]) }}</a>
 <button type="button" id="pp-back-x" aria-label="{{ __('Chiudi') }}">×</button>
</div>
<script>(function(){var b=document.getElementById('pp-back');if(!b)return;try{if(sessionStorage.getItem('pp-back-off')==='1')return}catch(e){}b.hidden=false;document.getElementById('pp-back-x').addEventListener('click',function(){b.hidden=true;try{sessionStorage.setItem('pp-back-off','1')}catch(e){}})})();</script>
@endif
<main class="@yield('width')">
@if($isAuth)
<div class="auth-wrap">
 <aside class="auth-side">
  <h2>@yield('side_title', __('Il tuo spazio Lamèss'))</h2>
  <p>@yield('side_text', __('Ordini, abbonamenti e, se sei incaricato, rete e compensi: tutto in un unico posto.'))</p>
  <ul><li>{{ __('Registrazione gratuita, nessun obbligo di acquisto') }}</li><li>{{ __('I tuoi dati restano tuoi e sono protetti') }}</li><li>{{ __('Assistenza diretta dall\'area personale') }}</li></ul>
  @yield('side_extra')
 </aside>
 <section class="auth-form"><div class="auth-inner">
  @if(session('status'))<div class="ok">{{ session('status') }}</div>@endif
  @yield('content')
 </div></section>
</div>
@else
{{-- I messaggi di esito si mostrano solo qui: le singole pagine non li ripetono. --}}
@if(session('status'))<div class="ok">{{ session('status') }}</div>@endif
@if(session('impersonation_blocked'))<div class="note note-err" role="alert"><div>{{ session('impersonation_blocked') }}</div></div>@endif
@yield('content')
@endif
</main>
<div class="drawer" id="cart-drawer" hidden>
 <div class="drawer-overlay" data-drawer-close></div>
 <aside class="drawer-panel" role="dialog" aria-modal="true" aria-label="{{ __('Il tuo carrello') }}" tabindex="-1"><div class="drawer-body" id="cart-drawer-body"></div></aside>
</div>
<div class="toast" id="toast" role="status" aria-live="polite" hidden></div>
@if($isAuth || $minimalHeader)
<footer class="site-footer">{!! __('© :p Lamèss &nbsp;·&nbsp;', ['p' => e(date('Y'))]) !!} @if(\App\Support\ShopAccess::canBuy())<a href="/negozio">{{ __('Negozio') }}</a>@endif @auth · <a href="/area/profilo">{{ __('I miei dati') }}</a>@endauth &nbsp;·&nbsp; <a href="/privacy">{{ __('Privacy') }}</a> · <a href="/termini">{{ __('Termini e Condizioni') }}</a> · @feature('site.legal.politiche_reso')<a href="/politiche-di-reso">{{ __('Politiche di Reso') }}</a> · @endfeature @feature('site.piano_compensi')<a href="/piano-compensi">{{ __('Il piano compensi') }}</a> · @endfeature @feature('site.legal.regolamento')<a href="/regolamento">{{ __('Regolamento') }}</a>@endfeature
 @php($co = config('lamess.company'))
 <br><small>{{ __('© :p :p2 – Tutti i diritti riservati. :p3 - :p4 - P.IVA :p5 ● PEC:', ['p' => date('Y'), 'p2' => $co['brand_owner'], 'p3' => $co['name'], 'p4' => $co['address'], 'p5' => $co['vat']]) }} <a href="mailto:{{ $co['pec'] }}">{{ $co['pec'] }}</a> {{ __('● Designed by') }} <a href="https://gruppokosmos.it" target="_blank" rel="noopener">{{ __('Gruppo Kosmos') }}</a></small>
</footer>
@else
<footer class="site-footer rich">
 <div class="foot-grid">
  <div class="foot-brand">
   <a class="brand" href="/" aria-label="Lamèss"><img src="/img/lamess-logo.png" width="34" height="34" alt=""><b>{{ __('Lamèss') }}</b></a>
   <p>{{ __('I prodotti Lamèss, spediti a casa tua.') }}</p>
  </div>
  @if(\App\Support\ShopAccess::canBuy())<nav aria-label="{{ __('Negozio') }}"><h4>{{ __('Negozio') }}</h4><a href="/negozio">{{ __('Tutti i prodotti') }}</a><a href="/carrello">{{ __('Carrello') }}</a></nav>@endif
  <nav aria-label="{{ __('Il tuo spazio') }}"><h4>{{ __('Il tuo spazio') }}</h4>
   @auth<a href="/area">{{ __('La mia area') }}</a>@feature('area.menu.ordini')<a href="/area/ordini">{{ __('I miei ordini') }}</a>@endfeature @feature('area.menu.abbonamenti')<a href="/area/abbonamenti">{{ __('Abbonamenti') }}</a>@endfeature @feature('area.menu.assistenza')<a href="/area/assistenza">{{ __('Assistenza') }}</a>@endfeature
   @else<a href="/accedi">{{ __('Accedi') }}</a>@if(\App\Domain\Customers\RegistrationGate::linksVisible())<a href="/registrazione">{{ __('Registrati') }}</a>@else @feature('site.apply')<a href="/candidati">{{ __('Candidati') }}</a>@endfeature @endif @endauth
  </nav>
  <nav aria-label="{{ __('Collegamenti utili') }}"><h4>{{ __('Collegamenti utili') }}</h4><a href="/privacy">{{ __('Privacy Policy') }}</a>@feature('site.legal.politiche_reso')<a href="/politiche-di-reso">{{ __('Politiche di Reso') }}</a>@endfeature<a href="/termini">{{ __('Termini e Condizioni') }}</a></nav>
  <div><h4>{{ __('Acquisti sicuri') }}</h4><p>{{ __('Pagamento con carta, bonifico o KMoney. I tuoi dati restano tuoi e sono protetti.') }}</p></div>
 </div>
 @php($co = config('lamess.company'))
 <p class="foot-copy">{{ __('© :p :p2 – Tutti i diritti riservati. :p3 - :p4 - P.IVA :p5 ● PEC:', ['p' => date('Y'), 'p2' => $co['brand_owner'], 'p3' => $co['name'], 'p4' => $co['address'], 'p5' => $co['vat']]) }} <a href="mailto:{{ $co['pec'] }}">{{ $co['pec'] }}</a> ● <a href="mailto:{{ $co['email'] }}">{{ $co['email'] }}</a> {{ __('● Designed by') }} <a href="https://gruppokosmos.it" target="_blank" rel="noopener">{{ __('Gruppo Kosmos') }}</a></p>
</footer>
@endif
</body></html>
