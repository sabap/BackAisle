(function () {
  var boot = window.BackAisleNoc || {};
  var auto = !!boot.autoRotate;
  var rotateSec = clamp(boot.rotateSec, 15, 240, 70);
  var tiltPct = clamp(boot.tiltPct, 0, 100, 30);
  var zoomPct = clamp(boot.zoomPct, 0, 100, 64);
  var power = boot.power || [];
  var tempSeries = boot.temp || [];
  var humid = boot.humid || [];
  var angle = 0;
  var last = 0;
  var sign = signature(boot.idfs);

  function clamp(value, min, max, fallback) {
    var n = Number(value);
    if (!isFinite(n)) n = fallback;
    if (n < min) n = min;
    if (n > max) n = max;
    return n;
  }

  function signature(list) {
    return (list || []).map(function (row) {
      return String(row.id) + ':' + String(row.racks || 0) + ':' + String(row.units || 0);
    }).join(',');
  }

  function hexRgba(hex, a) {
    var m = /^#?([0-9a-f]{6})$/i.exec(hex || '');
    if (!m) return 'rgba(91,159,212,' + a + ')';
    var n = parseInt(m[1], 16);
    return 'rgba(' + ((n >> 16) & 255) + ',' + ((n >> 8) & 255) + ',' + (n & 255) + ',' + a + ')';
  }

  function fmtTick(t) {
    if (!t) return '';
    var d = new Date(String(t).replace(' ', 'T') + 'Z');
    if (isNaN(d.getTime())) return String(t).slice(5, 16);
    return (d.getUTCMonth() + 1) + '/' + d.getUTCDate() + ' ' + String(d.getUTCHours()).padStart(2, '0') + 'h';
  }

  function drawChart(canvas, points, color) {
    if (!canvas) return;
    var dpr = window.devicePixelRatio || 1;
    var cssW = Math.max(canvas.clientWidth || 320, 160);
    var cssH = Math.max(canvas.clientHeight || 140, 96);
    canvas.width = Math.round(cssW * dpr);
    canvas.height = Math.round(cssH * dpr);
    var ctx = canvas.getContext('2d');
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    ctx.clearRect(0, 0, cssW, cssH);
    var vals = (points || []).map(function (p) { return p.v; }).filter(function (v) {
      return v !== null && v !== undefined;
    });
    if (!vals.length) {
      ctx.fillStyle = '#8b9aab';
      ctx.font = '13px Segoe UI, sans-serif';
      ctx.fillText('no samples yet', 16, cssH / 2);
      return;
    }
    var pad = { l: 42, r: 12, t: 14, b: 28 };
    var min = Math.min.apply(null, vals);
    var max = Math.max.apply(null, vals);
    var padY = (max - min) * 0.12 || Math.abs(max) * 0.05 || 1;
    var y0 = min - padY;
    var y1 = max + padY;
    var span = (y1 - y0) || 1;
    var innerW = cssW - pad.l - pad.r;
    var innerH = cssH - pad.t - pad.b;
    function xAt(i) { return pad.l + (i / Math.max(points.length - 1, 1)) * innerW; }
    function yAt(v) { return pad.t + (1 - (v - y0) / span) * innerH; }
    ctx.strokeStyle = 'rgba(36,48,66,.9)';
    ctx.fillStyle = '#8b9aab';
    ctx.font = '11px Segoe UI, sans-serif';
    ctx.lineWidth = 1;
    for (var g = 0; g <= 4; g++) {
      var gv = y0 + (span * g) / 4;
      var y = yAt(gv);
      ctx.beginPath();
      ctx.moveTo(pad.l, y);
      ctx.lineTo(cssW - pad.r, y);
      ctx.stroke();
      ctx.textAlign = 'right';
      ctx.fillText(gv >= 100 ? gv.toFixed(0) : gv.toFixed(1), pad.l - 6, y + 4);
    }
    var coords = [];
    points.forEach(function (p, i) {
      if (p.v === null || p.v === undefined) return;
      coords.push([xAt(i), yAt(p.v)]);
    });
    if (!coords.length) return;
    var stroke = color || '#5b9fd4';
    var grd = ctx.createLinearGradient(0, pad.t, 0, cssH - pad.b);
    grd.addColorStop(0, hexRgba(stroke, 0.32));
    grd.addColorStop(1, hexRgba(stroke, 0.02));
    ctx.beginPath();
    coords.forEach(function (c, i) { if (i === 0) ctx.moveTo(c[0], c[1]); else ctx.lineTo(c[0], c[1]); });
    ctx.lineTo(coords[coords.length - 1][0], cssH - pad.b);
    ctx.lineTo(coords[0][0], cssH - pad.b);
    ctx.closePath();
    ctx.fillStyle = grd;
    ctx.fill();
    ctx.beginPath();
    coords.forEach(function (c, i) { if (i === 0) ctx.moveTo(c[0], c[1]); else ctx.lineTo(c[0], c[1]); });
    ctx.strokeStyle = stroke;
    ctx.lineWidth = 2.25;
    ctx.lineJoin = 'round';
    ctx.lineCap = 'round';
    ctx.stroke();
    var end = coords[coords.length - 1];
    ctx.beginPath();
    ctx.arc(end[0], end[1], 3.5, 0, Math.PI * 2);
    ctx.fillStyle = stroke;
    ctx.fill();
    ctx.fillStyle = '#8b9aab';
    ctx.textAlign = 'left';
    var firstT = points[0] && points[0].t;
    var mid = points[Math.floor(points.length / 2)];
    var lastT = points[points.length - 1] && points[points.length - 1].t;
    ctx.fillText(fmtTick(firstT), pad.l, cssH - 8);
    ctx.textAlign = 'center';
    ctx.fillText(fmtTick(mid && mid.t), pad.l + innerW / 2, cssH - 8);
    ctx.textAlign = 'right';
    ctx.fillText(fmtTick(lastT), cssW - pad.r, cssH - 8);
  }

  function paint() {
    drawChart(document.getElementById('noc-power'), power, '#5b9fd4');
    drawChart(document.getElementById('noc-temp'), tempSeries, '#ff7a45');
    drawChart(document.getElementById('noc-rh'), humid, '#3ddc97');
  }

  var cardW = 380;
  var mode = 'rigid';
  var radius = 0;
  var naturalR = 0;
  var visualStep = 36;
  // Apparent size of the focused closet in 0.5.129, including zoom and perspective.
  var focusScale = 1.443;

  function normDeg(deg) {
    var d = deg % 360;
    if (d > 180) d -= 360;
    if (d < -180) d += 360;
    return d;
  }

  function viewZoom() {
    return 0.62 + (zoomPct / 100) * 0.7;
  }

  // A full circle of many closets puts translateZ past the camera. The focused
  // closet keeps its size. The others sit on a wider ring around it.
  function radiusLimit(stageW, stageH) {
    var zoom = viewZoom();
    if (zoom < 0.2) zoom = 0.2;
    var tiltRad = (tiltPct * 0.4) * Math.PI / 180;
    var room = Math.max(64, stageH * 0.12);
    var byTilt = tiltRad > 0.02 ? (room / Math.sin(tiltRad)) : 5000;
    var byCam = (1800 * 0.16) / zoom;
    var byStage = Math.max(180, stageW * 0.22);
    return Math.max(160, Math.min(byTilt, byCam, byStage));
  }

  function recomputeRadius() {
    var stage = document.getElementById('nocStage');
    var stageW = stage ? (stage.clientWidth || 1280) : 1280;
    var stageH = stage ? (stage.clientHeight || 640) : 640;
    var limit = radiusLimit(stageW, stageH);
    var n = document.querySelectorAll('.noc-slot').length;
    mode = (n > 4 && naturalR > limit) ? 'wheel' : 'rigid';
    if (n < 2 || mode === 'wheel') radius = 0;
    else radius = Math.round(naturalR);
  }

  function wheelMetrics(stageW, stageH) {
    var zoom = viewZoom();
    if (zoom < 0.2) zoom = 0.2;
    var tiltDeg = tiltPct * 0.4;
    // Screen radii. The focused closet stays put at the default zoom.
    // The zoom slider scales that fitted picture.
    var fitted = 0.62 + 0.64 * 0.7;
    var gain = zoom / fitted;
    if (!isFinite(gain) || gain < 0.2) gain = 0.2;
    var rx = Math.max(220, stageW * 0.40) / zoom;
    var ry = Math.max(90, Math.min(stageH * 0.20, 170)) / zoom;
    var focusLocal = focusScale / zoom;
    return { rx: rx, ry: ry, focusLocal: focusLocal, zoom: zoom, gain: gain, tiltDeg: tiltDeg };
  }

  function place() {
    var ring = document.getElementById('nocRing');
    if (!ring) return;
    recomputeRadius();
    var cards = ring.querySelectorAll('.noc-slot');
    var n = cards.length;
    var tilt = tiltPct * 0.4;
    var zoom = viewZoom();
    var stage = document.getElementById('nocStage');
    if (mode !== 'wheel' || n < 2) {
      if (stage) stage.style.perspective = '1800px';
      var drop = stage ? Math.round((stage.clientHeight || 0) * 0.04) : 0;
      ring.style.transform = 'translateY(' + drop + 'px) scale(' + zoom.toFixed(3) + ') rotateX(' + tilt.toFixed(2) + 'deg) rotateY(' + angle.toFixed(3) + 'deg)';
      for (var r = 0; r < n; r++) {
        var turn = n > 1 ? (360 / n) * r : 0;
        cards[r].style.visibility = 'visible';
        cards[r].style.opacity = '1';
        cards[r].style.zIndex = '';
        cards[r].style.transform = 'rotateY(' + turn.toFixed(3) + 'deg) translateZ(' + radius + 'px)';
      }
      return;
    }
    var metrics = wheelMetrics(stage ? (stage.clientWidth || 1280) : 1280, stage ? (stage.clientHeight || 640) : 640);
    if (stage) stage.style.perspective = '1800px';
    ring.style.transform = 'scale(' + (metrics.zoom * metrics.gain).toFixed(3) + ') rotateX(' + metrics.tiltDeg.toFixed(2) + 'deg)';
    var step = 360 / n;
    for (var i = 0; i < n; i++) {
      var deg = normDeg(angle + step * i);
      var theta = deg * Math.PI / 180;
      var depth = (Math.cos(theta) + 1) / 2;
      var x = Math.sin(theta) * metrics.rx;
      var y = -(1 - Math.cos(theta)) * metrics.ry;
      var local = (0.22 + 0.78 * depth * depth) * metrics.focusLocal;
      cards[i].style.visibility = 'visible';
      cards[i].style.opacity = '1';
      cards[i].style.zIndex = String(Math.round(200 + depth * 800));
      cards[i].style.transform = 'translate(' + x.toFixed(1) + 'px, ' + y.toFixed(1) + 'px) scale(' + local.toFixed(3) + ')';
    }
  }

  function fitRacks() {
    var strips = document.querySelectorAll('.noc-strip');
    for (var i = 0; i < strips.length; i++) {
      var strip = strips[i];
      var racks = strip.parentElement;
      if (!racks) continue;
      strip.style.transform = 'none';
      var availW = racks.clientWidth;
      var availH = racks.clientHeight;
      var needW = strip.scrollWidth;
      var needH = strip.scrollHeight;
      var scale = 1;
      if (needW > 0 && availW > 0) scale = availW / needW;
      if (needH > 0 && availH > 0) scale = Math.min(scale, availH / needH);
      if (scale < 0.35) scale = 0.35;
      if (scale > 1.85) scale = 1.85;
      strip.style.transformOrigin = 'center top';
      strip.style.transform = 'scale(' + scale.toFixed(3) + ')';
    }
  }

  function layout() {
    var ring = document.getElementById('nocRing');
    var stage = document.getElementById('nocStage');
    if (!ring || !stage) {
      paint();
      return;
    }
    var cards = ring.querySelectorAll('.noc-slot');
    var n = cards.length;
    var stageW = stage.clientWidth || 1280;
    var stageH = stage.clientHeight || 640;
    var cardH = Math.round(Math.min(stageH * (n > 4 ? 0.56 : 0.72), n > 4 ? 390 : 460));
    ring.style.height = cardH + 'px';
    ring.style.width = '360px';
    var widest = 300;
    var strips = ring.querySelectorAll('.noc-strip');
    for (var s = 0; s < strips.length; s++) {
      strips[s].style.transform = 'none';
      if (strips[s].scrollWidth > widest) widest = strips[s].scrollWidth;
    }
    var widthCap = n > 4 ? stageW * 0.32 : stageW * 0.46;
    var widthMax = n > 4 ? 340 : 860;
    cardW = Math.round(Math.min(widthCap, widthMax, Math.max(320, widest + 72)));
    ring.style.width = cardW + 'px';
    naturalR = 0;
    if (n === 2) naturalR = cardW * 0.92;
    else if (n > 2) naturalR = (cardW / 2) / Math.tan(Math.PI / n);
    place();
    fitRacks();
    paint();
  }

  function frame(now) {
    if (!last) last = now;
    var dt = (now - last) / 1000;
    last = now;
    if (dt < 0) dt = 0;
    if (dt > 0.25) dt = 0.25;
    var ring = document.getElementById('nocRing');
    var n = ring ? ring.children.length : 0;
    if (auto && n > 1 && rotateSec > 0) angle -= (360 / rotateSec) * dt;
    place();
    window.requestAnimationFrame(frame);
  }

  function clockText(d) {
    var days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
    var months = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    var hh = String(d.getHours()).padStart(2, '0');
    var mm = String(d.getMinutes()).padStart(2, '0');
    var ss = String(d.getSeconds()).padStart(2, '0');
    return days[d.getDay()] + ', ' + months[d.getMonth()] + ' ' + d.getDate() + '  ' + hh + ':' + mm + ':' + ss;
  }

  function tickClock() {
    var el = document.getElementById('nocClock');
    if (el) el.textContent = clockText(new Date());
  }

  function stamp() {
    var el = document.getElementById('nocUpdated');
    if (!el) return;
    var d = new Date();
    var hh = String(d.getHours()).padStart(2, '0');
    var mm = String(d.getMinutes()).padStart(2, '0');
    var ss = String(d.getSeconds()).padStart(2, '0');
    el.textContent = 'Last update: ' + hh + ':' + mm + ':' + ss;
  }

  var alertSig = '';
  var previewHold = false;

  function applyPreview(data) {
    if (!data || data.type !== 'backaisle-noc-preview') return;
    previewHold = true;
    if (typeof data.autoRotate === 'boolean') auto = data.autoRotate;
    if (data.rotateSec != null) rotateSec = clamp(data.rotateSec, 15, 240, rotateSec);
    if (data.tiltPct != null) tiltPct = clamp(data.tiltPct, 0, 100, tiltPct);
    if (data.zoomPct != null) zoomPct = clamp(data.zoomPct, 0, 100, zoomPct);
  }

  window.addEventListener('message', function (ev) {
    if (ev.origin !== window.location.origin) return;
    applyPreview(ev.data);
  });

  function esc(value) {
    return String(value == null ? '' : value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function alertWhen(iso) {
    if (!iso) return '';
    var raw = String(iso);
    var d = new Date(raw.indexOf('T') >= 0 ? raw : raw.replace(' ', 'T') + 'Z');
    if (isNaN(d.getTime())) return raw.slice(0, 19);
    var months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    var hh = String(d.getHours()).padStart(2, '0');
    var mm = String(d.getMinutes()).padStart(2, '0');
    var ss = String(d.getSeconds()).padStart(2, '0');
    return months[d.getMonth()] + ' ' + d.getDate() + '  ' + hh + ':' + mm + ':' + ss;
  }

  function alertSignature(list) {
    return (list || []).map(function (row) {
      return [
        row.id, row.severity, row.status, row.cleared ? 1 : 0, row.label,
        row.title, row.message, row.opened, row.cleared_at
      ].join('\u0001');
    }).join('\u0002');
  }

  function renderAlerts(list) {
    var host = document.getElementById('nocAlerts');
    var box = document.getElementById('nocAlertsList');
    var countEl = document.getElementById('nocAlertsCount');
    if (!host || !box) return;
    var items = Array.isArray(list) ? list.slice(0, 10) : [];
    var sig = alertSignature(items);
    if (sig === alertSig) return;
    alertSig = sig;
    if (!items.length) {
      box.textContent = '';
      host.hidden = true;
      if (countEl) countEl.textContent = '';
      return;
    }
    host.hidden = false;
    if (countEl) countEl.textContent = String(items.length);
    var html = '';
    for (var i = 0; i < items.length; i++) {
      var row = items[i] || {};
      var sev = row.severity === 'crit' || row.severity === 'warn' ? row.severity : 'info';
      var cleared = !!row.cleared || row.status === 'cleared';
      var label = row.label ? String(row.label) : (cleared ? 'Cleared' : (row.status === 'acked' ? 'Acked' : 'Active'));
      var marker = cleared
        ? '<span class="noc-alert-check" aria-label="Cleared">\u2713</span>'
        : '<span class="noc-alert-pulse" aria-hidden="true"></span>';
      var when = alertWhen(row.opened);
      if (cleared && row.cleared_at) {
        when = (when ? when + ' \u00b7 ' : '') + 'cleared ' + alertWhen(row.cleared_at);
      }
      html += '<div class="noc-alert-chip sev-' + sev + (cleared ? ' is-cleared' : '') + '">'
        + marker
        + '<div class="noc-alert-body">'
        + '<div class="noc-alert-title">' + esc(row.title || 'Alert')
        + ' <span class="noc-alert-state' + (cleared ? ' state-cleared' : '') + '">' + esc(label) + '</span></div>'
        + (row.message ? '<p class="noc-alert-msg">' + esc(row.message) + '</p>' : '')
        + (when ? '<p class="noc-alert-when">' + esc(when) + '</p>' : '')
        + '</div></div>';
    }
    box.innerHTML = html;
  }

  function applyRows(rows) {
    var byId = {};
    (rows || []).forEach(function (row) { byId[String(row.id)] = row; });
    var cards = document.querySelectorAll('.noc-slot');
    for (var i = 0; i < cards.length; i++) {
      var card = cards[i];
      var row = byId[card.getAttribute('data-idf') || ''];
      if (!row) continue;
      var alarm = row.alarm === 'warn' || row.alarm === 'crit' ? row.alarm : 'ok';
      card.classList.remove('alarm-ok', 'alarm-warn', 'alarm-crit');
      card.classList.add('alarm-' + alarm);
      var temp = card.querySelector('[data-temp]');
      if (temp) temp.textContent = row.temp ? String(row.temp) : 'No reading';
    }
  }

  function poll() {
    var url = boot.apiUrl || '/api_noc.php';
    window.fetch(url, { cache: 'no-store', credentials: 'same-origin' }).then(function (res) {
      if (!res.ok) throw new Error('status');
      return res.json();
    }).then(function (data) {
      if (!data || data.ok === false) throw new Error('payload');
      if (signature(data.idfs) !== sign) {
        window.location.reload();
        return;
      }
      if (!previewHold) {
        if (typeof data.auto_rotate === 'boolean') auto = data.auto_rotate;
        if (data.rotate_sec != null) rotateSec = clamp(data.rotate_sec, 15, 240, rotateSec);
        if (data.tilt_pct != null) tiltPct = clamp(data.tilt_pct, 0, 100, tiltPct);
        if (data.zoom_pct != null) zoomPct = clamp(data.zoom_pct, 0, 100, zoomPct);
      }
      power = data.power || [];
      tempSeries = data.temp || [];
      humid = data.humid || [];
      applyRows(data.idfs);
      renderAlerts(data.alerts);
      paint();
      var status = document.getElementById('nocStatus');
      if (status) status.textContent = 'Live';
      stamp();
    }).catch(function () {
      var status = document.getElementById('nocStatus');
      if (status) status.textContent = 'Not updated';
    });
  }

  renderAlerts(boot.alerts);
  if (window.parent && window.parent !== window) {
    window.parent.postMessage({ type: 'backaisle-noc-preview-ready' }, window.location.origin);
  }
  tickClock();
  stamp();
  window.setInterval(tickClock, 1000);
  window.addEventListener('resize', layout);
  window.addEventListener('load', layout);
  layout();
  window.requestAnimationFrame(frame);
  window.setInterval(poll, Number(boot.pollMs) || 20000);
})();
