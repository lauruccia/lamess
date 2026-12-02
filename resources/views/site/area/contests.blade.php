@extends('site.layout')
@section('title','Contest — Lamèss')
@section('width','area')
@section('content')
@php
    $eur = fn ($v) => \App\Support\Money::eur($v);
    $fmt = fn ($n, $money) => $money ? '€ '.$eur((string) round($n, 2)) : rtrim(rtrim(number_format((float) $n, 2, ',', '.'), '0'), ',');
    $awardState = ['calculated' => ['In attesa di conferma', 'warn'], 'confirmed' => ['Confermato', 'info'], 'paid' => ['In Tasca', 'ok']];
    $running = collect($items)->where('state', 'running');
    $won = collect($items)->flatMap(fn ($i) => $i['awards'])->sum(fn ($a) => (float) $a->amount);
    $earning = $running->sum('earning');
    $nextPrize = $running->pluck('next')->filter()->sortBy('amount')->first();
@endphp

<section class="ct-hero">
 <div class="ct-hero-t"><span class="ct-hero-ico" aria-hidden="true">🏆</span><div><h1>Contest</h1><p>Sfide a tempo con premi in euro. Raggiungi le soglie, ricevi il premio in Tasca.</p></div></div>
 <div class="ct-hero-k">
  <div><b>{{ $running->count() }}</b><span>{{ $running->count() === 1 ? 'contest in corso' : 'contest in corso' }}</span></div>
  <div><b>€ {{ $eur((string) $earning) }}</b><span>che stai conquistando</span></div>
  <div><b>€ {{ $eur((string) $won) }}</b><span>premi maturati</span></div>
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
   @if($it['state'] !== 'upcoming')
    <div class="ctc-now">
     <div class="ctc-big">@if($it['is_rank']){{ $reachedN }}<small> / {{ $n }}</small>@else{{ $fmt($it['value'], $it['money']) }}@endif</div>
     <div class="ctc-big-l">@if($it['is_rank'])qualifiche raggiunte @else{{ $unit }} finora @endif</div>
     @if($it['next'] && $it['state'] === 'running')
      <div class="ctc-msg {{ $close ? 'hot' : '' }}">
       @if($it['is_rank'])🎯 Prossimo traguardo: <b>{{ $it['next']['label'] }}</b> · € {{ $eur($it['next']['amount']) }}
       @elseif($close)🔥 Ci sei quasi! {{ $missing == 1 ? 'Manca solo' : 'Mancano solo' }} <b>{{ $fmt($missing, $it['money']) }}</b> per <b>{{ $it['next']['label'] }}</b> (€ {{ $eur($it['next']['amount']) }})
       @else🎯 {{ $missing == 1 ? 'Manca' : 'Mancano' }} <b>{{ $fmt($missing, $it['money']) }}</b> per <b>{{ $it['next']['label'] }}</b> · € {{ $eur($it['next']['amount']) }}@endif
      </div>
     @elseif(! $it['next'])
      <div class="ctc-msg win">🎉 Tutte le soglie raggiunte: complimenti!</div>
     @endif
    </div>

    <div class="ctc-track" role="progressbar" aria-valuenow="{{ $it['pct'] }}" aria-valuemin="0" aria-valuemax="100" aria-label="Avanzamento nel contest">
     <div class="ctc-fill" style="--w:{{ $it['pct'] }}%"><span class="ctc-pin">{{ $it['pct'] }}%</span></div>
     @foreach($it['tiers'] as $i => $t)
      @php($pos = $it['is_rank'] ? (($i + 1) / $n) * 100 : min(100, $t['target'] / $topT * 100))
      <span class="ctc-mk {{ $t['reached'] ? 'on' : '' }}" style="left:{{ $pos }}%" title="{{ $t['label'] }} · € {{ $eur($t['amount']) }}">{{ $t['reached'] ? '✓' : '' }}</span>
     @endforeach
    </div>
   @endif

   <div class="ctc-tiers">
    @foreach($it['tiers'] as $t)
     @php($isNext = $it['next'] && $it['next']['key'] === $t['key'] && $it['state'] === 'running')
     <div class="ctc-t {{ $t['reached'] ? 'done' : ($isNext ? 'next' : '') }}">
      <span class="ctc-medal" aria-hidden="true">{{ $t['reached'] ? '🏆' : ($isNext ? '🎯' : '🔒') }}</span>
      <div class="ctc-t-n">{{ $t['label'] }}</div>
      <div class="ctc-t-p">€ {{ $eur($t['amount']) }}</div>
      <div class="ctc-t-s">{{ $t['reached'] ? 'Conquistato' : ($isNext ? 'Prossimo' : 'Da sbloccare') }}</div>
     </div>
    @endforeach
   </div>

   <p class="ctc-rule">{{ $c->tier_mode === 'cumulative' ? 'I premi delle soglie raggiunte si sommano.' : 'Si paga la soglia più alta raggiunta.' }}@if($it['earning'] > 0 && $it['state'] !== 'upcoming') Finora ti spettano <b>€ {{ $eur($it['earning']) }}</b>.@endif @if($c->goal_type === 'new_customers' && $c->min_order) Conta il primo ordine da almeno € {{ $eur($c->min_order) }} (IVA inclusa).@endif Dal {{ \App\Support\Ui::date($c->starts_at) }} al {{ \App\Support\Ui::date($c->ends_at) }}.</p>

   @if($it['awards']->isNotEmpty())
    <div class="ctc-aw">
     <h3>I tuoi premi</h3>
     @foreach($it['awards'] as $a)
      @php([$lbl, $cls] = $awardState[$a->status] ?? [$a->status, ''])
      <div><span>🎁 «{{ $a->tier_label }}» · <b>€ {{ $eur($a->amount) }}</b></span><span class="st st-{{ $cls }}">{{ $lbl }}</span></div>
     @endforeach
    </div>
   @endif
  </div>
 </article>
