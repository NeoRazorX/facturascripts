# Datos geográficos de la República Dominicana

`provincias.csv` incluye las 31 provincias y el Distrito Nacional. Las coordenadas
corresponden a sus cabeceras. El identificador interno `idprovincia` puede diferir
del código de dos dígitos de `codisoprov`.

En `ciudades.csv`, los 158 municipios tienen un `codeid` de cuatro dígitos
que combina los códigos de provincia y municipio. Las demás localidades y
barrios conservan ese campo vacío. Los identificadores `idciudad` proceden
del orden original de importación, empezando en 1. Los registros nuevos usan
valores a partir de 770. Al actualizar la lista, conserva los identificadores
y evita reutilizar los huecos para que las referencias postales sigan siendo válidas.

`codigos_postales.csv` incluye un código de referencia por municipio y
asociaciones adicionales de sectores y localidades. Un mismo código puede
dar servicio a varias localidades. Para una dirección concreta conviene
consultar el [buscador de INPOSDOM](https://inposdom.gob.do/codigo-postal/).

## Fuentes

- [GeoDOM](https://geodom.adatar.do/sf/) para los límites, nombres y códigos territoriales.
- [GeoNames](https://www.geonames.org/) para la clasificación de lugares y coordenadas,
  con datos adaptados bajo [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/).
- [Atlas Municipal](https://fedomu.org.do/codigos-postales/) para las cabeceras y los
  códigos de referencia, incluidos los municipios que comparten zona postal.
- [INPOSDOM](https://inposdom.gob.do/codigo-postal/) para los códigos postales y la
  ubicación de los sectores. Se han agrupado los sectores por municipio cuando
  la ubicación y el código permitían identificarlo.
