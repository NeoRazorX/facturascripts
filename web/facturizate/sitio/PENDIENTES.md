# PENDIENTES antes de publicar (no subir este fichero al hosting)

## Bloqueos de publicación (quitar al publicar)
- [ ] Quitar `<meta name="robots" content="noindex,nofollow">` de las 5 páginas HTML (index, aviso-legal, privacidad, cookies, gracias; en gracias.html puede quedarse).
- [ ] `robots.txt`: cambiar `Disallow: /` por `Disallow:` y descomentar la línea `Sitemap:`.
- [ ] Imagen Open Graph: se usa `img/icon.png` (512x512). Preparar una de 1200x630 (PNG/WebP <= 80 KB) y cambiar `og:image`/`twitter:image` (y `twitter:card` a `summary_large_image`).

## Textos que NO se han afirmado (confirmar con el OWNER)
- [ ] **Cumplimiento VERI*FACTU**: texto actual «preparado para VERI*FACTU» / «facturación conforme al reglamento». Confirmar el texto exacto (declaración responsable del productor, modo VERI*FACTU activo, fecha) y verificar en BOE/AEAT. No se afirma «homologado/certificado», ni plazos, ni QR/huella/envío a la AEAT.
- [ ] Plazo vigente de obligatoriedad de VERI*FACTU (FAQ «¿Tengo que usarlo ya?» redirige a consulta).
- [ ] Permanencia (FAQ: «te lo confirmamos al tramitar»); no se dice «sin permanencia».
- [ ] Prueba gratuita (no se menciona; no se promete «30 días»).
- [ ] Ubicación de servidores / datos en la UE y exportación de datos (no se menciona).
- [ ] Plazo de respuesta a solicitudes (no se indica; el copy decía «[PENDIENTE: plazo]»).
- [ ] Lista exacta de la base incluida (clientes, productos, facturas, rectificativas, PDF, envío por correo; presupuestos en «Solución») y alcance de Trimestral.
- [ ] Usuarios por plan, límite de facturas y soporte prioritario (no se muestran).
- [ ] Importación de clientes desde Excel/otro programa (FAQ: «te ayudamos en el alta»).
- [ ] Prueba social: no hay; no se ha incluido ninguna cifra ni testimonio.
- [ ] Precios: Esencial 10, Profesional 15 (recomendado), Completo 25 €/mes sin IVA; anual 100/150/250 (2 meses gratis). Confirmados por el OWNER en esta tarea; validar también 3 módulos a elegir en Profesional y condiciones del pago anual.
- [ ] Vía «Cliente de la asesoría»: la nota bajo precios dice que el plan base va incluido; en el formulario no hay opción propia (el cliente de asesoría puede usar el mensaje). Decidir si se añade.
- [ ] Condiciones de contratación (precios, IVA, permanencia, baja, módulos): no hay página; la estrategia la prevé con revisión legal.

## Datos legales
- [ ] Datos registrales (Registro Mercantil, tomo, folio, hoja) en aviso-legal.html y privacidad.html.
- [ ] Privacidad: DPO (sí/no), titularidad del dominio info@telecoasesores.com, proveedores (hosting/correo) y transferencias fuera del EEE, plazo de conservación si no se contrata, fecha de última revisión. Revisión por asesoría legal.
- [ ] Cookies: la web no usa ninguna; si se añade analítica (métricas de 06-contratacion), hará falta banner con «Rechazar» y actualizar cookies.html y privacidad.html. Esta versión NO mide UTM ni eventos.

## Técnicos
- [ ] Probar en Hostinger que `mail()` entrega (From info@facturizate.com debe existir como buzón/dominio del hosting; revisar SPF/DKIM y carpeta de spam). Si falla, valorar SMTP autenticado.
- [ ] Comprobar que `_datos/` y `tests/` quedan bloqueados (el `.htaccess` lo hace en Apache/LiteSpeed). No se sube `tests/`.
- [ ] No se envía confirmación automática al visitante (06-contratacion la prevé); decidir si se añade.
- [ ] No se ha probado el renderizado en navegador real ni Lighthouse/axe.


## Actualización 04/12/2026 (decisiones del OWNER)
- [x] Prueba gratuita: SÍ, 15 días (en hero, precios, FAQ y formulario). Sin afirmar «sin tarjeta» ni condiciones: confirmar y publicar las condiciones de la prueba.
- [x] Datos registrales tomados de https://redtelecom.es/aviso-legal/: «Inscrita en el Registro Mercantil de Valencia, Folio Electrónico IRUS:1000425715356, Inscripción 1ª». Denominación oficial: RED TELECOM CONECTA, SLU.
- [x] Se quita el «no indexar» (meta robots y robots.txt) salvo en gracias.html; se activa el Sitemap.
- [ ] Revisar con asesoría jurídica: plazo de conservación de solicitudes no formalizadas (propuesta: 12 meses), proveedores y transferencias en privacidad.html, y texto de cumplimiento VERI*FACTU (declaración responsable).
- [ ] Permanencia: sigue sin afirmarse.
