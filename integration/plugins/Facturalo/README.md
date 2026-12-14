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
- Datos: empresa (nombre, NIF, dirección, email, teléfono, web, logo de la ficha de empresa o del formato de documento), cliente, fechas (factura y vencimiento = primer recibo), líneas, base, IVA/recargo por tipo, retenciones IRPF, total, forma de pago/IBAN (`getBankData`, respeta «imprimir»), notas, texto del formato y excepciones de IVA.
- VERI*FACTU: se conservan los pipes `qrTitle/qrImage/qrSubtitle` (Header y AfterLines) del núcleo; el QR va en la columna derecha bajo la banda de título y la cabecera le reserva el 23 % del ancho.
- Nombre de fichero (PdfFileNamer) y envío por correo: no se tocan (mismos hooks y mismo `getDoc()`).
- Prueba con datos sintéticos: `php -d extension=gd -d extension=mbstring Test/pdf-factura-moderna.php <ruta a rospdf/pdf-php/src> [salida.pdf]`.