@endforeach

<style>
.ct-hero{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:18px 28px;margin:0 0 22px;padding:22px 26px;border-radius:20px;color:#fff;background:radial-gradient(circle at 12% 0,#e3b48f 0,transparent 45%),linear-gradient(120deg,#8c2f39,#c2663a);box-shadow:0 14px 34px rgb(140 47 57/.25)}
.ct-hero-t{display:flex;align-items:center;gap:16px}.ct-hero-ico{font-size:50px;line-height:1;filter:drop-shadow(0 4px 8px rgb(0 0 0/.25))}
.ct-hero h1{margin:0;color:#fff;font-size:clamp(28px,3.4vw,38px)}.ct-hero p{margin:4px 0 0;opacity:.92;max-width:46ch}
.ct-hero-k{display:flex;gap:12px;flex-wrap:wrap}.ct-hero-k>div{min-width:130px;padding:10px 16px;border-radius:14px;background:rgb(255 255 255/.16);backdrop-filter:blur(2px)}
.ct-hero-k b{display:block;font:700 24px/1.2 var(--lm-font-text);font-variant-numeric:tabular-nums}.ct-hero-k span{font-size:12.5px;opacity:.9}
.ctc{margin:0 0 22px;background:#fff;border:1px solid var(--hair);border-radius:20px;box-shadow:var(--sh-md);overflow:hidden}
.ctc.ended{opacity:.85}
.ctc-h{display:flex;justify-content:space-between;gap:16px;align-items:flex-start;padding:20px 24px;background:linear-gradient(100deg,#fbeee6,#fff);border-bottom:1px solid var(--hair)}
.ctc-kind{font-size:12px;font-weight:700;letter-spacing:.07em;text-transform:uppercase;color:var(--lm-terracotta)}
.ctc-h h2{margin:2px 0 4px;font:400 clamp(24px,2.6vw,30px)/1.15 var(--lm-font-display)}.ctc-h p{margin:0;color:var(--muted);max-width:60ch}
.ctc-time{flex:none;text-align:center;min-width:104px;padding:10px 14px;border-radius:14px;background:var(--lm-terracotta);color:#fff}
.ctc.ended .ctc-time{background:#8b8279}.ctc.upcoming .ctc-time{background:#4a7a9b}
.ctc-time b{display:block;font:700 30px/1.1 var(--lm-font-text)}.ctc-time span{font-size:12.5px;opacity:.92}
.ctc-b{padding:22px 24px 20px}
.ctc-now{display:flex;flex-wrap:wrap;align-items:baseline;gap:6px 14px;margin:0 0 6px}
.ctc-big{font:700 clamp(38px,5vw,52px)/1 var(--lm-font-text);font-variant-numeric:tabular-nums;color:var(--lm-brown,#5a3a4f)}.ctc-big small{font-size:.5em;opacity:.55}
.ctc-big-l{color:var(--muted);font-size:16px}
.ctc-msg{flex-basis:100%;margin-top:6px;padding:10px 14px;border-radius:12px;background:#f6efe9;font-size:15.5px}
.ctc-msg.hot{background:#fff1d6;color:#7a4300;animation:ctp 1.8s ease-in-out infinite}.ctc-msg.win{background:var(--lm-ok-bg);color:var(--ok);font-weight:600}
.ctc-track{position:relative;height:18px;margin:34px 10px 54px 0;border-radius:99px;background:#eadfd8}
.ctc-fill{position:absolute;inset:0 auto 0 0;width:0;max-width:100%;border-radius:99px;background:linear-gradient(90deg,#c2663a,#e3b48f);animation:ctw 1.1s cubic-bezier(.2,.8,.2,1) forwards}
.ctc-pin{position:absolute;right:0;top:-30px;transform:translateX(50%);padding:2px 9px;border-radius:99px;background:var(--lm-brown,#5a3a4f);color:#fff;font-size:12px;font-weight:700}
.ctc-mk{position:absolute;top:50%;width:26px;height:26px;margin:-13px 0 0 -13px;border-radius:50%;background:#fff;border:3px solid #cdbfb4;display:grid;place-items:center;font-size:13px;font-weight:800;color:#fff}
.ctc-mk.on{background:var(--ok);border-color:var(--ok)}
.ctc-tiers{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin:0 0 14px}
.ctc-t{padding:14px 12px;border:2px dashed #d9cdc3;border-radius:16px;text-align:center;background:#fcfaf8;color:#8b8279}
.ctc-medal{display:block;font-size:30px;line-height:1;margin-bottom:6px;filter:grayscale(1);opacity:.6}
.ctc-t-n{font-weight:600;color:var(--ink,#2b2b2b)}.ctc-t-p{font:700 20px/1.3 var(--lm-font-text);font-variant-numeric:tabular-nums}
.ctc-t-s{font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.06em}
.ctc-t.done{border:2px solid #e0a82e;background:linear-gradient(160deg,#fff8e1,#fff);color:#7a5a00;box-shadow:0 6px 16px rgb(224 168 46/.25)}
.ctc-t.done .ctc-medal{filter:none;opacity:1;animation:ctb 1.6s ease-in-out infinite}
.ctc-t.next{border:2px solid var(--lm-terracotta);background:#fff4ee;color:var(--lm-terracotta);animation:ctp 1.8s ease-in-out infinite}
.ctc-t.next .ctc-medal{filter:none;opacity:1}
.ctc-rule{margin:0;color:var(--muted);font-size:14px}
.ctc-aw{margin-top:16px;padding:14px 16px;border-radius:14px;background:#f6faf4;border:1px solid #d6e6cf;display:grid;gap:8px}
.ctc-aw h3{margin:0;font-size:15px}.ctc-aw>div{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap}
@keyframes ctw{to{width:var(--w)}}
@keyframes ctp{0%,100%{transform:scale(1)}50%{transform:scale(1.025)}}
@keyframes ctb{0%,100%{transform:translateY(0)}50%{transform:translateY(-4px)}}
@media (prefers-reduced-motion:reduce){.ctc-fill{animation:none;width:var(--w)}.ctc-msg.hot,.ctc-t.next,.ctc-t.done .ctc-medal{animation:none}}
@media (max-width:640px){.ctc-h{flex-direction:column}.ctc-time{align-self:flex-start}.ctc-b,.ctc-h{padding-left:16px;padding-right:16px}}
</style>
@endsection
