@extends('site.layout')
@section('title','I miei clienti — Lamèss')
@section('width','area')
@section('content')
@php
    $eur = fn ($v) => \App\Support\Money::eur($v);
    $buyers = $all->filter(fn ($r) => ($orders[$r->user_id]->n ?? 0) > 0)->count();
    // «Venduto ai clienti» conta solo i clienti (come il riquadro «Clienti iscritti»): i propri acquisti sono indicati a parte.
    $ownSpent = (float) ($orders[$selfUserId]->spent ?? 0);
    $spent = $all->sum(fn ($r) => (float) ($orders[$r->user_id]->spent ?? 0));
    $c = auth()->user()->consultant;
    $validCount = $tally['ordered'] + $tally['covered'] + $tally['expiring'];
    $stateInfo = [
        'ordered' => ['cl-ordered', 'Ordine del mese', 'Ha ordinato nel mese: ti fa prendere il punto.'],
        'covered' => ['cl-covered', 'Conta ancora', 'Vale ancora per un ordine precedente: ti fa prendere il punto.'],
        'expiring' => ['cl-expiring', 'Scade a fine mese', 'Conta nel mese ma il mese dopo varrà 0 se non riordina.'],
        'expired' => ['cl-zero', 'Scaduto · vale 0', 'Il suo ultimo ordine non copre più questo mese.'],
        'under' => ['cl-zero', 'Sotto il minimo · vale 0', 'Ha ordinato ma sotto il minimo che rende cliente.'],
        'none' => ['cl-zero', 'Nessun ordine · vale 0', 'Non ha ancora fatto un ordine valido.'],
        'before' => ['cl-before', 'Non ancora cliente', 'Il suo primo ordine valido è dopo questo mese.'],
        'own_off' => ['cl-before', 'Non conta', 'I tuoi acquisti non contano come cliente in questo piano.'],
    ];
    $kk = $progress['kosmos'] ?? null;
    // prossimo scaglione = il primo non raggiunto che paga di più (come in Panoramica)
    $nt = $kk ? collect($kk['tiers'])->firstWhere('is_next', true) : null;
@endphp
<div class="pg-head">
 <div><h1>I miei clienti</h1><p class="sub">Le persone iscritte con il tuo link o assegnate a te. Vedi solo i recapiti, per aiutarle con i loro ordini.</p></div>
 <div class="pg-actions"><a class="btn accent" href="/area/referral">Condividi il link</a></div>
</div>
@if($all->isEmpty() && ! $selfRow && $rows->isEmpty())
 <section class="panel"><div class="empty"><span class="ico">@include('site.area._i', ['n' => 'users'])</span><div><strong>Nessun cliente per ora</strong><p>Quando qualcuno si registra con il tuo link referral comparirà qui. Il tuo link: <a href="{{ \App\Domain\Content\ReferralQr::url($c) }}">{{ \App\Domain\Content\ReferralQr::pretty($c) }}</a></p><a class="btn accent" href="/area/referral">Apri link e QR code</a></div></div></section>
