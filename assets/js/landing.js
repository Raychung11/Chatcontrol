/* Landing page only: the try-it chat, the today/with switch, the cost
   sliders and the plan finder. Replies are pre-written, no AI is called. */
(function () {
  'use strict';
  var $ = function (id) { return document.getElementById(id); };
  var calm = window.matchMedia('(prefers-reduced-motion: reduce)');
  var press = function (on, off) { on.setAttribute('aria-pressed', 'true'); off.setAttribute('aria-pressed', 'false'); };

  /* ---- Try-it chat ---- */
  var data = JSON.parse($('demo-data').textContent);
  var log = $('d-log'), asks = $('d-asks'), who = $('d-who'), hint = $('d-hint');
  var take = $('d-take'), reset = $('d-reset');
  var key = 'shop', auto = false, taken = false, busy = false, run = 0, asked = {};

  function later(ms, fn) {
    var mine = run;                       // a reset or new business cancels it
    setTimeout(function () { if (mine === run) fn(); }, calm.matches ? 0 : ms);
  }
  function add(cls, small, text) {
    var p = document.createElement('p');
    p.className = cls;
    if (small) { var s = document.createElement('small'); s.textContent = small; p.appendChild(s); }
    p.appendChild(document.createTextNode(text));
    log.appendChild(p);
    log.scrollTop = log.scrollHeight;
    return p;
  }
  function dropDraft() { var d = log.querySelector('.draft'); if (d) d.remove(); }
  function left() { return data[key].qa.filter(function (_, i) { return !asked[i]; }).length; }

  function refresh() {
    var d = data[key], at = document.activeElement;
    var had = asks.contains(at) ? at.textContent : null;   // keep keyboard focus in place
    asks.textContent = '';
    if (!taken) d.qa.forEach(function (qa, i) {
      if (asked[i]) return;
      var b = document.createElement('button');
      b.type = 'button'; b.textContent = qa[0];
      b.setAttribute('aria-disabled', String(busy));
      b.addEventListener('click', function () { if (!busy) ask(i); });
      asks.appendChild(b);
      if (qa[0] === had) b.focus({ preventScroll: true });
    });
    take.textContent = d.staff + ' takes over';
    take.hidden = taken;
    who.textContent = taken ? d.staff + ' has this chat' : (auto ? 'AI is answering' : 'Nobody assigned');
    who.className = taken ? 'taken' : '';
    hint.textContent = taken ? 'The AI stops sending once a person takes the chat.'
      : log.querySelector('.draft') ? 'Send the draft, or tap another question'
      : left() ? 'Tap a question your customer might ask' : 'Now let a person take over';
  }
  function showReply(i) {
    var qa = data[key].qa[i];
    if (auto) { add('out', 'AI reply, from your ' + qa[2], qa[1]); return; }
    var p = add('out draft', 'AI draft, from your ' + qa[2], qa[1]);
    var b = document.createElement('button');
    b.type = 'button'; b.className = 'send'; b.textContent = 'Send this reply';
    b.addEventListener('click', function () {
      p.className = 'out sent';
      p.querySelector('small').textContent = 'Sent by your staff, drafted by AI';
      b.remove(); refresh();
      (asks.querySelector('button') || take).focus({ preventScroll: true });
    });
    p.appendChild(b);
    log.scrollTop = log.scrollHeight;
  }
  function ask(i) {
    dropDraft();
    asked[i] = true; busy = true;
    add('in', 'Customer', data[key].qa[i][0]);
    refresh();
    (asks.querySelector('button') || take).focus({ preventScroll: true });
    var dots = null;
    later(350, function () {
      dots = add('out dots', '', '');
      dots.setAttribute('aria-hidden', 'true');
      dots.innerHTML = '<i></i><i></i><i></i>';
      log.scrollTop = log.scrollHeight;
      later(850, function () { dots.remove(); busy = false; showReply(i); refresh(); });
    });
  }
  function start(k) {
    run++; key = k; taken = false; busy = false; asked = { 0: true };
    log.textContent = '';
    $('d-title').textContent = data[k].title;
    add('in', 'Customer', data[k].qa[0][0]);
    showReply(0); refresh();
  }
  take.addEventListener('click', function () {
    var d = data[key];
    run++; busy = false; taken = true; dropDraft();
    var dots = log.querySelector('.dots'); if (dots) dots.remove();
    add('note', '', d.staff + ' took this chat');
    refresh();
    reset.focus({ preventScroll: true });
    later(500, function () { add('out person', d.staff, d.hello); });
  });
  reset.addEventListener('click', function () { start(key); });

  function setMode(isAuto) {
    if (isAuto === auto) return;
    auto = isAuto;
    if (auto) press($('m-auto'), $('m-draft')); else press($('m-draft'), $('m-auto'));
    if (taken) start(key); else {
      var d = log.querySelector('.draft .send');
      if (auto && d) { d.closest('.draft').querySelector('small').textContent = 'AI reply'; d.closest('.draft').className = 'out'; d.remove(); }
      refresh();
    }
  }
  $('m-auto').addEventListener('click', function () { setMode(true); });
  $('m-draft').addEventListener('click', function () { setMode(false); });

  document.querySelectorAll('input[name=biz]').forEach(function (r) {
    r.addEventListener('change', function () {
      start(r.value);
      document.querySelectorAll('[data-gain]').forEach(function (p) { p.classList.toggle('on', p.dataset.gain === r.value); });
    });
    if (r.checked && r.value !== 'shop') r.dispatchEvent(new Event('change')); // browser restored an earlier pick
  });
  if (document.querySelector('input[name=biz]:checked').value === 'shop') start('shop');

  /* ---- Today / with AiServe ---- */
  function compare(today) {
    $('gains').classList.toggle('today', today);
    if (today) press($('g-now'), $('g-with')); else press($('g-with'), $('g-now'));
  }
  $('g-now').addEventListener('click', function () { compare(true); });
  $('g-with').addEventListener('click', function () { compare(false); });

  /* ---- Cost of slow replies ---- */
  var finder = $('finder'), P = finder.dataset;
  var fmt = function (n) { return n.toLocaleString('en-MY', { maximumFractionDigits: 2 }); };
  function fill(r) { r.style.setProperty('--at', (r.value - r.min) / (r.max - r.min) * 100 + '%'); }
  function val(id) {
    var el = $(id), n = parseFloat(el.value);
    return isFinite(n) ? Math.min(Math.max(n, 0), parseFloat(el.max)) : 0;
  }
  function cost() {
    var order = val('c-order');
    $('c-lost').textContent = fmt(Math.round(val('c-missed') * 52 / 12 * val('c-buy') / 10 * order));
    var plan = P.cur + ' ' + fmt(+P.bundle) + ' team plan', n = order > 0 ? Math.ceil(P.bundle / order) : 0;
    $('c-cover').textContent = n
      ? 'Win back ' + n + (n === 1 ? ' sale' : ' sales') + ' a month and the ' + plan + ' is covered.'
      : 'Add your average sale to compare it with the ' + plan + '.';
  }
  document.querySelectorAll('input[data-for]').forEach(function (r) {
    var n = $(r.dataset.for);
    var sync = function () { r.value = val(n.id); fill(r); cost(); };
    r.addEventListener('input', function () { n.value = r.value; fill(r); cost(); });
    n.addEventListener('input', sync);
    sync();
  });

  /* ---- Plan finder. Same rules and prices as the plan cards. ---- */
  function pick() {
    var staff = +$('p-staff').value, seats = +P.bundleSeats, plan, price = +P.bundle, why;
    if (staff > seats || $('p-many').checked) {
      plan = 'enterprise'; price += Math.max(0, staff - seats) * P.extra;
      why = $('p-many').checked ? 'several WhatsApp numbers' : 'a team bigger than ' + seats;
    } else if (staff > +P.starterSeats || $('p-auto').checked) {
      plan = 'growth';
      why = staff > +P.starterSeats ? 'up to ' + seats + ' staff' : 'automatic replies and reports';
    } else { plan = 'starter'; price = +P.starter; why = 'up to ' + P.starterSeats + ' staff'; }
    $('p-count').textContent = staff;
    fill($('p-staff'));
    var name = plan.charAt(0).toUpperCase() + plan.slice(1), out = $('p-answer');
    out.textContent = '';
    var b = document.createElement('b'); b.textContent = name + ', ' + P.cur + ' ' + fmt(price);
    out.append(b, ' ' + P.per + ', for ' + why + '.');
    document.querySelectorAll('[data-plan]').forEach(function (a) { a.classList.toggle('fit', a.dataset.plan === plan); });
  }
  ['p-staff', 'p-auto', 'p-many'].forEach(function (id) { $(id).addEventListener('input', pick); });
  pick();
})();
