// Bird monitor page. Reads api.php; no libraries.
(function () {
  'use strict';
  var SVG = 'http://www.w3.org/2000/svg';
  var state = { date: null, today: null, lifelist: false };
  var $ = function (id) { return document.getElementById(id); };
  var tip = $('tip');

  function el(name, attrs, text) {
    var node = name === 'svg' || attrs && attrs.svg
      ? document.createElementNS(SVG, name) : document.createElement(name);
    for (var key in attrs || {}) {
      if (key !== 'svg') node.setAttribute(key, attrs[key]);
    }
    if (text !== undefined) node.textContent = text;
    return node;
  }
  function svg(name, attrs, text) { attrs = attrs || {}; attrs.svg = 1; return el(name, attrs, text); }

  function parseDate(iso) { var p = iso.split('-'); return new Date(+p[0], p[1] - 1, +p[2]); }
  function isoDate(d) {
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
  }
  function shift(iso, days) { var d = parseDate(iso); d.setDate(d.getDate() + days); return isoDate(d); }
  function longDate(iso) {
    return parseDate(iso).toLocaleDateString('en-US', { weekday: 'short', day: 'numeric', month: 'long', year: 'numeric' });
  }
  function shortDate(iso) {
    return parseDate(iso).toLocaleDateString('en-US', { day: 'numeric', month: 'short' });
  }
  function hm(time) { return time ? time.slice(0, 5) : ''; }
  function plural(n, word) { return n + ' ' + word + (n === 1 ? '' : 's'); }

  function showTip(event, text) {
    tip.textContent = text; tip.hidden = false;
    var box = event.target.getBoundingClientRect();
    tip.style.left = (box.left + box.width / 2) + 'px';
    tip.style.top = box.top + 'px';
  }
  function hideTip() { tip.hidden = true; }

  // One-series bar chart. items: [{label, value, tip, now, onClick}]
  function bars(host, items, ticks, height) {
    // Drawn at the host's pixel width so labels stay a readable size.
    var width = Math.max(240, Math.round(host.clientWidth) || 960), pad = 22, base = height - 20, gap = width < 500 ? 1 : 2;
    var step = width / items.length;
    var max = Math.max.apply(null, items.map(function (i) { return i.value; }).concat([1]));
    var peak = items.reduce(function (best, item, index) { return item.value > items[best].value ? index : best; }, 0);
    var root = svg('svg', { viewBox: '0 0 ' + width + ' ' + height, role: 'img' });
    items.forEach(function (item, index) {
      var h = item.value ? Math.max(2, (base - pad) * item.value / max) : 0;
      var x = index * step + gap / 2;
      var hit = svg('rect', { x: index * step, y: 0, width: step, height: base, class: 'hit' + (item.onClick ? ' link' : ''), tabindex: 0 });
      hit.addEventListener('mouseenter', function (e) { showTip(e, item.tip); });
      hit.addEventListener('focus', function (e) { showTip(e, item.tip); });
      hit.addEventListener('mouseleave', hideTip);
      hit.addEventListener('blur', hideTip);
      if (item.onClick) {
        hit.addEventListener('click', item.onClick);
        hit.addEventListener('keydown', function (e) { if (e.key === 'Enter') item.onClick(); });
      }
      root.appendChild(hit);
      root.appendChild(svg('rect', { x: x, y: base - h, width: step - gap, height: h, class: 'bar' + (item.now ? ' now' : '') }));
      if (index === peak && item.value) {
        root.appendChild(svg('text', { x: x + (step - gap) / 2, y: base - h - 6, 'text-anchor': 'middle', class: 'peak' }, String(item.value)));
      }
    });
    root.appendChild(svg('line', { x1: 0, x2: width, y1: base + 0.5, y2: base + 0.5 }));
    ticks.forEach(function (tick) {
      var anchor = tick.anchor || 'middle';
      var x = anchor === 'start' ? tick.index * step : anchor === 'end' ? (tick.index + 1) * step : (tick.index + 0.5) * step;
      root.appendChild(svg('text', { x: x, y: height - 4, 'text-anchor': anchor }, tick.label));
    });
    root.setAttribute('aria-label', host.dataset.label || '');
    host.replaceChildren(root);
  }

  function strip(hours) {
    var root = svg('svg', { viewBox: '0 0 192 18', 'aria-hidden': 'true' });
    var max = Math.max.apply(null, hours.concat([1]));
    hours.forEach(function (n, hour) {
      var h = n ? Math.max(3, 18 * n / max) : 2;
      root.appendChild(svg('rect', { x: hour * 8, y: 18 - h, width: 6, height: h, class: n ? 'on' : 'off' }));
    });
    return root;
  }

  function render(data) {
    state.data = data;
    state.date = data.date; state.today = data.today;
    var isToday = data.date === data.today;
    document.title = data.title;
    $('title').textContent = data.title;
    $('date').textContent = longDate(data.date);
    $('next').disabled = isToday;
    $('today').disabled = isToday;
    $('prev').disabled = !data.totals.first_date || data.date <= data.totals.first_date;

    $('f-day').textContent = data.totals.day.toLocaleString('en-US');
    $('f-day-note').textContent = isToday ? 'so far today' : 'on this day';
    $('f-species').textContent = data.totals.day_species;
    var fresh = data.species.filter(function (s) { return s.new; }).length;
    $('f-species-note').textContent = fresh ? plural(fresh, 'first') + ' for the station' : (isToday ? 'so far today' : 'on this day');
    $('f-all').textContent = data.totals.all_species;
    $('f-all-note').textContent = data.totals.first_date ? 'since ' + shortDate(data.totals.first_date) + ' ' + data.totals.first_date.slice(0, 4) : '';
    if (data.latest) {
      $('f-last').textContent = data.latest.com;
      $('f-last-note').textContent = (data.latest.date === data.today ? 'today' : shortDate(data.latest.date)) + ' at ' + hm(data.latest.time);
    } else {
      $('f-last').textContent = 'Nothing yet';
      $('f-last-note').textContent = '';
    }

    var nowHour = isToday ? +data.now.slice(0, 2) : -1;
    $('hours').dataset.label = 'Detections per hour on ' + longDate(data.date);
    bars($('hours'), data.hourly.map(function (n, hour) {
      var label = String(hour).padStart(2, '0');
      return { value: n, now: hour === nowHour, tip: label + ':00 – ' + label + ':59 · ' + plural(n, 'detection') };
    }), [0, 3, 6, 9, 12, 15, 18, 21].map(function (h) { return { index: h, label: String(h).padStart(2, '0') }; }), 200);

    var body = $('species').tBodies[0];
    body.replaceChildren();
    data.species.forEach(function (s) {
      var row = el('tr');
      var name = el('td', { class: 'name' }, s.com);
      if (s.new) name.appendChild(el('span', { class: 'new' }, 'First time'));
      name.appendChild(el('span', { class: 'sci' }, s.sci));
      row.appendChild(name);
      row.appendChild(el('td', { class: 'num' }, s.n));
      row.appendChild(el('td', { class: 'num' }, hm(s.first)));
      row.appendChild(el('td', { class: 'num' }, hm(s.last)));
      row.appendChild(el('td', { class: 'num' }, Math.round(s.best * 100) + '%'));
      var cell = el('td', { class: 'strip' });
      cell.appendChild(strip(s.hours));
      row.appendChild(cell);
      body.appendChild(row);
    });
    $('species').hidden = !data.species.length;
    $('species-empty').hidden = !!data.species.length;
    $('species-count').textContent = data.species.length || '';

    var recent = $('recent').tBodies[0];
    recent.replaceChildren();
    data.recent.forEach(function (r) {
      var row = el('tr');
      row.appendChild(el('td', { class: 'time' }, hm(r.time)));
      row.appendChild(el('td', { class: 'name' }, r.com));
      row.appendChild(el('td', { class: 'num' }, Math.round(r.conf * 100) + '%'));
      recent.appendChild(row);
    });

    $('days').dataset.label = 'Detections per day, last 30 days';
    bars($('days'), data.days.map(function (d) {
      return {
        value: d.n, now: d.date === data.date,
        tip: shortDate(d.date) + ' · ' + plural(d.n, 'detection') + ', ' + d.species + ' species',
        onClick: function () { load(d.date); }
      };
    }), [0, 14, 29].map(function (i) { return { index: i, label: shortDate(data.days[i].date), anchor: i === 0 ? 'start' : i === 29 ? 'end' : 'middle' }; }), 180);

    var status = $('status');
    status.className = '';
    if (!data.last_push) {
      status.textContent = 'Waiting for the first report from the station.';
    } else {
      var minutes = Math.max(0, Math.round((Date.now() - Date.parse(data.last_push)) / 60000));
      var ago = minutes < 1 ? 'just now' : minutes < 90 ? plural(minutes, 'minute') + ' ago'
        : minutes < 2880 ? plural(Math.round(minutes / 60), 'hour') + ' ago' : plural(Math.round(minutes / 1440), 'day') + ' ago';
      status.textContent = 'Station last reported ' + ago + '.';
      if (minutes > 15) status.className = 'stale';
    }
  }

  function load(date) {
    var url = 'api.php?view=summary' + (date ? '&date=' + encodeURIComponent(date) : '');
    return fetch(url).then(function (r) { return r.json(); }).then(function (data) {
      if (!data.ok) throw new Error(data.error || 'unavailable');
      render(data);
      if (history.replaceState) {
        history.replaceState(null, '', data.date === data.today ? location.pathname : location.pathname + '?date=' + data.date);
      }
    }).catch(function () {
      $('status').textContent = 'The monitor could not be reached. Retrying.';
      $('status').className = 'stale';
    });
  }

  function loadLifelist() {
    fetch('api.php?view=lifelist').then(function (r) { return r.json(); }).then(function (data) {
      var body = $('lifelist').tBodies[0];
      body.replaceChildren();
      data.species.forEach(function (s) {
        var row = el('tr');
        var name = el('td', { class: 'name' }, s.com);
        name.appendChild(el('span', { class: 'sci' }, s.sci));
        row.appendChild(name);
        row.appendChild(el('td', { class: 'num' }, s.n.toLocaleString('en-US')));
        row.appendChild(el('td', { class: 'num' }, s.first_seen));
        row.appendChild(el('td', { class: 'num' }, s.last_seen));
        body.appendChild(row);
      });
    });
  }

  $('prev').addEventListener('click', function () { load(shift(state.date, -1)); });
  $('next').addEventListener('click', function () { load(shift(state.date, 1)); });
  $('today').addEventListener('click', function () { load(null); });
  $('lifelist-toggle').addEventListener('click', function () {
    state.lifelist = !state.lifelist;
    $('lifelist').hidden = !state.lifelist;
    this.textContent = state.lifelist ? 'Hide' : 'Show';
    if (state.lifelist) loadLifelist();
  });

  var resizeTimer = null;
  window.addEventListener('resize', function () {
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(function () { if (state.data) render(state.data); }, 150);
  });

  var asked = new URLSearchParams(location.search).get('date');
  load(/^\d{4}-\d{2}-\d{2}$/.test(asked || '') ? asked : null);
  setInterval(function () {
    if (document.hidden) return;
    if (state.date === state.today || state.date === null) load(null);
  }, 60000);
})();
