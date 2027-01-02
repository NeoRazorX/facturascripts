<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2013-2025 Carlos Garcia Gomez <carlos@facturascripts.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Lesser General Public License for more details.
 *
 * You should have received a copy of the GNU Lesser General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

namespace FacturaScripts\Core\Lib;

use FacturaScripts\Core\Tools;

/**
 * Class to apply patterns.
 *
 * @author Jose Antonio Cuello <yopli2000@gmail.com>
 * @author Carlos García Gómez <carlos@facturascripts.com>
 */
class CodePatterns
{
    /**
     * Patrones registrados por los plugins: clave => función que devuelve el valor.
     *
     * @var callable[]
     */
    protected static $patterns = [];

    /**
     * Registra un patrón adicional. Se debe llamar desde el init() del plugin.
     * La función recibe ($model, $options) y solo se ejecuta si el patrón aparece en el texto.
     * El modelo puede ser de cualquier clase, así que la función debe comprobarlo.
     * Los patrones del core no se pueden reemplazar. Si la clave ya está registrada, se usa la última.
     * Ejemplo: CodePatterns::addPattern('{CLIENTE}', fn($model, $options) => $model->nombrecliente ?? '');
     *
     * @param string $key clave del patrón, con las llaves incluidas
     * @param callable $resolver
     *
     * @return void
     */
    public static function addPattern(string $key, callable $resolver): void
    {
        self::$patterns[$key] = $resolver;
    }

    /**
     * Transform a text according to patterns and indicated format.
     * The options parameter can contain the name of the field to use for each pattern.
     * If not reported, field names will be used by default.
     * eg: ['date' => 'creationdate']
     *
     * @param string $text
     * @param object $model
     * @param array $options
     *
     * @return string
     */
    public static function trans(string $text, &$model, array $options = []): string
    {
        // columnas
        $colFecha = $options['fecha'] ?? 'fecha';
        $colHora = $options['hora'] ?? 'hora';
        $colNumero = $options['numero'] ?? 'numero';
        $colSerie = $options['serie'] ?? 'codserie';
        $colEjercicio = $options['ejercicio'] ?? 'codejercicio';

        // valores
        $ejercicio = $model->{$colEjercicio} ?? '';
        $fecha = $model->{$colFecha} ?? Tools::date();
        $hora = $model->{$colHora} ?? Tools::hour();
        $long = $options['long'] ?? 0;
        $numero = $model->{$colNumero} ?? 0;
        $serie = $model->{$colSerie} ?? '';

        // El separador | sirve para aplicar filtros. Usaremos solamente la primera parte para transformar
        $parts = explode('|', $text);

        // patrones del core
        $values = [
            '{FECHA}' => Tools::date($fecha),
            '{HORA}' => Tools::hour($hora),
            '{FECHAHORA}' => Tools::dateTime($fecha . ' ' . $hora),
            '{ANYO}' => date('Y', strtotime($fecha)),
            '{ANYO2}' => date('y', strtotime($fecha)),
            '{DIA}' => date('d', strtotime($fecha)),
            '{EJE}' => $ejercicio,
            '{EJE2}' => substr($ejercicio, -2),
            '{MES}' => date('m', strtotime($fecha)),
            '{NUM}' => $numero,
            '{SERIE}' => $serie,
            '{0NUM}' => str_pad($numero, $long, '0', STR_PAD_LEFT),
            '{0SERIE}' => str_pad($serie, 2, '0', STR_PAD_LEFT),
            '{NOMBREMES}' => Tools::trans(strtolower(date('F', strtotime($fecha))))
        ];

        // añadimos los patrones de los plugins que aparecen en el texto, sin reemplazar los del core
        foreach (self::$patterns as $key => $resolver) {
            if (false === isset($values[$key]) && str_contains($parts[0], $key)) {
                $values[$key] = (string)$resolver($model, $options);
            }
        }

        // transformación
        $result = strtr($parts[0], $values);

        // si hay filtros, los aplicamos ahora
        return count($parts) > 1 ? static::format($result, $parts[1]) : $result;
    }

    /**
     * Transform the text to the indicated format:
     *  - All to Uppercase
     *  - All to Lowercase
     *  - Uppercase only the First Word
     *  - Uppercase the first letter of each word
     *
     * @param string $text
     * @param string $option
     *
     * @return string
     */
    private static function format(string $text, string $option): string
    {
        switch ($option) {
            case 'M':
                return strtoupper($text);

            case 'm':
                return strtolower($text);

            case 'P':
                return ucfirst($text);

            case 'T':
                return ucwords($text);
        }

        return $text;
    }
}
