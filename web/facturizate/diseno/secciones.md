# Facturizate · wireframes de sección

Convención: M = móvil 390 px (1 columna, gutter 16), D = escritorio 1280 px (contenedor 1152 centrado). Alturas orientativas. Fondos alternan blanco → surface para ritmo; una sola franja navy (cumplimiento) y el pie. Clases de `tokens.css` entre paréntesis. El copy es marcador; manda la estrategia de marketing.

**CTA**: un único destino, el formulario `#contratar`. Primario rojo en: cabecera, hero, plan destacado, CTA final, barra fija móvil. Secundarios navy en el resto.

## 0. Cabecera (sticky, `.header`)
- M (64 px): logo SVG 36 px izq. · botón "Empezar" `.btn--primary` der. (sin hamburguesa: la página es de una sola vía; anclas accesibles en el pie). Línea roja 4 px inferior.
- D: logo · nav (Cómo funciona, VERI*FACTU, Precios, Preguntas) · "Contratar" primario. Enlace activo: subrayado rojo 3 px (scroll-spy opcional).
- Foco: anillo navy 3 px. "Saltar al contenido" como primer foco.

## 1. Hero (`.section`, fondo blanco; ~640 px M / ~620 px D)
- M: eyebrow → h1 (≤ 9 palabras, 32 px) → lead 2 líneas → 2 botones apilados 100% (primario "Contratar ahora", secundario "Ver precios") → fila `.trust` (3 garantías) → ilustración debajo (aspect 4/3, max 280 px alto).
- D: grid 2 col (6/6), alineado al centro vertical. Izq. texto; der. ilustración/captura del panel con sombra-2 y sello flotante "VERI*FACTU" (`.seal`, esquina inf. izq.). CTA en línea.
- Arriba del pliegue M: h1 + lead + CTA primario visibles sin scroll.
- Imagen hero: SVG o WebP con `fetchpriority="high"`, sin lazy; es el candidato LCP (en realidad el LCP debería ser el h1 de texto).
- Estados: botón hover oscurece a #B80000; foco con doble anillo; pulsado baja 1 px.

## 2. Problema (`.section--surface`; ~520 M / 440 D)
- Eyebrow + h2 centrado/izq. + frase de contexto (obligación VERI*FACTU, sanciones, tiempo perdido).
- 3 tarjetas `.card` con icono tint (reloj, aviso, escudo): M apiladas, D 3 col. Cada una: h3 + 2 líneas.
- Cierre: frase puente a la solución. Sin CTA (evitar fricción prematura) o link-cta discreto "Mira cómo lo resolvemos".

## 3. Solución en 3 pasos (blanco; ~560 M / 420 D)
- h2 + `.rule`. 3 `.step`: círculo numerado navy (44 px, halo tint), h3 verbo ("Contrata", "Configura", "Factura"), 1–2 líneas.
- M: vertical con línea conectora vertical de 2 px `--c-line` a la izquierda de los números. D: 3 col con conector horizontal punteado entre círculos.
- CTA secundario centrado debajo ("Empezar ahora").

## 4. Cumplimiento VERI*FACTU (`.section--navy.on-navy`; ~560 M / 460 D)
- Única franja oscura: ancla de confianza.
- M: eyebrow (rojo claro), h2 blanco, lead, `.checks` de 4 puntos (QR, huella, registro inalterable, envío AEAT), botón secundario blanco. Debajo, diagrama SVG simplificado factura → huella+QR → AEAT.
- D: 2 col: texto + checks izq.; diagrama der. sobre tarjeta navy-soft con borde 1 px #fff/20%.
- Texto legal exacto (versión normativa) en `.small` y enlace a la fuente oficial AEAT. No afirmar "homologado/certificado" sin soporte.

## 5. Funcionalidades (surface; ~900 M / 560 D)
- h2 + lead. Grid de 6 tarjetas `.card` (icono 48 tint, h3, 1–2 líneas): M 1 col (compactas, icono a la izq. con texto a la der. si ≤ 2 líneas), ≥768 2 col, D 3 col × 2 filas.
- Sin hover decorativo fuerte: elevar a sombra-2 y borde navy 1 px (solo si la tarjeta es enlace).

