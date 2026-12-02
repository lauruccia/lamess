@extends('site.layout')
@section('title','Contest — Lamèss')
@section('width','area')
@section('content')
@php
    $eur = fn ($v) => \App\Support\Money::eur($v);
    $fmt = fn ($n, $money) => $money ? '€ '.$eur((string) round($n, 2)) : rtrim(rtrim(number_format((float) $n, 2, ',', '.'), '0'), ',');
    $awardState = ['provisional' => ['Provvisorio', 'warn'], 'calculated' => ['In attesa di conferma', 'warn'], 'confirmed' => ['Confermato', 'info'], 'paid' => ['In Tasca', 'ok']];
    $running = collect($items)->where('state', 'running');
    $won = collect($items)->flatMap(fn ($i) => $i['awards'])->where('status', '!=', 'provisional')->sum(fn ($a) => (float) $a->amount);
    $earning = $running->sum('earning');
    $allKy = ! empty($items) && collect($items)->every(fn ($i) => $i['contest']->display_unit === 'ky');
    $hm = fn ($v) => $allKy ? \App\Support\Money::ky($v).' KY' : '€ '.$eur((string) $v);
    $nextPrize = $running->pluck('next')->filter()->sortBy('amount')->first();
@endphp

<section class="ct-hero">
 <div class="ct-hero-t"><span class="ct-hero-ico" aria-hidden="true">🏆</span><div><h1>Contest</h1><p>Sfide a tempo con premi. Raggiungi le soglie, ricevi il premio in Tasca.</p></div></div>
 <div class="ct-hero-k">
  <div><b>{{ $running->count() }}</b><span>in corso</span></div>
  <div><b>{{ $hm($earning) }}</b><span>in conquista</span></div>
  <div><b>{{ $hm($won) }}</b><span>maturati</span></div>
 </div>
</section>

@if(empty($items))
 <section class="panel"><div class="empty"><span class="ico">@include('site.area._i', ['n' => 'calendar'])</span><div><strong>Nessun contest in corso</strong><p>Quando parte una nuova sfida la trovi qui, con il tuo avanzamento.</p></div></div></section>
@endif

