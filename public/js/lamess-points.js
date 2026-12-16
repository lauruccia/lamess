/* Lamèss Point: mappa (Leaflet + OpenStreetMap), ricerca per città/CAP/nome, filtro paese e «Vicino a me».
   I dati arrivano dal JSON #lp-data scritto dalla pagina. Nessuna libreria oltre a Leaflet e MarkerCluster. */
(function () {
  'use strict';
  var dataEl = document.getElementById('lp-data');
  if (!dataEl || !window.L) { return; }
  var data = JSON.parse(dataEl.textContent);
  var t = data.t;
  var points = data.points;
  var listEl = document.getElementById('lp-list');
  var statusEl = document.getElementById('lp-status');
  var qEl = document.getElementById('lp-q');
  var countryEl = document.getElementById('lp-country');
  var nearBtn = document.getElementById('lp-near');
  var me = null;
  var activeId = null;

  var map = L.map('lp-map', { scrollWheelZoom: false, zoomControl: true });
  L.tileLayer(data.tiles, { maxZoom: 19, attribution: data.attribution }).addTo(map);
  map.on('focus click', function () { map.scrollWheelZoom.enable(); });
  map.on('mouseout', function () { map.scrollWheelZoom.disable(); });

  var pin = L.divIcon({ className: 'lp-pin', html: '<span></span>', iconSize: [30, 40], iconAnchor: [15, 38], popupAnchor: [0, -34] });
  var pinOn = L.divIcon({ className: 'lp-pin on', html: '<span></span>', iconSize: [36, 48], iconAnchor: [18, 46], popupAnchor: [0, -40] });
  var meIcon = L.divIcon({ className: 'lp-me', html: '<span></span>', iconSize: [18, 18], iconAnchor: [9, 9] });
  var cluster = L.markerClusterGroup({
    showCoverageOnHover: false, maxClusterRadius: 50,
    iconCreateFunction: function (c) { return L.divIcon({ className: 'lp-cluster', html: '<span>' + c.getChildCount() + '</span>', iconSize: [42, 42] }); }
  });
  map.addLayer(cluster);
  var meMarker = null;

  function el(tag, cls, text) { var e = document.createElement(tag); if (cls) { e.className = cls; } if (text != null) { e.textContent = text; } return e; }
  function link(href, text, cls, blank) { var a = el('a', cls, text); a.href = href; if (blank) { a.target = '_blank'; a.rel = 'noopener'; } return a; }
  function norm(s) { return (s || '').toString().toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, ''); }
  function km(a, b) {
    var R = 6371, dLat = (b.lat - a.lat) * Math.PI / 180, dLng = (b.lng - a.lng) * Math.PI / 180;
    var x = Math.sin(dLat / 2) * Math.sin(dLat / 2) + Math.cos(a.lat * Math.PI / 180) * Math.cos(b.lat * Math.PI / 180) * Math.sin(dLng / 2) * Math.sin(dLng / 2);
    return 2 * R * Math.atan2(Math.sqrt(x), Math.sqrt(1 - x));
  }
  function directions(p) { return 'https://www.google.com/maps/dir/?api=1&destination=' + p.lat + ',' + p.lng; }

  function popup(p) {
    var box = el('div', 'lp-pop');
    box.appendChild(el('strong', null, p.name));
    box.appendChild(el('span', null, p.address));
    var row = el('span', 'lp-pop-links');
    row.appendChild(link(directions(p), t.directions, null, true));
    if (p.phone) { row.appendChild(link('tel:' + p.phone.replace(/\s+/g, ''), t.call)); }
    box.appendChild(row);
    return box;
  }

  points.forEach(function (p) {
    p.search = norm([p.name, p.city, p.postcode, p.province, p.address, p.countryName].join(' '));
    p.marker = L.marker([p.lat, p.lng], { icon: pin, title: p.name, alt: p.name });
    p.marker.bindPopup(function () { return popup(p); });
    p.marker.on('click', function () { select(p, false); });
  });

  function card(p) {
    var li = el('li', 'lp-card');
    li.id = 'lp-' + p.id;
    if (p.photo) { var img = el('img', 'lp-photo'); img.src = p.photo; img.alt = ''; img.loading = 'lazy'; li.appendChild(img); }
    var body = el('div', 'lp-body');
    if (p.distance != null) { body.appendChild(el('span', 'lp-dist', t.km.replace(':d', p.distance < 10 ? p.distance.toFixed(1).replace('.', ',') : Math.round(p.distance)))); }
    var h = el('h3', null, p.name);
    body.appendChild(h);
    body.appendChild(el('p', 'lp-addr', p.address + (p.country !== 'IT' ? ' · ' + p.countryName : '')));
    if (p.description) { body.appendChild(el('p', 'lp-desc', p.description)); }
    if (p.hours) { var hr = el('p', 'lp-hours'); hr.appendChild(el('b', null, t.hours + ' ')); hr.appendChild(document.createTextNode(p.hours)); body.appendChild(hr); }
    var act = el('div', 'lp-actions');
    act.appendChild(link(directions(p), t.directions, 'lp-btn solid', true));
    if (p.phone) { act.appendChild(link('tel:' + p.phone.replace(/\s+/g, ''), t.call + ' ' + p.phone, 'lp-btn')); }
    var show = el('button', 'lp-btn', t.showOnMap); show.type = 'button'; show.addEventListener('click', function () { select(p, true); });
    act.appendChild(show);
    body.appendChild(act);
    var soc = el('div', 'lp-social');
    if (p.website) { soc.appendChild(link(p.website, t.website, null, true)); }
    if (p.instagram) { soc.appendChild(link(p.instagram, 'Instagram', null, true)); }
    if (p.facebook) { soc.appendChild(link(p.facebook, 'Facebook', null, true)); }
    if (p.email) { soc.appendChild(link('mailto:' + p.email, t.email)); }
    if (soc.childNodes.length) { body.appendChild(soc); }
    li.appendChild(body);
    li.addEventListener('mouseenter', function () { highlight(p); });
    return li;
  }

  function highlight(p) {
    points.forEach(function (o) { o.marker.setIcon(o === p ? pinOn : pin); });
  }

  function select(p, fromList) {
    activeId = p.id;
    highlight(p);
    Array.prototype.forEach.call(listEl.children, function (c) { c.classList.toggle('on', c.id === 'lp-' + p.id); });
    if (fromList) {
      cluster.zoomToShowLayer(p.marker, function () { p.marker.openPopup(); });
      document.getElementById('lp-map').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    } else {
      var c = document.getElementById('lp-' + p.id);
      if (c) { c.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); }
    }
  }

  function render(fit) {
    var q = norm(qEl ? qEl.value.trim() : '');
    var country = countryEl ? countryEl.value : '';
    var shown = points.filter(function (p) { return (!q || p.search.indexOf(q) !== -1) && (!country || p.country === country); });
    if (me) { shown.sort(function (a, b) { return a.distance - b.distance; }); }
    cluster.clearLayers();
    cluster.addLayers(shown.map(function (p) { return p.marker; }));
    listEl.innerHTML = '';
    shown.forEach(function (p) { var c = card(p); if (p.id === activeId) { c.classList.add('on'); } listEl.appendChild(c); });
    if (!shown.length) { listEl.appendChild(el('li', 'lp-none', t.none)); }
    if (!me || !statusEl.dataset.keep) { statusEl.textContent = shown.length === 1 ? t.one : t.count.replace(':n', shown.length); }
    if (fit && shown.length) {
      var b = L.latLngBounds(shown.map(function (p) { return [p.lat, p.lng]; }));
      if (me && !q && !country) { b = L.latLngBounds([[me.lat, me.lng], [shown[0].lat, shown[0].lng]]); }
      map.fitBounds(b, { padding: [40, 40], maxZoom: 15 });
    }
  }

  var timer;
  if (qEl) { qEl.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(function () { statusEl.dataset.keep = ''; render(true); }, 200); }); }
  if (countryEl) { countryEl.addEventListener('change', function () { statusEl.dataset.keep = ''; render(true); }); }
  if (nearBtn) {
    if (!('geolocation' in navigator)) { nearBtn.hidden = true; }
    nearBtn.addEventListener('click', function () {
      statusEl.textContent = t.locating;
      navigator.geolocation.getCurrentPosition(function (pos) {
        me = { lat: pos.coords.latitude, lng: pos.coords.longitude };
        points.forEach(function (p) { p.distance = km(me, p); });
        if (meMarker) { map.removeLayer(meMarker); }
        meMarker = L.marker([me.lat, me.lng], { icon: meIcon, interactive: false, keyboard: false }).addTo(map);
        if (qEl) { qEl.value = ''; }
        if (countryEl) { countryEl.value = ''; }
        render(true);
        statusEl.textContent = t.located;
        statusEl.dataset.keep = '1';
      }, function () { statusEl.textContent = t.denied; }, { enableHighAccuracy: false, timeout: 10000, maximumAge: 600000 });
    });
  }

  render(true);
  if (points.length === 1) { map.setZoom(14); }
})();
