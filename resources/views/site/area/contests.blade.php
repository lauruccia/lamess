@extends('site.layout')
@section('title','Contest — Lamèss')
@section('width','area')
@section('content')
@php
    $eur = fn ($v) => \App\Support\Money::eur($v);
    $fmt = fn ($n, $money) => $money ? '€ '.$eur((string) round($n, 2)) : rtrim(rtrim(number_format((float) $n, 2, ',', '.'), '0'), ',');
    $awardState = ['calculated' => ['In attesa di conferma', 'warn'], 'confirmed' => ['Confermato', 'info'], 'paid' => ['Accreditato', 'ok']];
@endphp
<div class="pg-head"><div><h1>Contest</h1><p class="sub">Bonus temporanei: vedi a che punto sei e cosa ti manca per il prossimo premio. I premi confermati vanno nella tua Tasca.</p></div></div>

@if(empty($items))
 <section class="panel"><div class="empty"><span class="ico">@include('site.area._i', ['n' => 'calendar'])</span><div><strong>Nessun contest in corso</strong><p>Quando parte un nuovo contest lo trovi qui, con il tuo avanzamento.</p></div></div></section>
@endif

<div class="split even">
@foreach($items as $it)
 @php($c = $it['contest'])
 <section class="panel ct">
  <header>
   <h2>{{ $c->name }}</h2>
   @if($it['state'] === 'running')<span class="st st-ok">{{ $it['days_left'] <= 1 ? 'Ultimo giorno' : 'Ancora '.$it['days_left'].' giorni' }}</span>
   @elseif($it['state'] === 'upcoming')<span class="st st-info">Dal {{ \App\Support\Ui::date($c->starts_at) }}</span>
   @else<span class="st">Terminato</span>@endif
  </header>
  <div class="panel-body">
   <p class="muted ct-goal">{{ $c->goalLabel() }} · dal {{ \App\Support\Ui::date($c->starts_at) }} al {{ \App\Support\Ui::date($c->ends_at) }}@if($c->goal_type === 'revenue') · {{ $c->scope === 'team' ? 'conta tutta la tua rete' : 'contano i tuoi clienti e i tuoi acquisti' }}@endif</p>
   @if($c->description)<p class="ct-desc">{{ $c->description }}</p>@endif

   @if($it['state'] !== 'upcoming')
    <div class="ct-now">
     @if($it['is_rank'])
      <strong>{{ count(array_filter($it['tiers'], fn ($t) => $t['reached'])) }}</strong><span>di {{ count($it['tiers']) }} qualifiche raggiunte</span>
     @else
      <strong>{{ $fmt($it['value'], $it['money']) }}</strong><span>{{ $c->goal_type === 'new_customers' ? 'nuovi clienti' : ($c->goal_type === 'new_team' ? 'nuovi incaricati' : 'di fatturato') }} finora</span>
     @endif
    </div>
    <div class="meter ok" role="progressbar" aria-valuenow="{{ $it['pct'] }}" aria-valuemin="0" aria-valuemax="100"><i style="width:{{ $it['pct'] }}%"></i></div>
    @if($it['next'] && $it['state'] === 'running')
     <p class="ct-next">
      @if($it['is_rank'])Prossimo traguardo: <strong>{{ $it['next']['label'] }}</strong> · premio € {{ $eur($it['next']['amount']) }}
      @else Ti {{ $it['next']['missing'] == 1 ? 'manca' : 'mancano' }} <strong>{{ $fmt($it['next']['missing'], $it['money']) }}</strong> per <strong>{{ $it['next']['label'] }}</strong> · premio € {{ $eur($it['next']['amount']) }}@endif
     </p>
    @elseif(! $it['next'])
     <p class="ct-next ok">Hai raggiunto tutte le soglie. Complimenti!</p>
    @endif
   @endif

   <ul class="ct-tiers">
    @foreach($it['tiers'] as $t)
     <li class="{{ $t['reached'] ? 'done' : '' }}"><span class="dot" aria-hidden="true">{{ $t['reached'] ? '✓' : '' }}</span><span class="lbl">{{ $t['label'] }}</span><span class="prize">€ {{ $eur($t['amount']) }}</span></li>
    @endforeach
   </ul>
   <p class="muted ct-mode">{{ $c->tier_mode === 'cumulative' ? 'I premi delle soglie raggiunte si sommano.' : 'Si paga la soglia più alta raggiunta.' }}@if($it['earning'] > 0 && $it['state'] !== 'upcoming') Finora ti spettano <strong>€ {{ $eur($it['earning']) }}</strong>.@endif</p>

   @if($it['awards']->isNotEmpty())
    <div class="ct-awards">
     @foreach($it['awards'] as $a)
      @php([$lbl, $cls] = $awardState[$a->status] ?? [$a->status, ''])
      <div><span>Premio «{{ $a->tier_label }}» · € {{ $eur($a->amount) }}</span><span class="st st-{{ $cls }}">{{ $lbl }}</span></div>
     @endforeach
    </div>
   @endif
  </div>
 </section>
@endforeach
</div>
<style>
.ct .panel-body{padding:16px 18px}
.ct-goal{margin:0 0 6px;font-size:13.5px}.ct-desc{margin:0 0 12px}
.ct-now{display:flex;align-items:baseline;gap:8px;margin:6px 0 8px}.ct-now strong{font:600 30px/1 var(--lm-font-text);font-variant-numeric:tabular-nums}.ct-now span{color:var(--muted)}
.ct-next{margin:10px 0 0}.ct-next.ok{color:var(--ok);font-weight:600}
.ct-tiers{list-style:none;margin:14px 0 6px;padding:0;display:grid;gap:6px}
.ct-tiers li{display:grid;grid-template-columns:22px 1fr auto;align-items:center;gap:10px;padding:8px 10px;border:1px solid var(--hair);border-radius:10px;background:#fff}
.ct-tiers li.done{background:var(--lm-ok-bg);border-color:transparent}
.ct-tiers .dot{width:20px;height:20px;border-radius:50%;border:2px solid var(--hair);display:grid;place-items:center;font-size:12px;color:#fff}
.ct-tiers .done .dot{background:var(--ok);border-color:var(--ok)}
.ct-tiers .prize{font-weight:600;font-variant-numeric:tabular-nums}
.ct-mode{margin:6px 0 0;font-size:13.5px}
.ct-awards{margin-top:12px;padding-top:12px;border-top:1px solid var(--hair);display:grid;gap:6px}
.ct-awards>div{display:flex;justify-content:space-between;gap:10px;align-items:center;flex-wrap:wrap}
</style>
@endsection
