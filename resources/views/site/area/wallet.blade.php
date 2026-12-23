@extends('site.layout')
@section('title','Tasca — Lamèss')
@section('width','area')
@push('styles')
<style>
.w-page [hidden]{display:none!important}
.w-cards{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px;margin:0 0 18px}
.w-card{position:relative;display:flex;flex-direction:column;gap:3px;padding:16px 18px 16px 21px;background:var(--white);border:1px solid var(--hair);border-radius:var(--r);box-shadow:var(--sh-sm);overflow:hidden;min-width:0}
.w-card::before{content:'';position:absolute;inset:0 auto 0 0;width:3px;background:linear-gradient(180deg,var(--lm-terracotta),var(--lm-sand))}
.w-card.ky::before{background:linear-gradient(180deg,#d98a1b,#f0c36a)}
.w-card small{font-size:12.5px;font-weight:600;color:var(--muted)}
.w-card .big{font:600 30px/1.15 var(--lm-font-text);letter-spacing:-.01em;font-variant-numeric:tabular-nums;overflow-wrap:anywhere}
.w-card .cap{font-size:13px;color:var(--ok);font-weight:600}
.w-card .meta{margin-top:4px;font-size:13px;line-height:1.5;color:var(--muted)}
.w-card .btn{align-self:flex-start;margin-top:10px;padding:9px 18px;font-size:14px}
.w-split{display:grid;grid-template-columns:minmax(0,1fr) clamp(340px,28vw,460px);gap:20px;align-items:start}
.w-main{grid-column:1;grid-row:1;display:grid;gap:18px;min-width:0}
.w-side{grid-column:2;grid-row:1;display:grid;gap:18px;min-width:0}
.w-bar{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.w-bar>span{font-size:13px;font-weight:600;color:var(--muted)}
.w-chips{display:inline-flex;gap:6px}
.w-chips button{border:1.5px solid var(--hair);background:var(--white);border-radius:999px;padding:7px 15px;font:600 13.5px var(--lm-font-text);cursor:pointer;color:inherit;margin:0}
.w-chips button[aria-pressed="true"]{background:var(--ink,#1b1511);border-color:var(--ink,#1b1511);color:#fff}
.w-main .item{flex-wrap:wrap}
.w-none{margin:0;padding:16px 18px;color:var(--muted);font-size:14px}
#prelievo{scroll-margin-top:150px}
.w-opts{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin:6px 0 0;align-items:stretch}
.w-opts .w-opt{position:relative;display:block;margin:0!important;padding:0;cursor:pointer}
.w-opt input{position:absolute;opacity:0;inset:0;margin:0;cursor:pointer}
.w-opts .w-opt span{display:block;height:100%;box-sizing:border-box;margin:0;border:1.5px solid var(--hair);border-radius:12px;padding:10px 12px;background:var(--white);transition:border-color .15s,background .15s}
.w-opt b{display:block;font-size:15px}
.w-opt em{display:block;font-style:normal;font-size:12.5px;color:var(--muted);margin-top:1px}
.w-opt input:checked+span{border-color:var(--lm-terracotta);background:#fff3ec}
.w-opt input:focus-visible+span{outline:2px solid var(--lm-terracotta);outline-offset:2px}
.w-amt{display:flex;gap:8px;align-items:stretch}
.w-amt input{flex:1;min-width:0;margin:0}
.w-amt button{margin:0;padding:0 16px;border:1.5px solid var(--hair);border-radius:12px;background:var(--white);font:600 14px var(--lm-font-text);cursor:pointer;color:inherit}
.w-warn{margin:10px 0 0;padding:10px 12px;border-radius:10px;background:#fdf1e3;color:#8a5a12;font-size:13.5px;line-height:1.45}
.w-help{margin:8px 0 0;font-size:13px;line-height:1.5;color:var(--muted)}
.w-submit{width:100%;text-align:center}
.w-submit[disabled]{opacity:.45;cursor:not-allowed}
@media(max-width:980px){
 .w-split{display:flex;flex-direction:column;gap:18px}
 .w-main,.w-side{display:contents}
 .w-form{order:1}.w-bar{order:2}.w-reqs{order:3}.w-movs{order:4}.w-docs{order:5}.w-disc{order:6}
}
@media(max-width:520px){
 .w-cards{grid-template-columns:minmax(0,1fr);gap:10px}
 .w-card .big{font-size:26px}
 .w-card .btn{align-self:stretch;text-align:center}
 #prelievo{scroll-margin-top:90px}
}
</style>
@endpush
@section('content')
@php
    $asOther = \App\Domain\Access\Impersonation::active(request());
    $eur = fn ($v) => \App\Support\Money::eur($v);
    $ky = fn ($v) => \App\Support\Money::ky($v);
    // valori pronti per il pulsante «Tutto» (virgola decimale, come li accetta il modulo)
    $maxEur = str_replace('.', ',', (string) $s['available']);
    $maxKy = str_replace('.', ',', rtrim(rtrim((string) $sKy['available'], '0'), '.') ?: '0');
    $wCur = old('currency') ? (old('currency') === 'ky' ? 'ky' : 'eur') : (((float) $s['available'] <= 0 && (float) $sKy['available'] > 0) ? 'ky' : 'eur');
@endphp
<div class="w-page">
<div class="pg-head"><div><h1>Tasca</h1><p class="sub">I tuoi compensi in euro e in KMoney: saldo, prelievi e documenti.</p></div></div>
@if(session('status'))<div class="note note-ok"><div>{{ session('status') }}</div></div>@endif
@error('impersonation')<div class="note note-err"><div>{{ $message }}</div></div>@enderror
@if((float) $s['blocked'] != 0)
 <div class="note"><div><strong>€ {{ $eur($s['blocked']) }} bloccati</strong>{{ implode(', ', $s['reasons']) }}</div><a class="btn" href="/area/onboarding">Completa i dati</a></div>
@elseif($s['reasons'])
 <div class="note note-info"><div><strong>Per prelevare</strong>{{ implode(', ', $s['reasons']) }}</div></div>
@endif

<div class="w-cards">
 <section class="w-card" aria-label="Saldo in euro">
  <small>Compensi in euro</small>
  <span class="big">€ {{ $eur($s['available']) }}</span>
  <span class="cap">disponibili per il prelievo</span>
  <span class="meta">Saldo € {{ $eur($s['balance']) }}@if((float) $s['reserved'] != 0) · € {{ $eur($s['reserved']) }} già richiesti @endif @if((float) $s['blocked'] != 0) · € {{ $eur($s['blocked']) }} bloccati @endif</span>
  @if($enabled)<button type="button" class="btn" data-pick="eur">Preleva in euro</button>@endif
 </section>
 <section class="w-card ky" aria-label="Saldo in KY">
  <small>KMoney (KY) · conteggiati a parte</small>
  <span class="big">{{ $ky($sKy['available']) }} KY</span>
  <span class="cap">disponibili per il prelievo</span>
  <span class="meta">Saldo {{ $ky($sKy['balance']) }} KY @if((float) $sKy['reserved'] != 0) · {{ $ky($sKy['reserved']) }} KY già richiesti @endif</span>
  @if($enabled)<button type="button" class="btn" data-pick="ky">Preleva in KY</button>@endif
 </section>
</div>

@if(($tascaOn ?? false) && (float) $tascaUsable > 0)
 <div class="note note-info"><div><strong>Usa i compensi nel negozio: +{{ $tascaBonus }}%</strong>Hai € {{ $eur($tascaUsable) }} utilizzabili (mesi chiusi, senza trattenute): al checkout valgono € {{ $eur((float) $tascaUsable * (1 + $tascaBonus / 100)) }} di prodotti. La scelta è definitiva e quei compensi non si prelevano più.</div><a class="btn" href="/negozio">Vai al negozio</a></div>
@endif

<div class="w-split">
 <div class="w-main">
  <div class="w-bar w-bar-top"><span>Mostra</span>
   <span class="w-chips" role="group" aria-label="Filtra per valuta"><button type="button" data-wf="all" aria-pressed="true">Tutto</button><button type="button" data-wf="eur" aria-pressed="false">€ Euro</button><button type="button" data-wf="ky" aria-pressed="false">KY</button></span>
  </div>
  <section class="panel w-reqs" data-wgroup>
   <header><h2>Le mie richieste</h2></header>
   @if($requests->isEmpty())
    <div class="empty"><span class="ico">@include('site.area._i', ['n' => 'wallet'])</span><div><strong>Nessuna richiesta</strong><p>Quando chiedi un prelievo lo segui qui, fino al pagamento.</p></div></div>
   @else
    <div class="list">
     @foreach($requests as $r)
      <div class="item" data-cur="{{ $r->currency ?: 'eur' }}">
       <span class="main"><span class="t">{{ $r->grossLabel() }} <span class="st st-{{ in_array($r->status, ['paid','approved'], true) ? 'ok' : ($r->status === 'rejected' ? 'err' : 'warn') }}">{{ \App\Support\StatusLabels::label($r->status) }}</span></span>
        <span class="m">Richiesta il {{ \App\Support\Ui::date($r->requested_at) }}@if($r->isKy()) · in KMoney, pagata a mano dall'amministrazione @else · netto previsto € {{ $eur($r->net) }}@if((float) $r->withholding) (ritenuta € {{ $eur($r->withholding) }})@endif · pagamento entro il {{ $r->due_by->format('d/m/Y') }}@endif @if($r->status === 'paid' && $r->payment_reference) · rif. {{ $r->payment_reference }}@endif @if($r->status === 'rejected') · motivo: {{ $r->rejection_reason }}@endif</span></span>
       <span class="end" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
        @if($r->isKy())
        @elseif($r->document_path)<a href="/area/wallet/prelievo/{{ $r->id }}/documento">Documento: {{ $r->document_name }}</a>
        @elseif(in_array($r->status, ['requested','approved','paid'], true))
         <form method="post" action="/area/wallet/prelievo/{{ $r->id }}/documento" enctype="multipart/form-data" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">@csrf<input type="file" name="document" accept=".pdf,.jpg,.jpeg,.png" required aria-label="Documento fiscale"><button class="btn ghost" style="padding:7px 14px;font-size:13.5px">Aggiungi documento</button></form>
        @endif
        @if($r->status === 'requested')<form method="post" action="/area/wallet/prelievo/{{ $r->id }}/annulla" onsubmit="return confirm('Annullare questa richiesta di prelievo?')">@csrf<button class="btn ghost" style="padding:7px 14px;font-size:13.5px">Annulla</button></form>@endif
       </span>
      </div>
     @endforeach
    </div>
    <p class="w-none" hidden>Nessuna richiesta in questa valuta.</p>
   @endif
  </section>
  <section class="panel w-movs" data-wgroup>
   <header><h2>Movimenti</h2></header>
   @if($transactions->isEmpty())
    <div class="empty"><span class="ico">@include('site.area._i', ['n' => 'euro'])</span><div><strong>Nessun movimento ancora</strong><p>Gli accrediti compaiono dopo la chiusura del mese e alla conferma di ogni Bonus di Struttura.</p></div></div>
   @else
    <div class="tbl-wrap"><table class="tbl cards">
     <thead><tr><th>Data</th><th>Descrizione</th><th class="num">Importo</th><th class="num">Saldo</th></tr></thead>
     <tbody>@foreach($transactions as $t)
      <tr data-cur="{{ $t->currency ?: 'eur' }}"><td data-l="Data">{{ \App\Support\Ui::date($t->created_at) }}</td><td data-l="Descrizione">{{ $t->description }}</td>
       <td data-l="Importo" class="num"><strong style="color:var(--{{ (float) $t->amount < 0 ? 'err' : 'ok' }})">{{ (float) $t->amount < 0 ? '−' : '+' }} {{ \App\Models\WalletTransaction::format(abs((float) $t->amount), $t->currency) }}</strong></td><td data-l="Saldo" class="num">{{ \App\Models\WalletTransaction::format($t->balance_after, $t->currency) }}</td></tr>
     @endforeach</tbody>
    </table></div>
    <p class="w-none" hidden>Nessun movimento in questa valuta.</p>
   @endif
  </section>
 </div>
 <aside class="w-side">
  @if($enabled)
   <form method="post" action="/area/wallet/prelievo" class="panel accent w-form" enctype="multipart/form-data" id="prelievo"
    data-av-eur="{{ $maxEur }}" data-av-ky="{{ $maxKy }}" data-blk-eur="{{ implode(', ', $s['reasons']) }}" data-blk-ky="{{ implode(', ', $sKy['reasons']) }}" @if($asOther) data-confirm-for="{{ auth()->user()->name ?: auth()->user()->email }}" @endif>@csrf
    <header><h2>Chiedi un prelievo</h2></header>
    <div class="panel-body">
     <div class="w-opts" role="radiogroup" aria-label="Cosa vuoi prelevare">
      <label class="w-opt"><input type="radio" name="currency" value="eur" @checked($wCur === 'eur')><span><b>Euro (€)</b><em>€ {{ $eur($s['available']) }} disponibili</em></span></label>
      <label class="w-opt"><input type="radio" name="currency" value="ky" @checked($wCur === 'ky')><span><b>KMoney (KY)</b><em>{{ $ky($sKy['available']) }} KY disponibili</em></span></label>
     </div>
     <label for="w-amount" style="margin-top:14px"><span id="w-amount-l">{{ $wCur === 'ky' ? 'Importo (KY)' : 'Importo lordo (€)' }}</span></label>
     <div class="w-amt"><input id="w-amount" name="amount" inputmode="decimal" autocomplete="off" value="{{ old('amount') }}" placeholder="0,00"><button type="button" id="w-max" title="Inserisci tutto il disponibile">Tutto</button></div>
     @error('amount')<p class="err" id="w-err">{{ $message }}</p>@enderror
     <p class="w-warn" id="w-blk" hidden></p>
     <div id="w-eur" @if($wCur === 'ky') hidden @endif>
      @if($asOther)
      <p class="w-help">Con «Accedi come» non si allegano documenti: l'incaricato può aggiungere la fattura o ricevuta dopo, dalla richiesta.</p>
      @else
      <label for="w-doc" style="margin-top:12px">Fattura o ricevuta (facoltativa)</label><input id="w-doc" type="file" name="document" accept=".pdf,.jpg,.jpeg,.png">
      @error('document')<p class="err">{{ $message }}</p>@enderror
      <p class="w-help">Puoi allegarla ora o aggiungerla dopo, dalla richiesta. Non è obbligatoria per prelevare.</p>
      @endif
      <p class="w-help">Minimo € 15,00. Dal prelievo si detraggono la commissione bonifico di € {{ $eur($fee) }} e le eventuali trattenute fiscali, indicate nella ricevuta. Il bonifico parte entro 5 giorni lavorativi dall'approvazione.</p>
     </div>
     <div id="w-ky" @if($wCur === 'eur') hidden @endif>
      <p class="w-help">Minimo {{ $ky($kyMin) }} KY, senza ritenute né commissioni. I KY vengono accreditati sul tuo conto KMoney dall'amministrazione; non servono fattura né ricevuta.</p>
     </div>
     <div class="form-actions"><button class="w-submit" id="w-submit">Invia la richiesta</button></div>
    </div>
   </form>
  @else
   <section class="panel w-form"><div class="panel-body"><strong>Pagamento automatico</strong><p class="muted" style="margin:4px 0 0">I compensi vengono pagati in automatico ogni mese: non serve chiedere il prelievo.</p></div></section>
  @endif
  <section class="panel w-docs">
   <header><h2>I tuoi documenti</h2></header>
   <div class="list">
    <a class="item" href="/area/statini"><span class="main"><span class="t">Statini mensili</span><span class="m">Totale, Dirette e Indirette</span></span></a>
    <a class="item" href="/area/statini-bonus"><span class="main"><span class="t">Statini bonus settimanali</span><span class="m">Bonus di Struttura</span></span></a>
    <a class="item" href="/area/ricevute"><span class="main"><span class="t">Ricevute</span><span class="m">Emesse per ogni prelievo pagato</span></span></a>
   </div>
  </section>
  <p class="muted w-disc" style="font-size:12.5px;margin:0">I guadagni indicati non costituiscono garanzia di risultato.</p>
 </aside>
</div>
</div>
<script>
(function () {
  var f = document.getElementById('prelievo');
  function $(id) { return document.getElementById(id); }
  if (f) {
    var amount = $('w-amount');
    function cur() { return f.querySelector('input[name=currency]:checked').value; }
    function sync() {
      var ky = cur() === 'ky';
      $('w-eur').hidden = ky; $('w-ky').hidden = !ky;
      $('w-amount-l').textContent = ky ? 'Importo (KY)' : 'Importo lordo (€)';
      amount.placeholder = ky ? '0' : '0,00';
      var why = ky ? f.dataset.blkKy : f.dataset.blkEur, blk = $('w-blk');
      blk.hidden = !why; blk.textContent = why ? 'Per prelevare serve: ' + why + '.' : '';
      $('w-submit').disabled = !!why;
    }
    f.querySelectorAll('input[name=currency]').forEach(function (r) {
      r.addEventListener('change', function () { var e = $('w-err'); if (e) { e.hidden = true; } sync(); });
    });
    $('w-max').addEventListener('click', function () { amount.value = cur() === 'ky' ? f.dataset.avKy : f.dataset.avEur; amount.focus(); });
    document.querySelectorAll('[data-pick]').forEach(function (b) {
      b.addEventListener('click', function () {
        var r = f.querySelector('input[name=currency][value=' + b.dataset.pick + ']'); r.checked = true; sync();
        f.scrollIntoView({ behavior: 'smooth', block: 'start' }); setTimeout(function () { amount.focus({ preventScroll: true }); }, 350);
      });
    });
    if (f.dataset.confirmFor) {
      f.addEventListener('submit', function (e) {
        var what = cur() === 'ky' ? amount.value + ' KY' : '€ ' + amount.value;
        if (!confirm('Chiedere un prelievo di ' + what + ' per conto di ' + f.dataset.confirmFor + '? La persona riceve la conferma via email e nel log resta che la richiesta l\'hai fatta tu.')) { e.preventDefault(); }
      });
    }
    sync();
  }
  var chips = document.querySelectorAll('[data-wf]');
  chips.forEach(function (b) {
    b.addEventListener('click', function () {
      var v = b.dataset.wf;
      chips.forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
      document.querySelectorAll('[data-wgroup]').forEach(function (g) {
        var shown = 0;
        g.querySelectorAll('[data-cur]').forEach(function (el) { var h = v !== 'all' && el.dataset.cur !== v; el.hidden = h; if (!h) { shown++; } });
        var none = g.querySelector('.w-none'); if (none) { none.hidden = shown > 0; }
      });
    });
  });
})();
</script>
@endsection
