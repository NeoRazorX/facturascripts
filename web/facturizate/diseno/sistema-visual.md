# Facturizate · sistema visual de la web comercial

Principio: la web debe sentirse la misma marca que el panel (`facturalo.css`): azul marino = estructura y confianza, blanco = aire, rojo = acción. Sobrio, fiscal, claro; sin decoración que compita con el precio y el CTA.

## 1. Paleta (tokens en `tokens.css`)

| Token | Hex | Uso |
|---|---|---|
| `--c-navy` | #152D56 | titulares, estructura, bordes de énfasis, fondos oscuros |
| `--c-navy-900` | #0F2242 | pie de página |
| `--c-navy-soft` | #273C64 | hover/gradientes sutiles sobre navy |
| `--c-action` / `-hover` / `-active` | #D60000 / #B80000 / #990000 | **CTA principal y enlaces de acción**, eyebrow |
| `--c-red` | #FF0000 | **solo gráfico**: check, filete de 4 px, punto de "más elegido", borde de cabecera |
| `--c-ink` | #1C1C1C | texto base |
| `--c-muted` | #4D5666 | texto secundario |
| `--c-surface` | #F0F3F8 | franjas alternas (igual que el panel) |
| `--c-tint` | #E8EEF7 | fondos de icono, chips, hero-art |
| `--c-line` | #DFE2E7 | separadores decorativos |
| `--c-field-border` | #7A8498 | borde de campos (no usar `--c-line`: 1,3:1) |
| `--c-on-navy-muted` | #C9D3E6 | texto secundario sobre navy |
| `--c-red-on-navy` | #FF8A8A | texto rojo sobre navy |
| `--c-ok` / `--c-err` (+ `-bg`) | #17663A / #B00020 | estados |

### Contraste (WCAG 2.2, calculado con la fórmula de luminancia relativa)

| Par | Ratio | Veredicto |
|---|---|---|
| ink / blanco | 17,04 | AAA |
| ink / surface | 15,32 | AAA |
| navy / blanco | 13,62 | AAA |
| navy / surface | 12,25 | AAA |
| navy / tint | 11,68 | AAA |
| muted / blanco | 7,40 | AAA |
| muted / surface | 6,65 | AA |
| muted / tint | 6,34 | AA |
| blanco / action #D60000 | 5,44 | AA (texto normal) |
| blanco / action-hover | 6,91 | AA |
| action / blanco (enlace) | 5,44 | AA |
| action / surface | 4,89 | AA |
| action / #FFF4F4 | 5,05 | AA |
| **blanco / #FF0000** | **4,00** | **NO apto para texto** (solo ≥3:1 gráfico/texto ≥24 px negrita) |
| **#FF0000 / navy** | **3,41** | solo gráfico (check, filete); nunca texto |
| #FF8A8A / navy | 6,00 | AA (texto rojo sobre navy) |
| blanco / navy | 13,62 | AAA |
| #C9D3E6 / navy | 9,04 | AAA |
| #C9D3E6 / navy-900 | 10,50 | AAA |
| #7A8498 / blanco (borde campo) | 3,76 | AA no textual (≥3:1) |
| ok #17663A / blanco; / #E6F4EA | 7,00; 6,17 | AAA / AA |
| err #B00020 / blanco; / #FDECEE | 7,33; 6,42 | AAA / AA |
| line #DFE2E7 / blanco | 1,30 | solo decorativo, nunca único indicador |

