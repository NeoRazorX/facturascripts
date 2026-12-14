# Facturizate (plugin de marca blanca)

## Protección de fecha de facturas de cliente
`Extension/Model/FacturaCliente.php` (hook `saveBefore`) rechaza guardar una factura de cliente con `fecha` posterior a hoy.
- Solo en alta o cuando **cambia** la fecha; una factura existente con fecha futura que no se toca sigue editable.
- Compara solo el día, en la zona horaria configurada en FS (Europe/Madrid por defecto), no UTC; hoy se permite a cualquier hora.
- Afecta a todo lo que pasa por `save()`: UI, API `/api/3` (devuelve error 4xx con el mensaje), agrupar albaranes, rectificativas, TelecoBridge e importaciones. No afecta a facturas de proveedor ni a otros documentos.
- Mensaje (clave `fecha-factura-futura`, es/en): «No se puede emitir una factura con fecha posterior a hoy (%fecha%). Corrige la fecha para no alterar la numeración y la secuencia de las facturas.»
- Sin configuración. Lógica en `Lib/FechaFutura.php`; tests: `Test/main/FechaFuturaTest.php` (unitarios) y `plugins-live`/`fecha-futura-live.sh` en las notas (en vivo).

## Plantilla de PDF de factura «moderna» (por tenant)
`Lib/Export/PDFExport.php` + `Lib/Pdf/FacturaModerna.php`. Solo **facturas de cliente**; el resto de documentos y listados no cambia.
- Activar (por tenant, desactivada por defecto): ajustes `facturalo.pdf_plantilla = moderna` y, opcional, `facturalo.pdf_color = #RRGGBB` (marca; por defecto `#173D38`). Se guardan con `Tools::settingsSet('facturalo', 'pdf_plantilla', 'moderna'); Tools::settingsSave();` (no hay pantalla todavía). Desactivar: vaciar el ajuste.
- Maqueta de flujo: cada bloque empieza donde acaba el anterior (alturas medidas, sin posiciones fijas); cabeceras de tabla repetidas en cada página; pie de marca y numeración en todas las páginas de la factura.
- VERI*FACTU: se conservan los pipes `qrTitle/qrImage/qrSubtitle` (Header y AfterLines) del núcleo; el QR va en la columna derecha bajo la banda de título y la cabecera le reserva el 23 % del ancho.
- Nombre de fichero (PdfFileNamer) y envío por correo: no se tocan (mismos hooks y mismo `getDoc()`).

**Correspondencia con la plantilla estándar (`Core/Lib/Export/PDFExport`)**

| Estándar | Moderna |
|---|---|
| Emisor (nombre, NIF, dirección, CP, ciudad, provincia, contacto, logo) | Cabecera: logo (ficha o formato) y emisor a la derecha |
| Título del formato / «Factura» + código | Banda de marca con título y N.º |
| Cliente, NIF/tipo id fiscal | «Facturar a» (nombre, NIF) |
| Dirección del documento (dirección, apdo., CP, ciudad, provincia, país) | Igual; si el documento no trae dirección, la de facturación de la ficha del cliente |
| Fecha, serie, número2 | Fecha, Vencimiento, Serie, Divisa, Número 2 |
| Original (rectificativa) | «Rectifica a» (código y fecha) y «Motivo» |
| Líneas: referencia-descripción, cantidad, precio, dto, dto2, neto, IVA, R.E., IRPF | Igual; dto, dto2, R.E. e IRPF solo si alguna línea los usa; respeta mostrar_precio/mostrar_cantidad |
| Desglose por impuesto (IVA, recargo, IRPF) | Filas de totales por tipo (IVA con base, recargo, retención) |
| Subtotal, dto global 1 y 2, neto, IVA, RE, IRPF, suplidos, total, divisa | Subtotal, descuento global, base, filas por tipo, suplidos, TOTAL con divisa |
| Recibos (nº, forma de pago/IBAN, importe, vencimiento, pagado) | Tabla «Vencimientos» con estado Pagado/Pendiente; la forma de pago/IBAN solo se repite junto a los totales si la factura no tiene recibos |
| Observaciones, excepciones de IVA, texto del formato | Observaciones y bloque de textos al final |
| Dirección de envío | Misma función del núcleo |
| QR/título/leyenda VERI*FACTU (pipes) | Mismos pipes; el QR reserva el 23 % derecho |
| Marca de «borrador» (factura editable) | La pinta el núcleo en `addBusinessDocPage` |

Diferencia conocida: el salto de página forzado por línea (`salto_pagina`) no se aplica.

- Prueba con datos sintéticos: `php -d extension=gd -d extension=mbstring Test/pdf-factura-moderna.php <ruta a rospdf/pdf-php/src> [carpeta de salida] (genera un PDF por escenario: 1 línea con retención, sin logo, 30 líneas con recibos, dos IVA con recargo y descuento, rectificativa sin dirección, con hueco para QR)`.