@else
 <div class="kpis">
  <div class="kpi"><small>Clienti iscritti</small><strong>{{ $all->count() }}</strong><span>Iscritti con il tuo link o assegnati a te, tu escluso · {{ $all->where('registered_at', '>=', now()->subDays(30))->count() }} nuovi in 30 giorni</span></div>
  <div class="kpi k-ok"><small>Hanno ordinato</small><strong>{{ $buyers }}</strong><span>{{ $all->count() - $buyers }} non hanno ancora acquistato</span></div>
  @if($kosmos !== null)
   <div class="kpi {{ $kk && $kk['known'] ? 'k-ok' : '' }}"><small>Clienti personali</small><strong>{{ $kk && $kk['known'] ? $kk['clients'] : $validCount }}</strong><span>Contano per il piano, tu compreso se i tuoi acquisti valgono · @if($nt)Ne mancano {{ $nt['missing'] }} per il {{ number_format($nt['pct'], 0, ',', '.') }}% di compenso diretto @elseif($kk && $kk['known'])Scaglione massimo raggiunto @else Cliente è {{ $kosmos->clientRule === \App\Domain\Engine\Plan\KosmosConfig::CLIENT_ANY_ORDER ? 'chi fa almeno un ordine' : 'chi fa un ordine da almeno € '.\App\Support\Money::eur($kosmos->clientMinAmount).' IVA inclusa' }} @endif</span></div>
  @endif
  <div class="kpi"><small>Venduto ai clienti</small><strong>€ {{ $eur($spent) }}</strong><span>Ordini pagati dei tuoi clienti, IVA inclusa @if($ownSpent > 0)· i tuoi acquisti: € {{ $eur($ownSpent) }}@endif</span></div>
 </div>
 <section class="panel">
  <form method="get" action="/area/clienti" class="filters" style="display:flex;flex-wrap:wrap;gap:10px;align-items:end;padding:14px 16px 0">
   <div style="flex:0 1 190px"><label for="f-m">Mese</label>
    <select id="f-m" name="mese" onchange="this.form.submit()">@foreach($monthOptions as $value => $label)<option value="{{ $value }}" @selected($month === $value)>{{ ucfirst($label) }}</option>@endforeach</select></div>
   <div style="flex:1 1 220px"><label for="f-q">Cerca</label><input id="f-q" type="search" name="q" value="{{ $search }}" placeholder="Nome, email o telefono"></div>
   <div style="flex:0 1 240px"><label for="f-s">Mostra</label>
    <select id="f-s" name="stato"><option value="">Tutti i clienti</option>@foreach($filters as $key => $label)@continue($kosmos === null && in_array($key, $planFilters, true))<option value="{{ $key }}" @selected($state === $key)>{{ $label }}</option>@endforeach</select></div>
   <div><button class="accent">Filtra</button>@if($search !== '' || $state !== '' || $month !== now('Europe/Rome')->format('Y-m')) <a class="btn" href="/area/clienti">Azzera</a>@endif</div>
  </form>
  @if($kosmos !== null)
   <div class="cl-legend" aria-label="Legenda dei colori">
    <span class="cl-chip cl-ordered" title="{{ $stateInfo['ordered'][2] }}"><i></i>Contano nel mese di {{ $monthLabel }}: <b>{{ $tally['ordered'] + $tally['covered'] + $tally['expiring'] }}</b>@if($tally['ordered']) <small>({{ $tally['ordered'] }} con ordine del mese)</small>@endif</span>
    <span class="cl-chip cl-expiring" title="{{ $stateInfo['expiring'][2] }}"><i></i>Scadono a fine mese: <b>{{ $tally['expiring'] }}</b></span>
    <span class="cl-chip cl-zero" title="Senza ordine valido, scaduti o sotto il minimo"><i></i>Valgono 0: <b>{{ $tally['zero'] }}</b></span>
    <small class="muted">Nel conteggio ci sei anche tu, se i tuoi acquisti contano come cliente.</small>
   </div>
  @endif
  @if($rows->isEmpty() && ! $selfRow)<p class="muted" style="padding:14px 16px">Nessun cliente corrisponde ai filtri scelti ({{ $all->count() }} in totale).</p>@endif
  <div class="tbl-wrap"><table class="tbl cards">
   <thead><tr><th>Cliente</th><th>Contatti</th><th>Iscritto dal</th><th class="num">Ordini in {{ $monthLabel }}</th><th>Primo ordine</th><th>Ultimo ordine</th>@if($kosmos !== null)<th class="num">Ordine più alto</th><th>In {{ $monthLabel }}</th>@endif</tr></thead>
   <tbody>
   @foreach(collect([$selfRow])->filter()->concat($rows) as $r)
    @php($o = $monthOrders[$r->user_id] ?? null)
    @php($isSelf = (bool) $r->getAttribute('is_self'))
    @php($st = $states[$r->user_id][0] ?? null)
    @php($w = $states[$r->user_id][1] ?? 0)
    <tr @if($st !== null) class="{{ $stateInfo[$st][0] }}{{ $isSelf ? ' cl-self' : '' }}" @elseif($isSelf) class="cl-self" @endif>
     <td data-l="Cliente"><div class="who"><span class="avatar" style="width:36px;height:36px;font-size:13px">{{ \App\Support\Ui::initials($r->user?->profile?->fullName() ?: (string) $r->user?->name) }}</span><div style="text-align:left"><b>{{ $r->user?->profile?->fullName() ?: $r->user?->name }}</b>@if($isSelf)<span class="st st-ok">tu</span>@elseif($r->getAttribute('is_promoted'))<span class="st st-ok">ora incaricato</span>@elseif($r->user?->profile?->type === 'company')<span>azienda</span>@endif</div></div></td>
     <td data-l="Contatti">@if($r->getAttribute('is_promoted'))<a href="/area/rete">Il mio ramo</a>@else<a href="mailto:{{ $r->user?->email }}">{{ $r->user?->email }}</a>@if($r->user?->profile?->phone)<br><span class="muted">{{ $r->user->profile->phone }}</span>@endif @endif</td>
     <td data-l="Iscritto dal">{{ \App\Support\Ui::date($r->registered_at) }}</td>
     <td data-l="Ordini del mese" class="num">@if($o)<strong>{{ $o->n }}</strong> · € {{ $eur($o->spent) }}@elseif($r->getAttribute('is_promoted'))—@else<span class="st">nessuno</span>@endif</td>
     <td data-l="Primo ordine">{{ $o?->first_paid ? \App\Support\Ui::date(\Carbon\Carbon::parse($o->first_paid, 'UTC')) : '—' }}</td>
     <td data-l="Ultimo ordine">{{ $o?->last_paid ? \App\Support\Ui::date(\Carbon\Carbon::parse($o->last_paid, 'UTC')) : '—' }}</td>
     @if($kosmos !== null)
      <td data-l="Ordine più alto" class="num">{{ $o ? '€ '.$eur($o->biggest) : '—' }}</td>
      <td data-l="In {{ $monthLabel }}"><span class="cl-badge {{ $stateInfo[$st][0] }}" title="{{ $stateInfo[$st][2] }}">{{ $stateInfo[$st][1] }}@if($w > 1) · vale {{ $w }}@endif</span>@if($w > 0 && isset($validUntil[$r->user_id]))<br><small class="muted">Ordine fatto da cliente: vale fino al {{ $validUntil[$r->user_id]->format('d/m/Y') }}</small>@endif</td>
     @endif
    </tr>
   @endforeach
   </tbody>
  </table></div>
  @if($rows->lastPage() > 1)
  <p class="muted" style="padding:12px 16px;display:flex;gap:14px;align-items:center;flex-wrap:wrap">
   @if($rows->previousPageUrl())<a href="{{ $rows->previousPageUrl() }}">← Precedenti</a>@endif
   <span>Pagina {{ $rows->currentPage() }} di {{ $rows->lastPage() }} · {{ $rows->total() }} clienti</span>
   @if($rows->nextPageUrl())<a href="{{ $rows->nextPageUrl() }}">Successivi →</a>@endif
  </p>
  @endif
 </section>
@endif
@endsection
