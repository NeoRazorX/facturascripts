<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2018-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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

use FacturaScripts\Core\Model\Base\BusinessDocument;
use FacturaScripts\Core\Model\SecuenciaDocumento;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Dinamic\Model\SecuenciaDocumento as DinSecuenciaDocumento;

/**
 * Asigna el número y el código a los documentos de compra y de venta a partir de
 * la secuencia (SecuenciaDocumento) que corresponde a su empresa, serie,
 * ejercicio y tipo de documento, creándola con un patrón por defecto si aún no
 * existe. Cuando la secuencia tiene activado el uso de huecos, busca hacia atrás
 * los números libres para reutilizarlos, con el límite que marca GAP_LIMIT.
 * El código final se compone aplicando el patrón de la secuencia con CodePatterns.
 *
 * @author Carlos García Gómez      <carlos@facturascripts.com>
 * @author Juan José Prieto Dzul    <juanjoseprieto88@gmail.com>
 */
class BusinessDocumentCode
{
    const GAP_LIMIT = 1000;

    public static function getNewCode(SecuenciaDocumento &$sequence, BusinessDocument &$document): string
    {
        return CodePatterns::trans($sequence->patron, $document, ['long' => $sequence->longnumero]);
    }

    public static function getOtherExercises(SecuenciaDocumento $sequence): array
    {
        $other = [];

        // find other exercises from equivalent sequences
        $where = [
            Where::isNotNull('codejercicio'),
            Where::eq('codserie', $sequence->codserie),
            Where::notEq('idsecuencia', $sequence->idsecuencia),
            Where::eq('idempresa', $sequence->idempresa),
            Where::eq('tipodoc', $sequence->tipodoc)
        ];
        foreach ($sequence->all($where) as $item) {
            $other[] = $item->codejercicio;
        }

        return $other;
    }

    public static function getSequence(BusinessDocument $document): SecuenciaDocumento
    {
        $selectedSequence = new DinSecuenciaDocumento();
        $patron = static::getDefaultPattern($document);
        $long = $selectedSequence->longnumero;

        // find sequence for this document and serie
        $sequence = new DinSecuenciaDocumento();
        $where = [
            Where::eq('codserie', $document->codserie),
            Where::eq('idempresa', $document->idempresa),
            Where::eq('tipodoc', $document->modelClassName())
        ];
        foreach ($sequence->all($where) as $seq) {
            if (empty($seq->codejercicio)) {
                // sequence for all exercises
                $selectedSequence = $seq;
            } elseif ($seq->codejercicio == $document->codejercicio) {
                // sequence for this exercise
                return $seq;
            }

            // use old pattern for the new sequence
            $patron = $seq->patron;

            // replace year by {ANYO} if found
            if (preg_match('/20\\d{2}/', $patron)) {
                $patron = preg_replace('/20\\d{2}/', '{ANYO}', $patron);
            }

            $long = $seq->longnumero;
        }

        // sequence not found? Then create
        if (false === $selectedSequence->exists()) {
            $selectedSequence->codejercicio = $document->codejercicio;
            $selectedSequence->codserie = $document->codserie;
            $selectedSequence->idempresa = $document->idempresa;
            $selectedSequence->patron = $patron;
            $selectedSequence->longnumero = $long;
            $selectedSequence->tipodoc = $document->modelClassName();
            $selectedSequence->usarhuecos = ('FacturaCliente' === $document->modelClassName());
            $selectedSequence->save();
        }

        return $selectedSequence;
    }

    protected static function getDefaultPattern(BusinessDocument $document): string
    {
        switch ($document->modelClassName()) {
            case 'AlbaranCliente':
                return 'ALB{EJE}{SERIE}{0NUM}';

            case 'AlbaranProveedor':
                return 'ALBP{EJE}{SERIE}{0NUM}';

            case 'FacturaCliente':
                return 'F{EJE}{SERIE}{0NUM}';

            case 'FacturaProveedor':
                return 'FP{EJE}{SERIE}{0NUM}';

            case 'PedidoCliente':
                return 'PED{EJE}{SERIE}{0NUM}';

            case 'PedidoProveedor':
                return 'PEDP{EJE}{SERIE}{0NUM}';

            case 'PresupuestoCliente':
                return 'PRE{EJE}{SERIE}{0NUM}';

            case 'PresupuestoProveedor':
                return 'PREP{EJE}{SERIE}{0NUM}';
        }

        return substr(strtoupper($document->modelClassName()), 0, 3) . '{EJE}{SERIE}{0NUM}';
    }

