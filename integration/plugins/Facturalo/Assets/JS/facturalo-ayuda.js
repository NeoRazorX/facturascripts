/* Facturizate · ayuda: manual y asistente de consultas. Habla solo con este servidor (AyudaApi). Todo el texto se pinta con textContent. */
(() => {
  'use strict';
  const API = 'AyudaApi';
  const CONTACTO = 'info@facturizate.com';
  const h = (tag, attrs, ...hijos) => {
    const e = document.createElement(tag);
    for (const [k, v] of Object.entries(attrs || {})) {
      if (k === 'class') e.className = v; else if (k.startsWith('on')) e.addEventListener(k.slice(2), v); else e.setAttribute(k, v);
    }
    for (const c of hijos.flat()) if (c != null) e.append(c.nodeType ? c : document.createTextNode(String(c)));
    return e;
  };
  const llamar = async (accion, cuerpo) => {
    try {
      const r = await fetch(`${API}?accion=${encodeURIComponent(accion)}`, {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-Fz-Ayuda': '1' }, body: JSON.stringify(cuerpo || {}),
      });
      const d = await r.json().catch(() => null);
      return { ok: r.status === 200, status: r.status, d };
    } catch { return { ok: false, status: 0, d: null }; }
  };

  // Markdown mínimo del manual: párrafos, listas, negrita, titulares y enlaces INTERNOS [texto](NombreDePantalla[?x=y]); nada de HTML ni imágenes ni URLs.
  // Solo se admite el nombre de un controlador del programa (sin barras ni esquema): cualquier otra cosa se pinta como texto.
  const RUTA = /^[A-Z][A-Za-z]{2,40}(\?[A-Za-z0-9_=&.-]{0,80})?$/;
  const inline = (t) => {
    const out = []; let i = 0;
    for (const m of t.matchAll(/\*\*([^*]+)\*\*|\[([^\]\n]{1,80})\]\(([^)\s]{1,140})\)/g)) {
      out.push(t.slice(i, m.index));
      if (m[1] !== undefined) out.push(h('strong', {}, m[1]));
      else if (RUTA.test(m[3])) out.push(h('a', { href: m[3], class: 'fl-ayuda-ir' }, m[2]));
      else out.push(m[2]);
      i = m.index + m[0].length;
    }
    out.push(t.slice(i)); return out;
  };
  const markdown = (md) => {
    const cont = h('div', { class: 'fl-ayuda-md' }); let lista = null, par = [];
    const cierra = () => { if (par.length) { cont.append(h('p', {}, inline(par.join(' ')))); par = []; } lista = null; };
    for (const linea of String(md || '').replace(/<!--[\s\S]*?-->/g, '').split('\n')) {
      const t = linea.trim();
      if (!t) { cierra(); continue; }
      let m;
      if ((m = t.match(/^#{1,4}\s+(.*)$/))) { cierra(); cont.append(h('h3', {}, m[1])); continue; }
      if ((m = t.match(/^(?:[-*]|\d+\.)\s+(.*)$/))) { if (par.length) cierra(); if (!lista) { lista = h(/^\d/.test(t) ? 'ol' : 'ul', {}); cont.append(lista); } lista.append(h('li', {}, inline(m[1]))); continue; }
      if (!lista) par.push(t); else lista.lastChild.append(' ', ...inline(t));
    }
    cierra(); return cont;
  };

  const sinAyuda = () => h('p', { class: 'fl-ayuda-aviso' }, 'No podemos mostrarte la ayuda ahora mismo. Escríbenos a ', h('a', { href: `mailto:${CONTACTO}` }, CONTACTO), ' y te ayudamos.');
  const enlaceSeccion = (s) => h('a', { href: `Ayuda#${s.ancla}` }, s.titulo);

  // ---------- asistente (panel flotante en todas las pantallas) ----------
  const montarAsistente = () => {
    if (document.getElementById('fl-ayuda-boton') || !document.querySelector('.fl-header')) return;
    const msgs = h('div', { class: 'fl-ayuda-msgs', role: 'log', 'aria-live': 'polite' });
    const entrada = h('input', { type: 'text', maxlength: '300', 'aria-label': 'Tu pregunta', placeholder: 'Escribe tu pregunta…', autocomplete: 'off' });
    const enviar = h('button', { type: 'submit', class: 'btn btn-primary btn-sm' }, 'Preguntar');
    const form = h('form', { class: 'fl-ayuda-form' }, entrada, enviar);
    const panel = h('section', { id: 'fl-ayuda-panel', class: 'fl-ayuda-panel', hidden: '', 'aria-label': 'Asistente de ayuda' },
      h('header', {}, h('strong', {}, 'Ayuda de Facturizate'), h('a', { href: 'Ayuda', class: 'fl-ayuda-manual' }, 'Ver el manual')), msgs, form);
    const boton = h('button', { id: 'fl-ayuda-boton', type: 'button', class: 'fl-ayuda-boton', 'aria-expanded': 'false', 'aria-controls': 'fl-ayuda-panel' },
      h('i', { class: 'fa-solid fa-circle-question', 'aria-hidden': 'true' }), ' Ayuda');
    const burbuja = (cls, ...c) => { const b = h('div', { class: `fl-ayuda-burbuja ${cls}` }, ...c); msgs.append(b); msgs.scrollTop = msgs.scrollHeight; return b; };
    boton.addEventListener('click', () => {
      const abre = panel.hidden; panel.hidden = !abre; boton.setAttribute('aria-expanded', String(abre));
      if (abre) { if (!msgs.children.length) burbuja('bot', '¡Hola! Pregúntame cómo se hace algo en Facturizate. No escribas datos personales ni de clientes.'); entrada.focus(); }
    });
    panel.addEventListener('keydown', (e) => { if (e.key === 'Escape') { panel.hidden = true; boton.setAttribute('aria-expanded', 'false'); boton.focus(); } });
    form.addEventListener('submit', async (e) => {
      e.preventDefault(); const q = entrada.value.trim(); if (!q) return;
      burbuja('yo', q); entrada.value = ''; enviar.disabled = true;
      const espera = burbuja('bot', 'Buscando en el manual…');
      const r = await llamar('preguntar', { pregunta: q });
      espera.remove(); enviar.disabled = false;
      if (r.status === 429) { burbuja('bot', 'Has hecho muchas preguntas seguidas. Inténtalo de nuevo más tarde o escríbenos a ' + CONTACTO + '.'); return; }
      if (!r.ok || !r.d) { burbuja('bot', sinAyuda()); return; }
      const d = r.d;
      if (d.modo === 'ia' && d.respuesta) {
        const b = burbuja('bot', markdown(d.respuesta));
        if ((d.fuentes || []).length) b.append(h('p', { class: 'fl-ayuda-fuentes' }, 'Más información: ', ...d.fuentes.flatMap((s, i) => [i ? ' · ' : '', enlaceSeccion(s)])));
      } else if ((d.resultados || []).length) {
        burbuja('bot', h('p', {}, 'Esto puede ayudarte:'), h('ul', {}, d.resultados.map((s) => h('li', {}, enlaceSeccion(s)))));
      } else {
        burbuja('bot', 'No he encontrado nada sobre eso en el manual. Escríbenos a ', h('a', { href: `mailto:${CONTACTO}` }, CONTACTO), ' y te respondemos.');
      }
    });
    document.body.append(boton, panel);
  };

  // ---------- pantalla del manual ----------
  const montarPagina = async (raiz) => {
    const buscador = h('input', { type: 'search', class: 'form-control', 'aria-label': 'Buscar en el manual', placeholder: 'Buscar en el manual…' });
    const indice = h('nav', { class: 'fl-ayuda-indice', 'aria-label': 'Índice del manual' });
    const lectura = h('article', { class: 'fl-ayuda-lectura', tabindex: '-1' });
    raiz.append(h('div', { class: 'row g-4' }, h('div', { class: 'col-lg-4' }, buscador, indice), h('div', { class: 'col-lg-8' }, lectura)));
    const r = await llamar('indice', {});
    if (!r.ok || !r.d || !Array.isArray(r.d.secciones)) { lectura.append(sinAyuda()); return; }
    const pinta = (lista) => {
      indice.replaceChildren(); let cap = null;
      for (const s of lista) {
        if (s.capitulo !== cap) { cap = s.capitulo; indice.append(h('h2', { class: 'fl-ayuda-cap' }, cap || 'General')); }
        indice.append(h('a', { href: `#${s.ancla}`, class: 'fl-ayuda-enlace' }, s.titulo));
      }
    };
    pinta(r.d.secciones);
    const abre = async () => {
      const ancla = decodeURIComponent(location.hash.replace(/^#/, '')); if (!/^[a-z0-9-]{1,200}$/.test(ancla)) return;
      const s = await llamar('seccion', { ancla });
      lectura.replaceChildren();
      if (!s.ok || !s.d || !s.d.titulo) { lectura.append(h('p', {}, 'Esa sección no existe o ya no está disponible.')); return; }
      lectura.append(h('h2', {}, s.d.titulo), markdown(s.d.cuerpo)); lectura.focus();
    };
    window.addEventListener('hashchange', abre); abre();
    let t; buscador.addEventListener('input', () => {
      clearTimeout(t); t = setTimeout(async () => {
        const q = buscador.value.trim(); if (q.length < 2) { pinta(r.d.secciones); return; }
        const b = await llamar('buscar', { q }); pinta(b.ok && b.d && Array.isArray(b.d.resultados) ? b.d.resultados : []);
      }, 300);
    });
  };

  const arranca = () => {
    const pagina = document.getElementById('fl-ayuda-pagina');
    if (pagina) montarPagina(pagina);
    montarAsistente();
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', arranca); else arranca();
})();
