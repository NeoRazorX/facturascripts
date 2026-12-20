# Datos geográficos de Colombia

Los nombres y coordenadas proceden de la [DIVIPOLA del DANE](https://geoportal.dane.gov.co/descargas/divipola/DIVIPOLA_Municipios.xlsx)
de octubre de 2026. En `provincias.csv` figuran los 32 departamentos y Bogotá, D.C.
Las coordenadas corresponden a las capitales. Bogotá también es la sede de la
[Gobernación de Cundinamarca](https://www.cundinamarca.gov.co/atencion-y-servicio-a-la-ciudadania/canales-de-atencion/informacion-de-contacto/).

En `ciudades.csv`, el campo `codeid` contiene los cinco dígitos de la DIVIPOLA
para los 1.103 municipios, las 18 áreas no municipalizadas y la isla de San Andrés.
Se conservan además dos localidades sin código municipal propio, Ariguaní en
Cesar y [Payandé en Tolima](https://geoportal.dane.gov.co/descargas/divipola/DIVIPOLA_CentrosPoblados.xlsx).
El municipio de Ariguaní pertenece a Magdalena.

Los identificadores internos de las ciudades conservadas corresponden a su
posición en el CSV original, contando desde 1. Las altas empiezan en 813.
Al actualizar los datos, conserva los identificadores y evita reutilizar los
huecos para mantener las referencias de `codigos_postales.csv`.

## Códigos postales

Se contrastaron los [datos de Servicios Postales Nacionales 4-72](https://www.datos.gov.co/Ordenamiento-Territorial/C-digos-Postales-Nacionales/ixig-z8b5)
con su [cartografía postal](https://visor.codigopostal.gov.co/472/visor/Shapefile_Codigo_Postal.zip).
El código postal tiene seis dígitos. Los dos primeros identifican el departamento
en la DIVIPOLA. Los ceros iniciales forman parte de ambos códigos.

- Las zonas de la antigua área de Mapiripana se asignan a Barrancominas.
- El catálogo postal aún agrupa Nuevo Belén de Bajirá con Riosucio. Se asignaron
  277010 y 277017 a Nuevo Belén de Bajirá por la ubicación de su cabecera y
  su zona rural. Los centros poblados del DANE sitúan también parte del municipio
  en 277018 y 278057, que se comparten con Riosucio.
- Ariguaní y Payandé comparten código con las localidades de su zona postal.

La cartografía postal no permite corroborar las coordenadas del DANE para
San Felipe y La Guadalupe en Guainía, ni para Papunahua en Vaupés. En esos
casos se conservan las coordenadas del DANE y los códigos que 4-72 asigna
expresamente a cada área.