    public static function setNewCode(BusinessDocument &$document, bool $newNumber = true): void
    {
        $sequence = static::getSequence($document);
        if ($newNumber) {
            $document->numero = static::getNewNumber($sequence, $document);
        }

        $document->codigo = static::getNewCode($sequence, $document);
    }

    public static function setNewNumber(BusinessDocument &$document): void
    {
        $sequence = static::getSequence($document);
        $document->numero = static::getNewNumber($sequence, $document);
    }

    protected static function getNewNumber(SecuenciaDocumento &$sequence, BusinessDocument &$document): string
    {
        $previous = static::getPrevious($sequence, $document);

        // find maximum number for this sequence data
        foreach ($previous as $lastDoc) {
            $lastNumber = (int)$lastDoc->numero;
            if ($lastNumber >= $sequence->numero || $sequence->usarhuecos) {
                $sequence->numero = $lastNumber + 1;
            }
            break;
        }

        // use gaps?
        if ($sequence->usarhuecos) {
            // we look for holes back
            $expectedNumber = $sequence->numero - 1;
            $preCodejercicio = $document->codejercicio;
            $preDate = $document->fecha;
            $preHour = $document->hora;
            foreach ($previous as $preDoc) {
                if (
                    $expectedNumber != $preDoc->numero &&
                    $expectedNumber >= $sequence->inicio &&
                    $document->codejercicio == $preCodejercicio
                ) {
                    // hole found
                    if (false === static::keepDate($sequence)) {
                        $document->fecha = $preDate;
                        $document->hora = $preHour;
                    }
                    $sequence->disablePatternTest(true);
                    $sequence->save();
                    $sequence->disablePatternTest(false);

                    return (string)$expectedNumber;
                }

                $expectedNumber--;
                $preCodejercicio = $preDoc->codejercicio;
                $preDate = $preDoc->fecha;
                $preHour = $preDoc->hora;
            }

            if (empty($previous)) {
                // no previous document, then use initial number
                $sequence->numero = $sequence->inicio;
            } elseif (
                $expectedNumber >= $sequence->inicio &&
                $expectedNumber >= $sequence->numero - self::GAP_LIMIT &&
                $document->codejercicio == $preCodejercicio
            ) {
                // the gap is in the first positions of the range
                if (false === static::keepDate($sequence)) {
                    $document->fecha = $preDate;
                    $document->hora = $preHour;
                }
                $sequence->disablePatternTest(true);
                $sequence->save();
                $sequence->disablePatternTest(false);

                return (string)$expectedNumber;
            }
        }

        $newNumber = $sequence->numero;

        // update sequence
        $sequence->numero++;
        $sequence->disablePatternTest(true);
        $sequence->save();
        $sequence->disablePatternTest(false);

        return (string)$newNumber;
    }

    protected static function getPrevious(SecuenciaDocumento $sequence, BusinessDocument $document): array
    {
        $where = [
            Where::eq('codserie', $sequence->codserie),
            Where::eq('idempresa', $sequence->idempresa)
        ];
        if ($sequence->codejercicio) {
            $where[] = Where::eq('codejercicio', $sequence->codejercicio);
        } else {
            $other = implode(',', static::getOtherExercises($sequence));
            if (!empty($other)) {
                $where[] = Where::notIn('codejercicio', $other);
            }
        }
        $db_type = Tools::config('db_type');
        $orderBy = strtolower($db_type) == 'postgresql' ?
            ['CAST(numero as integer)' => 'DESC'] :
            ['CAST(numero as unsigned)' => 'DESC'];
        return $document->all($where, $orderBy, 0, self::GAP_LIMIT);
    }

    /**
     * Indica si al rellenar un hueco debemos respetar la fecha del documento,
     * en lugar de asignarle la del documento anterior.
     */
    protected static function keepDate(SecuenciaDocumento $sequence): bool
    {
        return $sequence->mantenerfecha && $sequence->canKeepDate();
    }
}