## 2. Uso del rojo
- **Rojo = acción y acento, nunca fondo de sección.** Máximo un CTA primario rojo visible por pantalla (el resto, secundario navy contorneado).
- Texto blanco sobre rojo siempre con `#D60000`, jamás `#FF0000`.
- `#FF0000` puro solo en: check de listas, filete de 3 rem × 4 px bajo el h2, punto de "Más elegido", línea de 4 px bajo la cabecera, check del logo.
- Los enlaces del cuerpo son navy subrayado; pasan a rojo en hover (el subrayado mantiene la señal sin depender del color).
- Errores usan `--c-err` (#B00020) con icono "!" y texto; el rojo de marca no significa error.

## 3. Tipografía
Alexandria (variable, 100–900, autoalojada, `font-display:swap`; solo dos woff2 ≈ 58 KB). Fallback `Segoe UI, system-ui, Roboto, Arial`. Precargar solo `alexandria-latin-wght` (la ext se carga por `unicode-range` si hace falta).

| Rol | Móvil | Escritorio | Peso | Interlínea |
|---|---|---|---|---|
| h1 | 32 | 56 | 800 | 1,15 |
| h2 | 28 | 40 | 700 | 1,25 |
| h3 | 22 | 28 | 600 | 1,25 |
| h4/lead | 20 | 20 | 600/400 | 1,25/1,6 |
| cuerpo | 16 | 18 | 400 | 1,6 |
| nota/etiqueta | 14 | 14 | 400-600 | 1,5 |
| precio | 36 | 48 | 800 | 1 |

Fluida con `clamp()` (ya en tokens). Medida máxima de párrafo: 65–70 caracteres (`max-width:40rem` en lead). `text-wrap:balance` en titulares. Alexandria es ancha: no usar versalitas largas; el eyebrow (uppercase 14 px, tracking .08em) ≤ 3 palabras.

## 4. Espaciado, rejilla, forma
- Base 4 px: 4, 8, 12, 16, 24, 32, 48, 64, 96.
- Padding vertical de sección: `clamp(48px, …, 96px)`; entre h2 y contenido 32 px móvil / 48 px escritorio.
- Contenedor 1152 px (+gutter 16 móvil / 24 ≥768); estrecho 736 px (FAQ, formulario, texto).
- Grid: 1 col móvil; 2 col ≥768 (hero, cumplimiento); 3 col ≥768 (pasos, funciones; en tablet 2+1 si el texto es largo); precios 3 col ≥992 (en 768–991 se apilan para que el precio respire).
- Radios: 6 chips, 8 botones/campos, 16 tarjetas/planes, píldora para toggle y badge.
- Sombras: `--shadow-1` reposo, `--shadow-2` plan destacado, `--shadow-3` modales/menú. Sombra tintada de navy, nunca negra pura.
- Breakpoints: 480 (móvil ancho), **768** (tablet), **992** (cabecera con nav, precios 3 col), **1280** (escritorio de diseño). Mobile-first, `min-width`.

## 5. Iconografía y gráficos
- SVG propio, sprite inline `<symbol>` (sin librería de iconos, sin emoji). Rejilla 24×24, trazo 2 px, extremos y uniones redondeados, `currentColor`, `fill:none`.
- Iconos en caja de 48×48 con fondo `--c-tint` y trazo navy. El rojo no se usa en iconos de funcionalidad, solo en el check y el sello VERI*FACTU.
- Motivo de marca: documento blanco con esquina doblada y check rojo (el isotipo). Reutilizar como ilustración del hero (documento grande con check y trazos de líneas) en SVG ≤ 3 KB; sin fotos de stock. Alternativa de hero: captura real del panel (WebP ≤ 60 KB, 2x máx. 1200 px) con marco redondeado y sombra-2.
- El logo horizontal existe como PNG; para la web usar SVG (reconstruido en `componentes.html`) con `width/height` explícitos para evitar CLS. Favicon: `icon.png`/`apple-icon` ya existentes.
- Diagramas (3 pasos, flujo VERI*FACTU): SVG inline navy/tint con un solo toque de rojo.

## 6. Movimiento
Sutil y funcional: 150–200 ms en hover/foco, transición del acordeón, `translateY(1px)` al pulsar. Sin parallax ni carruseles automáticos. Todo se anula con `prefers-reduced-motion`.

## 7. Modo oscuro
No en v1: audiencia pyme que consulta en horario laboral, una landing de conversión gana consistencia con una sola paleta y el rojo de marca pierde contraste útil sobre fondos oscuros. Los tokens están centralizados, por lo que añadirlo después es redefinir `--c-*` en `@media (prefers-color-scheme: dark)`. La sección navy de la página (cumplimiento) ya aporta contraste visual.