@foreach($items as $it)
 @php
  $c = $it['contest'];
  $n = count($it['tiers']);
  $topT = $it['is_rank'] ? 1 : max(1.0, (float) end($it['tiers'])['target']);
  $reachedN = count(array_filter($it['tiers'], fn ($t) => $t['reached']));
  $unit = $c->goal_type === 'new_customers' ? 'nuovi clienti' : ($c->goal_type === 'new_team' ? 'nuovi incaricati' : ($c->goal_type === 'revenue' ? 'di fatturato' : 'qualifiche'));
  $missing = $it['next']['missing'] ?? null;
  $close = $it['next'] && $it['state'] === 'running' && (($it['is_rank'] ? false : ($missing !== null && $missing <= max(1, $topT * 0.15))));
 @endphp
 <article class="ctc {{ $it['state'] }}">
  <header class="ctc-h">
   <div>
    <span class="ctc-kind">{{ $c->goalLabel() }}@if($c->goal_type === 'revenue') · {{ $c->scope === 'team' ? 'tutta la tua rete' : 'i tuoi acquisti e clienti' }}@endif</span>
    <h2>{{ $c->name }}</h2>
    @if($c->description)<p>{{ $c->description }}</p>@endif
   </div>
   <div class="ctc-time">
    @if($it['state'] === 'running')<b>{{ $it['days_left'] }}</b><span>{{ $it['days_left'] == 1 ? 'giorno rimasto' : 'giorni rimasti' }}</span>
    @elseif($it['state'] === 'upcoming')<b>Presto</b><span>dal {{ \App\Support\Ui::date($c->starts_at) }}</span>
    @else<b>Finito</b><span>il {{ \App\Support\Ui::date($c->ends_at) }}</span>@endif
   </div>
  </header>

  <div class="ctc-b">
   <div class="ctc-l">
   @if($it['state'] !== 'upcoming')
    <div class="ctc-now">
     <div class="ctc-big">@if($it['is_rank']){{ $reachedN }}<small> / {{ $n }}</small>@else{{ $fmt($it['value'], $it['money']) }}@endif</div>
     <div class="ctc-big-l">@if($it['is_rank'])qualifiche raggiunte @else{{ $unit }} finora @endif</div>
     @if($it['next'] && $it['state'] === 'running' && ! $it['is_rank'])
      <div class="ctc-msg {{ $close ? 'hot' : '' }}">
       @if($it['is_rank'])🎯 Prossimo traguardo: <b>{{ $it['next']['label'] }}</b> · {{ $c->money($it['next']['amount']) }}
       @elseif($close)🔥 Ci sei quasi! {{ $missing == 1 ? 'Manca solo' : 'Mancano solo' }} <b>{{ $fmt($missing, $it['money']) }}</b> per <b>{{ $it['next']['label'] }}</b> ({{ $c->money($it['next']['amount']) }})
       @else🎯 {{ $missing == 1 ? 'Manca' : 'Mancano' }} <b>{{ $fmt($missing, $it['money']) }}</b> per <b>{{ $it['next']['label'] }}</b> · {{ $c->money($it['next']['amount']) }}@endif
      </div>
     @elseif(! $it['next'])
      <div class="ctc-msg win">🎉 Tutte le soglie raggiunte: complimenti!</div>
     @endif
    </div>

    <div class="ctc-track" role="progressbar" aria-valuenow="{{ $it['pct'] }}" aria-valuemin="0" aria-valuemax="100" aria-label="Avanzamento nel contest">
     <div class="ctc-fill" style="--w:{{ $it['pct'] }}%"><span class="ctc-pin">{{ $it['pct'] }}%</span></div>
     @foreach($it['tiers'] as $i => $t)
      @php($pos = $it['is_rank'] ? (($i + 1) / $n) * 100 : min(100, $t['target'] / $topT * 100))
      <span class="ctc-mk {{ $t['reached'] ? 'on' : '' }}" style="left:{{ $pos }}%" data-l="{{ $it['is_rank'] ? $t['label'] : $fmt($t['target'], $it['money']) }}" title="{{ $t['label'] }} · {{ $c->money($t['amount']) }}">{{ $t['reached'] ? '✓' : '' }}</span>
     @endforeach
    </div>
   @endif
   </div>

   <div class="ctc-r">
   <div class="ctc-tiers">
    @foreach($it['tiers'] as $t)
     @php($isNext = $it['next'] && $it['next']['key'] === $t['key'] && $it['state'] === 'running')
     <div class="ctc-t {{ $t['reached'] ? 'done' : ($isNext ? 'next' : '') }}">
      <span class="ctc-medal" aria-hidden="true">{{ $t['reached'] ? '🏆' : ($isNext ? '🎯' : '🔒') }}</span>
      <div class="ctc-t-n">{{ $t['label'] }}</div>
      <div class="ctc-t-p">{{ $c->money($t['amount']) }}</div>
      <div class="ctc-t-s">{{ $t['reached'] ? 'Conquistato' : ($isNext ? 'Prossimo' : 'Da sbloccare') }}</div>
     </div>
    @endforeach
   </div>
   </div>

   <p class="ctc-rule">{{ $c->tier_mode === 'cumulative' ? 'I premi delle soglie raggiunte si sommano.' : 'Si paga la soglia più alta raggiunta.' }}@if($it['earning'] > 0 && $it['state'] !== 'upcoming') Finora ti spettano <b>{{ $c->money($it['earning']) }}</b>.@endif @if($c->goal_type === 'rank' && $c->rank_mode === 'hold') Vale se mantieni la qualifica per almeno {{ $c->hold_months }} {{ $c->hold_months == 1 ? 'mese' : 'mesi' }} ({{ $c->hold_from === 'start' ? 'dall\'inizio del contest' : 'da quando l\'hai ottenuta' }}){{ $c->include_granted ? '' : ', con i requisiti del piano' }}.@endif @if($c->goal_type === 'rank' && $c->rank_mode === 'earned') Conta quando raggiungi i requisiti della qualifica (ad esempio i clienti richiesti), anche se hai già una qualifica più alta assegnata.@endif @if($c->needsMaturity()) Il premio è provvisorio e si sblocca dopo {{ $c->payout_after_months }} {{ $c->payout_after_months == 1 ? 'mese' : 'mesi' }} se mantieni o incrementi la qualifica.@endif @if($c->goal_type === 'new_customers' && $c->min_order) Conta il primo ordine da almeno € {{ $eur($c->min_order) }} (IVA inclusa).@endif Dal {{ \App\Support\Ui::date($c->starts_at) }} al {{ \App\Support\Ui::date($c->ends_at) }}.</p>

   @if($it['awards']->isNotEmpty())
    <div class="ctc-aw">
     <h3>I tuoi premi</h3>
     @foreach($it['awards'] as $a)
      @php([$lbl, $cls] = $awardState[$a->status] ?? [$a->status, ''])
      <div><span>🎁 «{{ $a->tier_label }}» · <b>{{ $c->money($a->amount) }}</b></span><span class="st st-{{ $cls }}">{{ $lbl }}@if($a->status === 'provisional' && $a->matures_at) · dal {{ \App\Support\Ui::date($a->matures_at) }}@endif</span></div>
     @endforeach
    </div>
   @endif
  </div>
 </article>
