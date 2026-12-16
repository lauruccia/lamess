@php($p = $getRecord())
@if($p?->hasCoordinates())
<div wire:ignore>
  <p style="font-size:.85rem;color:#6b625c;margin:0 0 .5rem">Anteprima della posizione salvata. Se il segnaposto non è sul locale, correggi latitudine e longitudine e salva.</p>
  <div id="lp-admin-map" data-lat="{{ $p->latitude }}" data-lng="{{ $p->longitude }}" style="height:280px;border-radius:12px;border:1px solid rgba(187,180,175,.6);z-index:0"></div>
  <script>
  (function () {
    function load(tag, attrs) { return new Promise(function (ok) { var el = document.createElement(tag); for (var k in attrs) { el[k] = attrs[k]; } el.onload = ok; document.head.appendChild(el); }); }
    var ready = window.L ? Promise.resolve() : Promise.all([load('link', { rel: 'stylesheet', href: '/vendor/leaflet/leaflet.css' }), load('script', { src: '/vendor/leaflet/leaflet.js' })]);
    ready.then(function () {
      var el = document.getElementById('lp-admin-map');
      if (!el || el._lpMap) { return; }
      var ll = [parseFloat(el.dataset.lat), parseFloat(el.dataset.lng)];
      var map = L.map(el, { scrollWheelZoom: false }).setView(ll, 16);
      el._lpMap = map;
      L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap' }).addTo(map);
      L.marker(ll, { icon: L.icon({ iconUrl: '/vendor/leaflet/images/marker-icon.png', iconRetinaUrl: '/vendor/leaflet/images/marker-icon-2x.png', shadowUrl: '/vendor/leaflet/images/marker-shadow.png', iconSize: [25, 41], iconAnchor: [12, 41] }) }).addTo(map);
    });
  })();
  </script>
</div>
@endif
