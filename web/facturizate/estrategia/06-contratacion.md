# 06 · Flujo de contratación (fase 1: por correo)

## Flujo
Visitante elige plan → formulario en /contratar → envío → correo a info@telecoasesores.com + confirmación al visitante → una persona contacta, valida datos y da de alta → el cliente sube su certificado y factura.

## Campos
Nombre · Empresa · NIF/CIF · Correo · Teléfono · Plan (Esencial / Profesional / Completo / Cliente de la asesoría) · Módulos (7 casillas) · Mensaje · Aceptación de privacidad (obligatoria). Validar NIF/CIF y correo; antispam accesible (honeypot).

## Correo interno
**Asunto:** `[Facturizate] Nueva solicitud — {plan} — {empresa}`
```
Nueva solicitud de alta en Facturizate
Fecha: {fecha}
Nombre: {nombre}
Empresa: {empresa}
NIF/CIF: {nif}
Correo: {correo}
Teléfono: {telefono}
Plan: {plan}
Módulos: {modulos}
Mensaje: {mensaje}
Privacidad aceptada: sí ({fecha_hora})
Origen: {utm_source}/{utm_campaign}
```
Responder a: el correo del visitante.

## Confirmación al visitante
**Asunto:** Hemos recibido tu solicitud en Facturizate
```
Hola {nombre},
Hemos recibido tu solicitud de alta ({plan}). Te contactaremos en [PENDIENTE: plazo] días laborables para confirmar los datos y dejarte la cuenta lista. No se te cobrará nada hasta que lo confirmes.
Si tienes prisa, escríbenos a info@telecoasesores.com.
Responsable del tratamiento: RED TELECOM CONECTA, S.L. Usaremos tus datos solo para gestionar tu solicitud. Más información en la política de privacidad.
Un saludo,
Equipo Facturizate
```
En pantalla: «¡Recibido! Te escribimos en breve.»

## Métricas
| Métrica | Cómo |
|---|---|
| Visita → clic en «Contratar» | Evento por posición del CTA |
| Clic en plan | Evento por plan |
| Inicio y envío de formulario | Tasa de envío y abandono por campo |
| Solicitud → alta confirmada | Registro manual |
| Tiempo de respuesta y de alta | Fechas en el registro |
| Origen | UTM |
| Plan y módulos elegidos | Ajuste de precios |

Analítica con consentimiento de cookies (RGPD/LSSI); sin consentimiento, solo métricas agregadas sin cookies.

## Mejora futura
Pasarela de pago y alta automática cuando haya volumen.