@endforeach

<style>
.ct-hero{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px 20px;margin:0 0 14px;padding:14px 20px;border-radius:16px;color:#fff;background:radial-gradient(circle at 92% 0,#e3b48f 0,transparent 40%),linear-gradient(120deg,#7a2530,#a8472f 60%,#c2663a);box-shadow:0 8px 22px rgb(140 47 57/.22)}
.ct-hero-t{display:flex;align-items:center;gap:12px;min-width:0}.ct-hero-ico{font-size:36px;line-height:1;filter:drop-shadow(0 3px 6px rgb(0 0 0/.25))}
.ct-hero h1{margin:0;color:#fff;text-shadow:0 1px 3px rgb(0 0 0/.25);font-size:clamp(24px,3vw,30px);line-height:1.1}.ct-hero p{margin:2px 0 0;opacity:.92;font-size:14px;max-width:48ch;line-height:1.35}
.ct-hero-k{display:flex;gap:8px}.ct-hero-k>div{min-width:96px;padding:6px 12px;border-radius:12px;background:rgb(0 0 0/.18);text-align:center}
.ct-hero-k b{display:block;font:700 19px/1.2 var(--lm-font-text);font-variant-numeric:tabular-nums}.ct-hero-k span{font-size:11.5px;opacity:.92}
.ctc{margin:0 0 14px;background:#fff;border:1px solid var(--hair);border-radius:16px;box-shadow:var(--sh-md);overflow:hidden}
.ctc.ended{opacity:.85}
.ctc-h{display:flex;justify-content:space-between;gap:12px;align-items:center;padding:12px 18px;background:linear-gradient(100deg,#fbeee6,#fff);border-bottom:1px solid var(--hair)}
.ctc-kind{font-size:11.5px;font-weight:700;letter-spacing:.07em;text-transform:uppercase;color:var(--lm-terracotta)}
.ctc-h h2{margin:0;font:400 clamp(21px,2.3vw,26px)/1.15 var(--lm-font-display)}.ctc-h p{margin:2px 0 0;color:var(--muted);font-size:14px;line-height:1.35}
.ctc-time{flex:none;display:flex;align-items:baseline;gap:6px;padding:6px 12px;border-radius:12px;background:var(--lm-terracotta);color:#fff;white-space:nowrap}
.ctc.ended .ctc-time{background:#8b8279}.ctc.upcoming .ctc-time{background:#4a7a9b}
.ctc-time b{font:700 24px/1 var(--lm-font-text)}.ctc-time span{font-size:12.5px;opacity:.92}
.ctc-b{display:grid;grid-template-columns:minmax(0,1.15fr) minmax(0,1fr);gap:10px 26px;padding:14px 18px 14px}
.ctc-l{min-width:0}.ctc-r{min-width:0}.ctc-rule,.ctc-aw{grid-column:1/-1}
.ctc-now{display:flex;flex-wrap:wrap;align-items:baseline;gap:2px 10px;margin:0 0 4px}
.ctc-big{font:700 clamp(32px,4.2vw,42px)/1 var(--lm-font-text);font-variant-numeric:tabular-nums;color:var(--lm-brown,#5a3a4f)}.ctc-big small{font-size:.5em;opacity:.55}
.ctc-big-l{color:var(--muted);font-size:15px}
.ctc-msg{flex-basis:100%;margin-top:6px;padding:8px 12px;border-radius:10px;background:#f6efe9;font-size:14.5px;line-height:1.4}
.ctc-msg.hot{background:#fff1d6;color:#7a4300;animation:ctp 1.8s ease-in-out infinite}.ctc-msg.win{background:var(--lm-ok-bg);color:var(--ok);font-weight:600}
.ctc-track{position:relative;height:14px;margin:30px 12px 30px 0;border-radius:99px;background:#eadfd8}
.ctc-fill{position:absolute;inset:0 auto 0 0;width:0;max-width:100%;border-radius:99px;background:linear-gradient(90deg,#c2663a,#e3b48f);animation:ctw 1.1s cubic-bezier(.2,.8,.2,1) forwards}
.ctc-pin{position:absolute;right:0;top:-25px;transform:translateX(50%);padding:1px 8px;border-radius:99px;background:var(--lm-brown,#5a3a4f);color:#fff;font-size:11.5px;font-weight:700}
.ctc-mk{position:absolute;top:50%;width:22px;height:22px;margin:-11px 0 0 -11px;border-radius:50%;background:#fff;border:3px solid #cdbfb4;display:grid;place-items:center;font-size:11px;font-weight:800;color:#fff}
.ctc-mk.on{background:var(--ok);border-color:var(--ok)}
.ctc-mk::after{content:attr(data-l);position:absolute;top:24px;left:50%;transform:translateX(-50%);font-size:11.5px;font-weight:600;color:var(--muted);white-space:nowrap}
.ctc-mk:last-of-type::after{transform:translateX(-80%)}
.ctc-tiers{display:grid;gap:6px}
.ctc-t{display:grid;grid-template-columns:30px minmax(0,1fr) auto;grid-template-areas:"m n p" "m s p";align-items:center;column-gap:10px;padding:7px 12px;border:2px dashed #d9cdc3;border-radius:12px;background:#fcfaf8;color:#8b8279}
.ctc-medal{grid-area:m;font-size:24px;line-height:1;filter:grayscale(1);opacity:.6;text-align:center}
.ctc-t-n{grid-area:n;font-weight:600;color:var(--ink,#2b2b2b);line-height:1.2;overflow-wrap:anywhere}.ctc-t-p{grid-area:p;font:700 17px/1.2 var(--lm-font-text);font-variant-numeric:tabular-nums;white-space:nowrap}
.ctc-t-s{grid-area:s;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.06em;line-height:1.2}
.ctc-t.done{border:2px solid #e0a82e;background:linear-gradient(160deg,#fff8e1,#fff);color:#7a5a00;box-shadow:0 4px 12px rgb(224 168 46/.22)}
.ctc-t.done .ctc-medal{filter:none;opacity:1;animation:ctb 1.6s ease-in-out infinite}
.ctc-t.next{border:2px solid var(--lm-terracotta);background:#fff4ee;color:var(--lm-terracotta)}
.ctc-t.next .ctc-medal{filter:none;opacity:1}
.ctc-rule{margin:0;color:var(--muted);font-size:13px;line-height:1.4}
.ctc-aw{padding:10px 12px;border-radius:12px;background:#f6faf4;border:1px solid #d6e6cf;display:grid;gap:5px;font-size:14px}
.ctc-aw h3{margin:0;font-size:14px}.ctc-aw>div{display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap}
@keyframes ctw{to{width:var(--w)}}
@keyframes ctp{0%,100%{transform:scale(1)}50%{transform:scale(1.02)}}
@keyframes ctb{0%,100%{transform:translateY(0)}50%{transform:translateY(-3px)}}
@media (prefers-reduced-motion:reduce){.ctc-fill{animation:none;width:var(--w)}.ctc-msg.hot,.ctc-t.done .ctc-medal{animation:none}}
@media (max-width:820px){.ctc-b{grid-template-columns:minmax(0,1fr);gap:8px;padding:12px 14px}}
@media (max-width:560px){
 .ct-hero{padding:12px 14px;gap:8px}.ct-hero-ico{font-size:28px}.ct-hero p{display:none}
 .ct-hero-k{width:100%;gap:6px}.ct-hero-k>div{flex:1;min-width:0;padding:6px 6px}.ct-hero-k b{font-size:16px}
 .ctc-h{padding:10px 14px;align-items:flex-start}.ctc-h>div:first-child{min-width:0}
 .ctc-time{flex-direction:column;align-items:center;gap:0;padding:5px 10px}.ctc-time b{font-size:21px}.ctc-time span{font-size:11px}
 .ctc-t{padding:6px 10px;column-gap:8px}.ctc-t-p{font-size:16px}
}
</style>
@endsection
