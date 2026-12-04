@extends('site.layout')
@section('title','Tasca — Lamèss')
@section('width','area')
@section('content')
@php($eur = fn ($v) => \App\Support\Money::eur($v))
<div class="pg-head"><div><h1>Tasca</h1><p class="sub">I tuoi documenti · compensi mensili e Bonus di Struttura accreditati, richieste di prelievo.</p></div></div>
@if(session('status'))<div class="note note-ok"><div>{{ session('status') }}</div></div>@endif
@if((float) $s['blocked'] != 0)
 <div class="note"><div><strong>€ {{ $eur($s['blocked']) }} bloccati</strong>{{ implode(', ', $s['reasons']) }}</div><a class="btn" href="/area/onboarding">Completa i dati</a></div>
@elseif($s['reasons'])
 <div class="note note-info"><div><strong>Per prelevare</strong>{{ implode(', ', $s['reasons']) }}</div></div>
@endif
<div class="kpis">
 <div class="kpi"><small>Saldo</small><strong>€ {{ $eur($s['balance']) }}</strong><span>Totale accreditato</span></div>
 <div class="kpi k-ok"><small>Disponibile per il prelievo</small><strong>€ {{ $eur($s['available']) }}</strong><span>@if((float) $s['reserved'] != 0)€ {{ $eur($s['reserved']) }} già richiesti @else Pronto da richiedere @endif</span></div>
 <div class="kpi {{ (float) $s['blocked'] != 0 ? 'k-warn' : '' }}"><small>Bloccato</small><strong>€ {{ $eur($s['blocked']) }}</strong><span>{{ (float) $s['blocked'] != 0 ? 'Vedi l\'avviso sopra' : 'Nessun blocco' }}</span></div>
</div>
<div class="kpis">
  <div class="kpi"><small>Saldo KY (KMoney)</small><strong>{{ \App\Support\Money::ky($sKy['balance']) }} KY</strong><span>Conteggiato a parte dai €</span></div>
  <div class="kpi k-ok"><small>KY disponibili per il prelievo</small><strong>{{ \App\Support\Money::ky($sKy['available']) }} KY</strong><span>@if((float) $sKy['reserved'] != 0){{ \App\Support\Money::ky($sKy['reserved']) }} KY già richiesti @else Pronti da richiedere @endif</span></div>
 </div>
 @if($sKy['reasons'] && (float) $sKy['balance'] > 0)<div class="note note-info"><div><strong>Per prelevare i KY</strong>{{ implode(', ', $sKy['reasons']) }}</div><a class="btn" href="/area/onboarding">Completa i dati</a></div>@endif
@if(($tascaOn ?? false) && (float) $tascaUsable > 0)
 <div class="note note-info"><div><strong>Usa i compensi nel negozio: +{{ $tascaBonus }}%</strong>Hai € {{ $eur($tascaUsable) }} utilizzabili (mesi chiusi, senza trattenute): al checkout valgono € {{ $eur((float) $tascaUsable * (1 + $tascaBonus / 100)) }} di prodotti. La scelta è definitiva e quei compensi non si prelevano più.</div><a class="btn" href="/negozio">Vai al negozio</a></div>
