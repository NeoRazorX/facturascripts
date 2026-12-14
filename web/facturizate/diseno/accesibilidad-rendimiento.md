# Facturizate · lista de comprobación de accesibilidad y rendimiento

Objetivo: WCAG 2.2 AA, Lighthouse ≥ 95 en móvil, LCP < 2,0 s en 4G simulada (< 2,5 s es el umbral "bueno").

## Accesibilidad
- [ ] Idioma `<html lang="es">`; un solo `<h1>`; jerarquía h2 → h3 sin saltos; landmarks `header`, `nav`, `main`, `footer`.
- [ ] Enlace "Saltar al contenido" primero en el tab order (`.skip`).
- [ ] Foco visible en todo elemento interactivo: anillo navy 3 px + 2 px blanco (en `.on-navy`, blanco). Nunca `outline:none` sin sustituto. Foco no tapado por la cabecera sticky (`scroll-padding-top` ya en tokens).
- [ ] Contraste: texto ≥ 4,5:1, texto grande y componentes UI ≥ 3:1 (tabla en `sistema-visual.md`). CTA = blanco sobre #D60000 (5,44:1); `#FF0000` nunca para texto.
- [ ] El color no es el único indicador: errores con icono + texto, enlaces subrayados, estado del plan con flag textual.
- [ ] Tamaño táctil ≥ 44×44 px (botones, campos, resumen de FAQ, enlaces del pie, toggle); separación ≥ 8 px entre objetivos.
- [ ] Formularios: `<label for>` visible, `autocomplete` correcto (`organization`, `email`, `tel`), `required` + aviso textual, errores con `aria-invalid` + `aria-describedby`, resumen `role="alert"`, foco al primer error, éxito con `role="status"`. Sin CAPTCHA visual (honeypot + límite de tasa en servidor).
- [ ] FAQ con `details/summary` nativo (teclado y lector gratis); no ocultar contenido con `display:none` si debe leerse.
- [ ] Botones de plan con nombre accesible único (`aria-label="Elegir plan Pyme"`).
- [ ] Iconos decorativos `aria-hidden="true"`; informativos con `role="img"` + `aria-label`. Logo con nombre "Facturizate".
- [ ] Imágenes con `alt` útil o `alt=""` si decorativas; ilustraciones SVG con `<title>` o aria-label.
- [ ] `prefers-reduced-motion` respetado (ya en tokens); sin autoplay, sin carruseles, sin contenido que parpadee.
- [ ] Zoom 200 % y texto 400 % reflow sin scroll horizontal a 320 px; `viewport` sin `maximum-scale`.
- [ ] `forced-colors` revisado (Windows alto contraste): bordes visibles en botones, tarjetas y campos.
- [ ] Tabla comparativa (si existe) con `<caption>`, `<th scope>`; en móvil alternativa sin scroll horizontal forzado.
- [ ] Probado con teclado completo, NVDA/VoiceOver en hero, precios y formulario; axe y Lighthouse a 0 errores críticos.

## Rendimiento
- [ ] **Peso total sin imágenes < 300 KB** transferidos (comprimido): HTML ≤ 40 KB, CSS ≤ 30 KB (crítico inline ≤ 14 KB), JS ≤ 30 KB (idealmente < 10 KB: menú/estado del formulario/toggle), fuentes ≈ 58 KB (2 woff2).
- [ ] Sin frameworks ni librerías de iconos/animación; sin jQuery/Bootstrap en la web pública.
- [ ] Fuentes autoalojadas, `font-display:swap`, `preload` solo de `alexandria-latin-wght.woff2` con `crossorigin`. Nada de Google Fonts (RGPD).
- [ ] Imágenes: AVIF/WebP, `width`/`height` explícitos, `loading="lazy"` salvo la del hero, `srcset` 1x/2x, ≤ 60 KB cada una; preferir SVG.
- [ ] **LCP**: el elemento LCP del hero es texto (h1) o una imagen con `fetchpriority="high"` sin lazy; CSS crítico inline; sin cadenas de `@import`; servidor con Brotli, HTTP/2-3 y `Cache-Control: immutable` para assets con hash.
- [ ] **CLS < 0,05**: dimensiones reservadas en logo, hero e imágenes; fuente de respaldo con métricas ajustadas (`size-adjust`) o `font-display:optional` si se detecta salto; la barra fija móvil no desplaza contenido.
- [ ] **INP < 200 ms**: JS mínimo, sin listeners pesados; scroll-spy con IntersectionObserver.
- [ ] Scripts de terceros: ninguno al cargar (analítica solo tras consentimiento y con `defer`; preferir analítica sin cookies).
- [ ] `content-visibility:auto` + `contain-intrinsic-size` en secciones bajo el pliegue (funciones, FAQ, pie) si el DOM crece.
- [ ] Cabeceras de seguridad (CSP sin `unsafe-inline` si es posible, `nosniff`, `Referrer-Policy`), HTTPS con HSTS.
- [ ] Medir con WebPageTest/Lighthouse en Moto G Power + 4G lento; criterio de aceptación: LCP < 2,0 s, CLS < 0,05, TBT < 150 ms.

## SEO y metadatos mínimos (afecta al diseño de contenido)
`<title>` ≤ 60 car., meta description ≤ 155, Open Graph 1200×630 (SVG→PNG ≤ 80 KB), JSON-LD `Organization`, `Product/Offer` y `FAQPage`; `theme-color` #152D56.
