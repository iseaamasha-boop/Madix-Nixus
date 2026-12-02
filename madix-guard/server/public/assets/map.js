/* MADIX Guard device map: trail, last place with accuracy, live refresh. */
(function () {
  'use strict';
  var el = document.getElementById('map');
  if (!el || typeof window.maplibregl === 'undefined') return;
  var maplibregl = window.maplibregl;
  var trackUrl = el.getAttribute('data-track');
  var hours = Number(el.getAttribute('data-hours') || 24);
  var empty = { type: 'FeatureCollection', features: [] };
  var fitted = false;
  var marker = null;
  var timeFmt = null;
  var lastData = null;

  var map = new maplibregl.Map({
    container: el,
    style: {
      version: 8,
      sources: {
        osm: { type: 'raster', tileSize: 256, maxzoom: 19, attribution: '© OpenStreetMap',
          tiles: ['https://a.tile.openstreetmap.org/{z}/{x}/{y}.png', 'https://b.tile.openstreetmap.org/{z}/{x}/{y}.png', 'https://c.tile.openstreetmap.org/{z}/{x}/{y}.png'] },
        sat: { type: 'raster', tileSize: 256, maxzoom: 19, attribution: 'Imagery © Esri',
          tiles: ['https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}'] }
      },
      layers: [
        { id: 'osm', type: 'raster', source: 'osm' },
        { id: 'sat', type: 'raster', source: 'sat', layout: { visibility: 'none' } }
      ]
    },
    center: [34.46, 31.5],
    zoom: 8,
    attributionControl: { compact: true }
  });
  map.addControl(new maplibregl.NavigationControl({ showCompass: false }), 'top-right');

  function fmt(ms, tz) {
    try {
      if (!timeFmt) timeFmt = new Intl.DateTimeFormat('ar-u-nu-latn', { timeZone: tz, dateStyle: 'short', timeStyle: 'medium' });
      return timeFmt.format(new Date(ms));
    } catch (e) {
      return new Date(ms).toLocaleString();
    }
  }

  function circle(lng, lat, meters) {
    var pts = [];
    var r = Math.max(5, meters || 0) / 6378137;
    for (var i = 0; i <= 48; i++) {
      var a = (i / 48) * Math.PI * 2;
      var dLat = r * Math.sin(a) * 180 / Math.PI;
      var dLng = r * Math.cos(a) * 180 / Math.PI / Math.cos(lat * Math.PI / 180);
      pts.push([lng + dLng, lat + dLat]);
    }
    return { type: 'FeatureCollection', features: [{ type: 'Feature', properties: {}, geometry: { type: 'Polygon', coordinates: [pts] } }] };
  }

  var SOURCES = { periodic: 'دوري', live: 'تتبع مباشر', command: 'بأمر', sms: 'SMS', event: 'حدث', screen: 'تشغيل الشاشة', boot: 'تشغيل الجهاز', shutdown: 'إطفاء', battery: 'بطارية منخفضة', motion: 'حركة' };

  function setText(name, value) {
    document.querySelectorAll('[data-live="' + name + '"]').forEach(function (n) { n.textContent = value; });
  }

  function render(d) {
    lastData = d;
    var pts = d.points || [];
    map.getSource('trail').setData({ type: 'FeatureCollection', features: pts.length > 1 ? [{ type: 'Feature', properties: {}, geometry: { type: 'LineString', coordinates: pts.map(function (p) { return [p[0], p[1]]; }) } }] : [] });
    map.getSource('points').setData({ type: 'FeatureCollection', features: pts.map(function (p) {
      return { type: 'Feature', properties: { t: p[2], acc: p[3], src: p[4] || '', bat: p[5] }, geometry: { type: 'Point', coordinates: [p[0], p[1]] } };
    }) });
    var empty = document.querySelector('.map-empty');
    if (d.last) {
      if (empty) empty.hidden = true;
      map.getSource('acc').setData(circle(d.last.lng, d.last.lat, d.last.acc));
      if (!marker) marker = new maplibregl.Marker({ color: '#d62f2f' }).setLngLat([d.last.lng, d.last.lat]).addTo(map);
      marker.setLngLat([d.last.lng, d.last.lat]);
      setText('last', 'آخر موقع ' + d.last.ago + (d.last.acc !== null ? ' · ±' + d.last.acc + ' م' : ''));
      if (!fitted) {
        fitted = true;
        if (pts.length > 1) {
          var b = new maplibregl.LngLatBounds();
          pts.forEach(function (p) { b.extend([p[0], p[1]]); });
          b.extend([d.last.lng, d.last.lat]);
          map.fitBounds(b, { padding: 50, maxZoom: 17, duration: 0 });
        } else {
          map.jumpTo({ center: [d.last.lng, d.last.lat], zoom: 16 });
        }
      }
    } else if (empty) {
      empty.hidden = false;
    }
    if (d.status) {
      setText('seen', d.status.seen);
      setText('battery', d.status.battery);
      setText('network', d.status.network);
      setText('mode', d.status.mode_name);
      setText('tracking', d.status.tracking ? 'تتبع مباشر كل ' + d.status.tracking + ' ث' : 'التتبع المباشر متوقف');
    }
    setText('count', String(pts.length));
  }

  function load() {
    fetch(trackUrl + '?hours=' + hours, { credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'fetch' } })
      .then(function (res) {
        if (res.status === 401) { window.location.href = '/login'; return null; }
        return res.ok ? res.json() : null;
      })
      .then(function (d) { if (d && d.ok) render(d); })
      .catch(function () {});
  }

  map.on('load', function () {
    map.addSource('trail', { type: 'geojson', data: empty });
    map.addSource('points', { type: 'geojson', data: empty });
    map.addSource('acc', { type: 'geojson', data: empty });
    map.addLayer({ id: 'acc', type: 'fill', source: 'acc', paint: { 'fill-color': '#d62f2f', 'fill-opacity': 0.14 } });
    map.addLayer({ id: 'trail', type: 'line', source: 'trail', layout: { 'line-join': 'round', 'line-cap': 'round' }, paint: { 'line-color': '#2453d6', 'line-width': 3.5, 'line-opacity': 0.85 } });
    map.addLayer({ id: 'points', type: 'circle', source: 'points', paint: { 'circle-radius': 4.5, 'circle-color': '#2453d6', 'circle-stroke-color': '#ffffff', 'circle-stroke-width': 1.5 } });
    map.on('click', 'points', function (e) {
      var f = e.features && e.features[0];
      if (!f) return;
      var p = f.properties;
      var tz = (lastData && lastData.tz) || 'UTC';
      var html = '<b>' + fmt(Number(p.t), tz) + '</b><br>' + (p.acc !== 'null' && p.acc !== null ? 'الدقة ±' + p.acc + ' م<br>' : '') +
        (SOURCES[p.src] ? 'المصدر: ' + SOURCES[p.src] + '<br>' : '') + (p.bat !== 'null' && p.bat !== null ? 'البطارية ' + p.bat + '%' : '');
      new maplibregl.Popup({ closeButton: true }).setLngLat(f.geometry.coordinates).setHTML(html).addTo(map);
    });
    map.on('mouseenter', 'points', function () { map.getCanvas().style.cursor = 'pointer'; });
    map.on('mouseleave', 'points', function () { map.getCanvas().style.cursor = ''; });
    load();
    setInterval(load, 20000);
  });

  document.querySelectorAll('[data-hours]').forEach(function (b) {
    b.addEventListener('click', function () {
      hours = Number(b.getAttribute('data-hours'));
      document.querySelectorAll('[data-hours]').forEach(function (x) { x.classList.toggle('on', x === b); });
      fitted = false;
      load();
    });
  });
  var satBtn = document.querySelector('[data-layer="sat"]');
  if (satBtn) {
    satBtn.addEventListener('click', function () {
      var on = map.getLayoutProperty('sat', 'visibility') !== 'visible';
      map.setLayoutProperty('sat', 'visibility', on ? 'visible' : 'none');
      satBtn.classList.toggle('on', on);
    });
  }
  var centerBtn = document.querySelector('[data-center]');
  if (centerBtn) {
    centerBtn.addEventListener('click', function () {
      if (lastData && lastData.last) map.flyTo({ center: [lastData.last.lng, lastData.last.lat], zoom: 17 });
    });
  }
  document.addEventListener('guard:command', function () { setTimeout(load, 4000); });
})();
