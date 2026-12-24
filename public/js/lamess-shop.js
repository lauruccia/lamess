/* Negozio Lamèss: carrello a cassetto, quantità, galleria. Senza JavaScript tutto funziona comunque con le pagine normali. */
(function () {
  'use strict';
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var token = function () { var m = $('meta[name="csrf-token"]'); return m ? m.content : ''; };
  var drawer, body, lastFocus, toastTimer;
  var onCartPage = /^\/(carrello|area\/checkout)/.test(location.pathname);

  function post(url, data) {
    var fd = new FormData();
    Object.keys(data).forEach(function (k) { if (data[k] !== null && data[k] !== undefined) fd.append(k, data[k]); });
    return fetch(url, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-TOKEN': token(), 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw j; } return j; }); });
  }

  function toast(msg) {
    var t = $('#toast'); if (!t || !msg) return;
    t.textContent = msg; t.hidden = false; clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { t.hidden = true; }, 3200);
  }

  function setCount(n) {
    $$('[data-cart-count]').forEach(function (el) {
      el.textContent = n; el.hidden = n < 1; el.classList.remove('pop'); void el.offsetWidth; el.classList.add('pop');
    });
  }

  function render(json) {
    if (body && json.html) body.innerHTML = json.html;
    if (typeof json.count === 'number') setCount(json.count);
  }

  function openDrawer() {
    if (!drawer) return;
    lastFocus = document.activeElement;
    drawer.hidden = false; document.body.classList.add('noscroll');
    var panel = $('.drawer-panel', drawer); if (panel) panel.focus();
  }
  function closeDrawer() {
    if (!drawer || drawer.hidden) return;
    drawer.hidden = true; document.body.classList.remove('noscroll');
    if (lastFocus && lastFocus.focus) lastFocus.focus();
  }
  function loadDrawer(open) {
    return fetch('/carrello/mini', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.json(); }).then(function (j) { render(j); if (open) openDrawer(); });
  }

  // Quantità: + / − e invio automatico sulla pagina carrello
  document.addEventListener('click', function (e) {
    var step = e.target.closest('[data-step]');
    if (step) {
      var box = step.closest('[data-qty]'), input = $('input', box);
      var v = (parseInt(input.value, 10) || 0) + parseInt(step.getAttribute('data-step'), 10);
      var min = input.min !== '' ? parseInt(input.min, 10) : 0, max = input.max !== '' ? parseInt(input.max, 10) : 99;
      input.value = Math.max(min, Math.min(max, v));
      input.dispatchEvent(new Event('change', { bubbles: true }));
      return;
    }
    var rm = e.target.closest('[data-remove]');
    if (rm) {
      var line = rm.closest('[data-line]'), q = $('[data-qty] input', line);
      q.value = 0; q.dispatchEvent(new Event('change', { bubbles: true }));
      return;
    }
    if (e.target.closest('[data-drawer-close]')) { closeDrawer(); return; }
    var opener = e.target.closest('[data-cart-open]');
    if (opener && drawer && !onCartPage && !e.metaKey && !e.ctrlKey) { e.preventDefault(); loadDrawer(true); }
  });

  document.addEventListener('change', function (e) {
    var qty = e.target.closest('[data-qty]'); if (!qty) return;
    var input = e.target;
    if (qty.hasAttribute('data-line-update')) {
      post('/carrello/riga', { product_id: qty.getAttribute('data-product'), qty: input.value, for: qty.getAttribute('data-for') })
        .then(function (j) { render(j); if (j.message) toast(j.message); }).catch(function () { toast('Non è stato possibile aggiornare il carrello.'); });
    } else if (qty.closest('#cart-form')) {
      qty.closest('form').submit();
    }
  });

  // Aggiungi al carrello senza cambiare pagina
  document.addEventListener('submit', function (e) {
    var f = e.target.closest('form[data-add]'); if (!f || !drawer) return;
    e.preventDefault();
    var btn = $('button:not([type=button])', f); if (btn) btn.disabled = true;
    var data = { product_id: $('[name=product_id]', f).value, qty: ($('[name=qty]', f) || {}).value || 1 };
    $$('[name^="mix["]', f).forEach(function (i) { if (parseInt(i.value, 10) > 0) data[i.name] = i.value; });
    post('/carrello/aggiungi', data)
      .then(function (j) { render(j); if (j.message) toast(j.message); if (!onCartPage) openDrawer(); })
      .catch(function (err) { toast((err && err.message) || 'Prodotto non disponibile.'); })
      .then(function () { if (btn) btn.disabled = false; });
  });

  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeDrawer(); });

  // Box componibile: contatore delle scatole scelte; «Aggiungi al carrello» solo quando la box è piena, mai oltre il totale.
  function mixSync(box) {
    var total = parseInt(box.getAttribute('data-total'), 10) || 0, pieces = parseInt(box.getAttribute('data-pieces'), 10) || 0;
    var inputs = $$('input[name^="mix["]', box), sum = 0;
    inputs.forEach(function (i) { sum += Math.max(0, parseInt(i.value, 10) || 0); });
    if (sum > total) { // digitato a mano oltre il totale: si toglie l'eccedenza dall'ultimo campo toccato
      var last = inputs.indexOf(document.activeElement) >= 0 ? document.activeElement : inputs[inputs.length - 1];
      last.value = Math.max(0, (parseInt(last.value, 10) || 0) - (sum - total)); sum = total;
    }
    inputs.forEach(function (i) {
      var v = parseInt(i.value, 10) || 0, cap = parseInt(i.getAttribute('data-cap'), 10);
      i.max = Math.min(isNaN(cap) ? total : cap, v + total - sum);
    });
    var done = $('[data-mix-done]', box); if (done) done.textContent = sum;
    var pz = $('[data-mix-pz]', box); if (pz) pz.textContent = sum * pieces;
    var count = $('[data-mix-count]', box); if (count) count.classList.toggle('is-full', sum === total);
    var btn = $('[data-mix-submit]', box.closest('form'));
    if (btn) { btn.disabled = sum !== total; btn.textContent = sum === total ? (btn.getAttribute('data-label') || 'Aggiungi al carrello') : (total - sum === 1 ? 'Manca 1 scatola' : 'Mancano ' + (total - sum) + ' scatole'); }
  }
  $$('[data-mix]').forEach(mixSync);
  document.addEventListener('change', function (e) { var box = e.target.closest('[data-mix]'); if (box) mixSync(box); });
  document.addEventListener('input', function (e) { var box = e.target.closest('[data-mix]'); if (box) mixSync(box); });
  document.addEventListener('click', function (e) {
    var r = e.target.closest('[data-mix-reset]'); if (!r) return;
    var box = r.closest('[data-mix]'); $$('input[name^="mix["]', box).forEach(function (i) { i.value = 0; }); mixSync(box);
  });

  // Galleria della scheda prodotto
  document.addEventListener('click', function (e) {
    var t = e.target.closest('.gallery-thumbs button'); if (!t) return;
    var img = $('#gallery-img'); if (img) img.src = t.getAttribute('data-src');
    $$('.gallery-thumbs button').forEach(function (b) { b.classList.toggle('on', b === t); });
  });

  // Checkout: i campi aziendali compaiono solo per le aziende
  function company() {
    var sel = $('#type'); if (!sel) return;
    var co = sel.value === 'company';
    $$('[data-company]').forEach(function (el) { el.style.display = co ? '' : 'none'; });
    $$('[data-private]').forEach(function (el) { el.style.display = co ? 'none' : ''; });
    // «required» del browser solo sui campi che servono al tipo di fattura scelto
    $$('[data-req-private]').forEach(function (el) { el.required = !co; });
    $$('[data-req-company]').forEach(function (el) { el.required = co; });
  }

  // Checkout: con errori di validazione si porta in vista il riepilogo in cima e si evidenziano i campi da correggere
  function formErrors() {
    var box = $('#checkout-errors'); if (!box) return;
    var keys = []; try { keys = JSON.parse(box.getAttribute('data-fields') || '[]'); } catch (e) {}
    var first = null;
    keys.forEach(function (k) {
      var el = $('[name="' + k + '"]'); if (!el) return;
      (el.type === 'checkbox' ? (el.closest('.chk') || el) : el).classList.add('is-invalid');
      if (!first && el.type !== 'checkbox') first = el;
      el.addEventListener('input', function () { el.classList.remove('is-invalid'); });
      el.addEventListener('change', function () { (el.closest('.chk') || el).classList.remove('is-invalid'); });
    });
    box.scrollIntoView({ behavior: 'smooth', block: 'start' });
    box.focus({ preventScroll: true });
  }

  // Checkout: metodo di pagamento scelto. Nel riepilogo finale non ci sono i radio: la scelta arriva dai passi precedenti in un campo nascosto.
  function payMethod() {
    var r = $('input[type=radio][name=payment_method]:checked') || $('#checkout-form input[type=hidden][name=payment_method]');
    return r ? r.value : '';
  }

  // Checkout: l'abbonamento (mensile o bimestrale) si paga solo con carta o KMoney
  function subscription() {
    var box = $('[data-subscribe-box]'); if (!box) return;
    var opts = $$('[data-subscribe-monthly]', box), note = $('[data-subscribe-note]', box);
    var inputs = opts.map(function (o) { return $('input', o); }), single = $('input[value="none"]', box);
    if (!inputs.length) return;
    function picked() { return inputs.some(function (i) { return i.checked; }); }
    function sync() {
      var pm = $('input[name=payment_method]:checked'); var card = !pm || pm.value === 'card' || pm.value === 'kmoney';
      inputs.forEach(function (i, n) { i.disabled = !card; opts[n].classList.toggle('is-off', !card); });
      // Con l'abbonamento il resto dopo la quota KMoney si addebita in automatico: il bonifico non è possibile.
      var rest = $('#kmoney_rest'), tr = rest ? $('option[value=transfer]', rest) : null;
      if (tr) { tr.disabled = picked(); if (tr.disabled && rest.value === 'transfer') rest.value = 'card'; }
      if (!card && picked() && single) single.checked = true;
      // Testi di KMoney e nota dell'abbonamento seguono la scelta «ordine singolo / abbonamento».
      var on = picked(), bi = !!$('input[value="bimonthly"]:checked', box);
      $$('[data-sum-single]').forEach(function (e) { e.hidden = on; });
      $$('[data-sum-sub]').forEach(function (e) { e.hidden = !on; });
      if (note) note.style.display = on ? '' : 'none';
      if (note) note.textContent = card ? "Con l'abbonamento la box ti arriva " + (bi ? "ogni 2 mesi" : "ogni mese") + " e l'importo viene addebitato in automatico " + (pm && pm.value === 'kmoney' ? "sul tuo conto KMoney." : "sulla carta.") : "L'abbonamento è disponibile solo con carta o KMoney.";
    }
    $$('input[name=payment_method]').forEach(function (r) { r.addEventListener('change', sync); });
    $$('input[name=subscribe]', box).forEach(function (r) { r.addEventListener('change', sync); });
    sync();
  }

  // Checkout: gli importi «In KMoney» nel riepilogo compaiono solo se si sceglie KMoney come pagamento
  function kmoneyAmounts() {
    var els = $$('[data-km-only]'); if (!els.length) return;
    function sync() { var km = payMethod() === 'kmoney'; els.forEach(function (e) { e.hidden = !km; }); }
    $$('input[name=payment_method]').forEach(function (r) { r.addEventListener('change', sync); });
    sync();
  }

  // Checkout: pagando con KMoney in Italia la spedizione è gratuita: totali e riepilogo seguono il metodo scelto
  function kmoneyFreeShip() {
    var on = $$('[data-km-free-on]'), off = $$('[data-km-free-off]'); if (!on.length && !off.length) return;
    function sync() { var km = payMethod() === 'kmoney'; on.forEach(function (e) { e.hidden = !km; }); off.forEach(function (e) { e.hidden = km; }); }
    $$('input[name=payment_method]').forEach(function (r) { r.addEventListener('change', sync); });
    sync();
  }

  // Checkout: con KMoney compare la scelta del metodo per il resto
  function kmoneyRest() {
    var box = $('[data-km-rest]'); if (!box) return;
    function sync() {
      var pm = $('input[name=payment_method]:checked'), sub = $('input[name=subscribe]:checked');
      var needed = (sub && sub.value !== 'none' ? box.dataset.restSub : box.dataset.restSingle) === '1';
      box.style.display = pm && pm.value === 'kmoney' && needed ? '' : 'none';
    }
    $$('input[name=payment_method]').forEach(function (r) { r.addEventListener('change', sync); });
    $$('input[name=subscribe]').forEach(function (r) { r.addEventListener('change', sync); });
    sync();
  }

  // Checkout: «Conferma ordine» si attiva solo con i dati di fatturazione salvati (e, pagando con KMoney, con il conto collegato)
  function confirmGate() {
    var btn = $('#confirm-order'), form = $('#checkout-form'); if (!btn || !form) return;
    var hint = $('[data-confirm-hint]');
    // Ultimo passo: metodo e consegna arrivano dai passi precedenti (campi nascosti); i radio esistono solo se la pagina li mostra.
    function chosen(name) { var r = $('input[type=radio][name=' + name + ']:checked'), h = $('input[type=hidden][name=' + name + ']', form); return r ? r.value : (h ? h.value : ''); }
    function sync() {
      var missing = btn.dataset.billingMissing === '1';
      var pm = chosen('payment_method');
      var needLink = btn.dataset.kmNeedsLink === '1' && pm === 'kmoney';
      var needChoice = !pm;
      btn.disabled = missing || needLink || needChoice;
      if (hint) {
        hint.hidden = !(missing || needLink || needChoice);
        hint.textContent = missing ? 'Completa i dati di fatturazione per attivare «Conferma ordine».' : (needChoice ? 'Scegli come vuoi pagare e come vuoi riceverla per attivare «Conferma ordine».' : 'Collega prima il tuo conto KMoney (pagina «Pagamento e consegna») per attivare «Conferma ordine».');
      }
    }
    $$('input[type=radio][name=payment_method], input[type=radio][name=subscribe]').forEach(function (r) { r.addEventListener('change', sync); });
    sync();
  }

  // Varianti: formato, taglia, colore. Le pillole scelgono la variante; il menu nascosto resta come alternativa senza JavaScript.
  function variants() {
    var box = $('[data-variants]'), raw = $('#variants-data'); if (!box || !raw) return;
    var list = JSON.parse(raw.textContent), groups = $$('[data-group]', box);
    var form = $('form.buy'), select = $('select[name=product_id]', form), qty = $('[name=qty]', form);
    var priceEl = $('[data-v-price]'), stockEl = $('[data-v-stock]'), skuEl = $('[data-v-sku]'), naEl = $('[data-v-na]'), tagsEl = $('[data-v-tags]');
    var money = function (t) { return '€ ' + t; };

    function picked() { return groups.map(function (g) { var c = $('input:checked', g); return c ? c.value : null; }); }
    function find(sel) { return list.filter(function (v) { return sel.every(function (x, i) { return x === null || v.options[i] === x; }); }); }

    function refreshPills() {
      var sel = picked();
      groups.forEach(function (g, gi) {
        var value = $('input:checked', g); $('[data-group-value]', g).textContent = value ? value.value : '';
        $$('.pill', g).forEach(function (pill) {
          var probe = sel.slice(); probe[gi] = $('input', pill).value;
          var any = find(probe).some(function (v) { return !v.soldOut; });
          pill.classList.toggle('na', !any);
        });
      });
    }

    function apply() {
      var sel = picked(), v = find(sel)[0];
      refreshPills();
      if (!v || sel.indexOf(null) !== -1) { if (form) form.hidden = true; naEl.hidden = false; return; }
      naEl.hidden = true; if (select) select.value = String(v.id);
      if (priceEl) {
        var html = '<b>' + money(v.price) + '</b>';
        if (v.was) { html += ' <s>' + money(v.was) + '</s> <span class="save">Risparmi il ' + v.saving + '%</span>'; }
        priceEl.innerHTML = html;
      }
      stockEl.className = 'stock ' + (v.soldOut ? 'out' : (v.low ? 'low' : 'in'));
      stockEl.textContent = v.soldOut ? 'Esaurito al momento' : (v.low ? 'Ultimi ' + v.max + ' pezzi disponibili' : 'Disponibile');
      if (form) form.hidden = v.soldOut;
      var login = $('.buy-login'); if (login) login.hidden = v.soldOut;
      if (skuEl) skuEl.textContent = v.sku;
      var incEl = $('[data-v-inc]'), incNote = $('[data-v-inc-note]');
      if (incEl && v.inc) { incEl.textContent = v.inc; if (incNote) incNote.hidden = !v.incPerPiece; }
      if (qty) { qty.max = v.max === null ? 99 : Math.max(1, v.max); if (!(parseInt(qty.value, 10) >= 1)) qty.value = 1; if (parseInt(qty.value, 10) > parseInt(qty.max, 10)) qty.value = qty.max; }
      var img = $('#gallery-img'), ph = $('.gallery-main .ph'), thumbs = $$('.gallery-thumbs button'), want = v.img || (thumbs[0] ? thumbs[0].getAttribute('data-src') : null);
      if (img) { if (want) { img.src = want; } img.hidden = !want; if (ph) ph.hidden = !!want; thumbs.forEach(function (b, i) { b.classList.toggle('on', !v.img && i === 0); }); }
      if (tagsEl) { var hot = tagsEl.querySelector('.hot, .dark'); if (hot) hot.remove(); if (v.soldOut) tagsEl.insertAdjacentHTML('afterbegin', '<span class="tag dark">Esaurito</span>'); else if (v.saving) tagsEl.insertAdjacentHTML('afterbegin', '<span class="tag hot">−' + v.saving + '%</span>'); }
      if (history.replaceState) history.replaceState(null, '', location.pathname + '?variante=' + v.id);
    }
    box.addEventListener('change', apply);
    refreshPills();
  }

  document.addEventListener('DOMContentLoaded', function () {
    variants();
    drawer = $('#cart-drawer'); body = $('#cart-drawer-body');
    $$('[data-js-hide]').forEach(function (b) { b.style.display = 'none'; });
    var sel = $('#type'); if (sel) { sel.addEventListener('change', company); company(); }
    subscription();
    kmoneyRest(); kmoneyAmounts(); kmoneyFreeShip();
    confirmGate();
    formErrors();
  });
})();

// Filtri: il menu «Prezzo» si chiude cliccando fuori o con Esc
document.addEventListener('click', function (e) {
  document.querySelectorAll('details[data-dd][open]').forEach(function (d) { if (!d.contains(e.target)) d.removeAttribute('open'); });
});
document.addEventListener('keydown', function (e) {
  if (e.key === 'Escape') document.querySelectorAll('details[data-dd][open]').forEach(function (d) { d.removeAttribute('open'); });
});