@endif
<div class="split">
 <div class="stack">
  <section class="panel">
   <header><h2>Le mie richieste</h2></header>
   @if($requests->isEmpty())
    <div class="empty"><span class="ico">@include('site.area._i', ['n' => 'wallet'])</span><div><strong>Nessuna richiesta</strong><p>Quando chiedi un prelievo lo segui qui, fino al bonifico.</p></div></div>
   @else
    <div class="list">
     @foreach($requests as $r)
      <div class="item">
       <span class="main"><span class="t">{{ $r->grossLabel() }} <span class="st st-{{ in_array($r->status, ['paid','approved'], true) ? 'ok' : ($r->status === 'rejected' ? 'err' : 'warn') }}">{{ \App\Support\StatusLabels::label($r->status) }}</span></span>
        <span class="m">Richiesta il {{ \App\Support\Ui::date($r->requested_at) }}@if($r->isKy()) · in KMoney, pagata a mano dall'amministrazione @else · netto previsto € {{ $eur($r->net) }}@if((float) $r->withholding) (ritenuta € {{ $eur($r->withholding) }})@endif · pagamento entro il {{ $r->due_by->format('d/m/Y') }}@endif @if($r->status === 'paid' && $r->payment_reference) · rif. {{ $r->payment_reference }}@endif @if($r->status === 'rejected') · motivo: {{ $r->rejection_reason }}@endif</span></span>
       <span class="end" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
        @if($r->isKy())
        @elseif($r->document_path)<a href="/area/wallet/prelievo/{{ $r->id }}/documento">Documento: {{ $r->document_name }}</a>
        @elseif(in_array($r->status, ['requested','approved','paid'], true))
         <form method="post" action="/area/wallet/prelievo/{{ $r->id }}/documento" enctype="multipart/form-data" style="display:flex;gap:6px;align-items:center">@csrf<input type="file" name="document" accept=".pdf,.jpg,.jpeg,.png" required aria-label="Documento fiscale"><button class="btn ghost" style="padding:7px 14px;font-size:13.5px">Aggiungi documento</button></form>
        @endif
       </span>
       @if($r->status === 'requested')<span class="end"><form method="post" action="/area/wallet/prelievo/{{ $r->id }}/annulla" onsubmit="return confirm('Annullare questa richiesta di prelievo?')">@csrf<button class="btn ghost" style="padding:7px 14px;font-size:13.5px">Annulla</button></form></span>@endif
      </div>
     @endforeach
    </div>
   @endif
  </section>
  <section class="panel">
   <header><h2>Movimenti</h2></header>
   @if($transactions->isEmpty())
    <div class="empty"><span class="ico">@include('site.area._i', ['n' => 'euro'])</span><div><strong>Nessun movimento ancora</strong><p>Gli accrediti compaiono dopo la chiusura del mese e alla conferma di ogni Bonus di Struttura.</p></div></div>
   @else
    <div class="tbl-wrap"><table class="tbl cards">
     <thead><tr><th>Data</th><th>Descrizione</th><th class="num">Importo</th><th class="num">Saldo</th></tr></thead>
     <tbody>@foreach($transactions as $t)
      <tr><td data-l="Data">{{ \App\Support\Ui::date($t->created_at) }}</td><td data-l="Descrizione">{{ $t->description }}</td>
       <td data-l="Importo" class="num"><strong style="color:var(--{{ (float) $t->amount < 0 ? 'err' : 'ok' }})">{{ (float) $t->amount < 0 ? '−' : '+' }} {{ \App\Models\WalletTransaction::format(abs((float) $t->amount), $t->currency) }}</strong></td><td data-l="Saldo" class="num">{{ \App\Models\WalletTransaction::format($t->balance_after, $t->currency) }}</td></tr>
     @endforeach</tbody>
    </table></div>
   @endif
  </section>
 </div>
 <aside class="stack">
  <section class="panel">
   <header><h2>I tuoi documenti</h2></header>
   <div class="list">
    <a class="item" href="/area/statini"><span class="main"><span class="t">Statini mensili</span><span class="m">Totale, Dirette e Indirette</span></span></a>
    <a class="item" href="/area/statini-bonus"><span class="main"><span class="t">Statini bonus settimanali</span><span class="m">Bonus di Struttura</span></span></a>
    <a class="item" href="/area/ricevute"><span class="main"><span class="t">Ricevute</span><span class="m">Emesse per ogni prelievo pagato</span></span></a>
   </div>
  </section>
  @if($enabled)
   @php($wCur = old('currency') === 'ky' ? 'ky' : 'eur')
   <form method="post" action="/area/wallet/prelievo" class="panel accent" enctype="multipart/form-data" id="w-form">@csrf
    <header><h2>Chiedi un prelievo</h2></header>
    <div class="panel-body">
     <label for="w-cur">Cosa vuoi prelevare</label>
     <select id="w-cur" name="currency" onchange="wCur(this.value)">
      <option value="eur" @selected($wCur === 'eur')>Euro (€) · disponibili € {{ $eur($s['available']) }}</option>
      <option value="ky" @selected($wCur === 'ky')>KMoney (KY) · disponibili {{ \App\Support\Money::ky($sKy['available']) }} KY</option>
     </select>
     <label for="w-amount" style="margin-top:10px"><span id="w-amount-l">{{ $wCur === 'ky' ? 'Importo (KY)' : 'Importo lordo (€)' }}</span></label><input id="w-amount" name="amount" inputmode="decimal" value="{{ old('amount') }}" placeholder="0,00">
     @error('amount')<p class="err">{{ $message }}</p>@enderror
     <div id="w-eur" @if($wCur === 'ky') hidden @endif>
      <label for="w-doc" style="margin-top:10px">Fattura o ricevuta (facoltativa)</label><input id="w-doc" type="file" name="document" accept=".pdf,.jpg,.jpeg,.png">
      @error('document')<p class="err">{{ $message }}</p>@enderror
      <p class="muted" style="margin:6px 0 0;font-size:13px">Puoi allegarla ora oppure aggiungerla dopo dalla richiesta. Non è obbligatoria per prelevare.</p>
      <p class="muted" style="margin:10px 0 0;font-size:13px">Minimo € 15,00. Dal prelievo si detraggono la commissione bonifico di € {{ $eur($fee) }} e le eventuali trattenute fiscali, indicate nella ricevuta. Il bonifico parte entro 5 giorni lavorativi dall'approvazione.</p>
     </div>
     <div id="w-ky" @if($wCur === 'eur') hidden @endif>
      <p class="muted" style="margin:10px 0 0;font-size:13px">Minimo {{ \App\Support\Money::ky($kyMin) }} KY, senza ritenute né commissioni. I KY vengono accreditati sul tuo conto KMoney dall'amministrazione e non servono fattura né ricevuta.</p>
     </div>
     <div class="form-actions"><button>Invia la richiesta</button></div>
    </div>
   </form>
   <script>function wCur(v){var ky=v==='ky';document.getElementById('w-eur').hidden=ky;document.getElementById('w-ky').hidden=!ky;document.getElementById('w-amount-l').textContent=ky?'Importo (KY)':'Importo lordo (€)';}</script>
  @else
   <section class="panel"><div class="panel-body"><strong>Pagamento automatico</strong><p class="muted" style="margin:4px 0 0">I compensi vengono pagati in automatico ogni mese: non serve chiedere il prelievo.</p></div></section>
  @endif
  <p class="muted" style="font-size:12.5px;margin:0">I guadagni indicati non costituiscono garanzia di risultato.</p>
 </aside>
</div>
@endsection