## 6. Precios (`#precios`, blanco; ~1500 M / 700 D)
- h2 centrado + frase "Sin permanencia · IVA no incluido". Toggle mensual/anual opcional (`.toggle`, `aria-pressed`) solo si hay precio anual.
- `.pricing` 3 columnas D (central destacado: borde navy 2 px, sombra-2, elevado 12 px, flag "Más elegido"); M apilado con el destacado **primero**.
- Cada `.plan`: nombre (20) → "para quién" (14, 2 líneas) → precio (48) + "/mes + IVA" → nota → 5–7 `.checks` → botón al fondo (alinear botones: `margin-top:auto`). Destacado: primario rojo; resto: secundario navy.
- Los botones llevan el plan en la etiqueta y pasan `?plan=` al formulario/preselecciona el `<select>`.
- Debajo: tabla comparativa opcional (D: `<table>` con cabecera sticky y scope; M: desplegable `details` por plan). Módulos de pago (5 €/mes cada uno) como línea aparte "Amplía cuando quieras".
- Estados: hover en plan = sombra-2; foco en botón visible; los 3 planes mismo alto (grid stretch).

## 7. FAQ (`#faq`, surface; ~ 8 preguntas)
- Contenedor estrecho 736. h2 + `.faq` (`details/summary`, sin JS). Primera abierta por defecto; resto cerradas. Área de pulsado ≥ 52 px; chevron a la derecha; abierto = borde navy.
- Orden: 1 VERI*FACTU (qué es/si me afecta) · 2 certificado · 3 permanencia · 4 migrar datos · 5 soporte · 6 seguridad/RGPD · 7 facturación del servicio · 8 baja.
- JSON-LD `FAQPage` (SEO) con las mismas respuestas.

## 8. Contratación y CTA final (`#contratar`, blanco; ~1000 M / 760 D)
- Cabecera de sección: h2 "Empieza hoy" + 3 garantías (`.trust`).
- D: 2 col (5/7): izq. resumen del plan elegido (tarjeta tint, precio, qué incluye, actualiza al cambiar `<select>`), der. formulario. M: resumen compacto arriba, formulario debajo.
- Formulario (`.form`, 1 col siempre; campos ≥ 44 px alto): plan (select) · razón social · NIF/CIF · email · teléfono (opcional) · casilla privacidad+condiciones (obligatoria, enlaces) · botón primario `.btn--lg.btn--block` "Contratar". Honeypot `.hp`. Texto bajo el botón: qué pasa después (correo con enlace de acceso).
- Estados: etiqueta siempre visible (no placeholder-label); error en línea bajo el campo (`.error`, icono "!" + texto, `aria-invalid`, `aria-describedby`) y resumen `role="alert"` arriba que enfoca el primer error; envío `aria-busy` con botón deshabilitado y texto "Enviando…"; éxito `.alert--ok role="status"` que sustituye al formulario; error de servidor `.alert--err` con vía alternativa (email).
- Validación al salir del campo (blur) y al enviar; no bloquear por patrón estricto de teléfono.
- CTA final de refuerzo si la sección anterior es larga: banda surface con h2 corto y botón primario que ancla al formulario.

## 9. Pie legal (`.footer`, navy-900; ~520 M / 260 D)
- M: logo blanco, 1 línea de descripción, 3 bloques apilados (Producto, Legal, Contacto) en acordeón o lista; D: 4 col.
- Legal: Aviso legal, Privacidad, Cookies, Condiciones; datos del titular (razón social, NIF, domicilio, correo) exigidos por LSSI; nota "Facturizate es una marca de …". Enlaces con área ≥ 44 px.
- Banner de cookies: solo si hay cookies no técnicas; si no, ninguno (mejor CLS y confianza). Si lo hay: barra inferior con "Rechazar" y "Aceptar" del mismo peso visual.

## 10. Barra CTA fija en móvil (`.sticky-cta`)
Aparece al salir del hero, desaparece al entrar en `#contratar`; solo <768. Botón primario "Contratar · desde X €/mes". Altura 64 px + safe-area; añade `padding-bottom` al `body` para no tapar el pie. Sin animación de entrada bajo reduced-motion.
