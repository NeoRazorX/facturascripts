/* Facturizate web: conmutador de precios, resumen, validacion y envio del formulario, barra CTA movil. Sin dependencias. */
(function () {
  'use strict';
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };

  var PRICES = { esencial: [10, 100], profesional: [15, 150], completo: [25, 250] };
  var NAMES = { esencial: 'Esencial', profesional: 'Profesional', completo: 'Completo' };
  var form = $('#form-contratar');
  var planSel = $('#plan'), perSel = $('#periodo');

  /* ---- conmutador mensual / anual ---- */
  var billing = 'mensual';
  var tog = $('#billing');
  function setBilling(b) {
    billing = b;
    $$('[data-m]').forEach(function (el) { el.textContent = el.getAttribute(b === 'anual' ? 'data-a' : 'data-m'); });
    $$('#billing button').forEach(function (btn) { btn.setAttribute('aria-pressed', String(btn.dataset.billing === b)); });
    if (perSel) perSel.value = b;
    summary();
  }
  if (tog) {
    tog.hidden = false;
    tog.addEventListener('click', function (e) { var b = e.target.closest('button[data-billing]'); if (b) setBilling(b.dataset.billing); });
  }

  /* ---- resumen del plan y modulos ---- */
  function summary() {
    if (!planSel) return;
    var p = planSel.value, a = perSel.value === 'anual', pr = PRICES[p];
    $('#sum-price').textContent = NAMES[p] + ' · ' + (a ? pr[1] + ' €/año' : pr[0] + ' €/mes') + ' + IVA';
    $('#sum-note').textContent = p === 'completo' ? 'Incluye los 7 módulos.' : (p === 'profesional' ? 'Incluye 3 módulos a elegir; los demás, 5 €/mes + IVA cada uno.' : 'Los módulos extra cuestan 5 €/mes + IVA cada uno.');
    var fs = $('#modulos-set'); fs.disabled = (p === 'completo');
    if (p === 'completo') $$('#modulos-set input').forEach(function (i) { i.checked = false; });
  }
  if (planSel) {
    planSel.addEventListener('change', summary);
    perSel.addEventListener('change', function () { setBilling(perSel.value); });
    $$('[data-plan]').forEach(function (a) { a.addEventListener('click', function () { planSel.value = a.dataset.plan; summary(); }); });
    var q = new URLSearchParams(location.search).get('plan');
    if (q && PRICES[q]) planSel.value = q;
    summary();
  }

  /* ---- validacion (mismas reglas que contratar.php) ---- */
  function nifOk(v) {
    v = v.toUpperCase().replace(/[\s-]/g, '');
    var L = 'TRWAGMYFPDXBNJZSQVHLCKE', m;
    if ((m = /^(\d{8})([A-Z])$/.exec(v))) return L[m[1] % 23] === m[2];
    if ((m = /^([XYZ])(\d{7})([A-Z])$/.exec(v))) return L[(('XYZ'.indexOf(m[1])) + m[2]) % 23] === m[3];
    return /^[ABCDEFGHJNPQRSUVW]\d{7}[0-9A-J]$/.test(v);
  }
  var RULES = {
    nombre: function (v) { return v.trim().length < 2 ? 'Escribe tu nombre y apellidos.' : ''; },
    empresa: function (v) { return v.trim().length < 2 ? 'Escribe el nombre de tu empresa o nombre comercial.' : ''; },
    nif: function (v) { return !v.trim() ? 'Escribe tu NIF o CIF.' : (nifOk(v) ? '' : 'Revisa el NIF/CIF: el formato no es válido.'); },
    email: function (v) { return /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(v.trim()) ? '' : 'Escribe un correo válido, por ejemplo nombre@empresa.es.'; },
    telefono: function (v) { return !v.trim() || (v.replace(/\D/g, '').length >= 6 && /^[+\d][\d\s().-]*$/.test(v.trim())) ? '' : 'Revisa el teléfono o déjalo en blanco.'; }
  };
  function showErr(name, msg) {
    var inp = $('#' + name), e = $('#' + name + '-e');
    if (!inp || !e) return;
    e.textContent = msg; e.hidden = !msg;
    if (msg) inp.setAttribute('aria-invalid', 'true'); else inp.removeAttribute('aria-invalid');
  }
  function check(name) {
    var inp = $('#' + name), msg;
    if (name === 'privacidad') msg = inp.checked ? '' : 'Debes aceptar la política de privacidad para enviar la solicitud.';
    else msg = RULES[name](inp.value);
    showErr(name, msg); return msg;
  }
  var FIELDS = ['nombre', 'empresa', 'nif', 'email', 'telefono', 'privacidad'];
  if (form) {
    FIELDS.forEach(function (n) {
      var i = $('#' + n);
      i.addEventListener(n === 'privacidad' ? 'change' : 'blur', function () { check(n); });
    });
    var status = $('#form-status'), ok = $('#form-ok'), btn = $('#submit-btn');
    var fail = function (msgs, focusEl) {
      status.innerHTML = '';
      var p = document.createElement('p'); p.style.margin = '0'; p.textContent = msgs; status.appendChild(p);
      status.hidden = false; (focusEl || status).focus();
    };
    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      status.hidden = true;
      var bad = FIELDS.filter(function (n) { return check(n); });
      if (bad.length) { fail('Revisa ' + bad.length + (bad.length > 1 ? ' campos' : ' campo') + ' marcado' + (bad.length > 1 ? 's' : '') + ' antes de enviar.', $('#' + bad[0])); return; }
      btn.disabled = true; btn.setAttribute('aria-busy', 'true'); var txt = btn.textContent; btn.textContent = 'Enviando…';
      fetch(form.action, { method: 'POST', body: new FormData(form), headers: { 'Accept': 'application/json' } })
        .then(function (r) { return r.json().then(function (j) { return { s: r.status, j: j }; }); })
        .then(function (res) {
          if (res.j && res.j.ok) { form.hidden = true; ok.hidden = false; ok.focus(); return; }
          if (res.j && res.j.errors) { Object.keys(res.j.errors).forEach(function (k) { showErr(k, res.j.errors[k]); }); }
          fail((res.j && res.j.error) || 'No hemos podido enviarla. Revisa los datos o escribe a info@telecoasesores.com.');
        })
        .catch(function () { fail('No hemos podido enviarla. Inténtalo de nuevo o escribe a info@telecoasesores.com.'); })
        .then(function () { btn.disabled = false; btn.removeAttribute('aria-busy'); btn.textContent = txt; });
    });
  }

  /* ---- barra CTA movil: visible tras el hero y oculta al llegar a #contratar ---- */
  var bar = $('#sticky-cta'), hero = $('#top'), target = $('#contratar');
  if (bar && hero && target && 'IntersectionObserver' in window) {
    var heroOut = false, formIn = false;
    var upd = function () { var s = heroOut && !formIn; bar.hidden = !s; document.body.classList.toggle('has-cta', s); };
    new IntersectionObserver(function (e) { heroOut = !e[0].isIntersecting && e[0].boundingClientRect.top < 0; upd(); }).observe(hero);
    new IntersectionObserver(function (e) { formIn = e[0].isIntersecting; upd(); }).observe(target);
  }
})();
