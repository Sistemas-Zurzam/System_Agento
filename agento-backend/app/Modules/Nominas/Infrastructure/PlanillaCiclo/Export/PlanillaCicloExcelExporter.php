<?php

namespace App\Modules\Nominas\Infrastructure\PlanillaCiclo\Export;

use App\Modules\Nominas\Models\Boleta;
use App\Modules\Nominas\Models\CicloRemunerativo;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * "Excel de la planilla" del menú Exportar (Figma sección 20): una fila por
 * colaborador y una columna por concepto, agrupadas en Ingresos, Descuentos
 * y Aportes del empleador, con el estado de cada boleta. A diferencia del
 * "Excel planilla pagada" sirve desde que el ciclo está calculado, así que
 * el título dice si es borrador (hay boletas sin aprobar).
 */
final class PlanillaCicloExcelExporter
{
    private const GRUPOS = [
        'ingreso' => ['Ingresos', 'E8F5E9'],
        'egreso' => ['Descuentos', 'FDECEA'],
        'aportacion' => ['Aportes del empleador', 'E8F0FB'],
    ];

    private const ESTADOS = [
        'calculada' => 'Calculada', 'aprobada' => 'Aprobada', 'pagada' => 'Pagada',
        'observada' => 'Observada', 'anulada' => 'Anulada',
    ];

    /**
     * @param  Collection<int, Boleta>  $boletas  con conceptos.concepto y colaborador cargados
     * @param  array<int, string>  $areas  nombre de área por id
     */
    public static function generar(CicloRemunerativo $ciclo, Collection $boletas, array $areas = []): string
    {
        $libro = new Spreadsheet;
        $hoja = $libro->getActiveSheet();
        $hoja->setTitle('Planilla');

        // Columnas de conceptos: por tipo y en el orden del código.
        $conceptos = [];
        foreach ($boletas as $boleta) {
            foreach ($boleta->conceptos as $linea) {
                $codigo = $linea->concepto?->codigo ?? 'SIN_CODIGO';
                $conceptos[$linea->tipo][$codigo] ??= $linea->concepto?->nombre ?? $codigo;
            }
        }
        foreach ($conceptos as &$lista) {
            asort($lista);
        }
        unset($lista);

        $borrador = $boletas->contains(fn ($b) => ! in_array($b->estado, ['aprobada', 'pagada'], true));
        $hoja->setCellValue('A1', $ciclo->empresa->nombre_comercial.' · '.$ciclo->nombre.($borrador ? ' · BORRADOR (hay boletas sin aprobar)' : ''));
        $hoja->setCellValue('A2', sprintf('Del %s al %s · %d boletas', $ciclo->fecha_inicio->format('d/m/Y'), $ciclo->fecha_fin->format('d/m/Y'), $boletas->count()));
        $hoja->getStyle('A1')->getFont()->setBold(true)->setSize(13);

        $fijas = ['DNI', 'Colaborador', 'Área', 'Cargo', 'Estado', 'Días'];
        $col = count($fijas) + 1;
        $mapa = [];
        $filaGrupo = 4;
        $filaTitulo = 5;
        foreach ($fijas as $i => $titulo) {
            $hoja->setCellValue(Coordinate::stringFromColumnIndex($i + 1).$filaTitulo, $titulo);
        }
        foreach (self::GRUPOS as $tipo => [$nombreGrupo, $color]) {
            $desde = $col;
            foreach ($conceptos[$tipo] ?? [] as $codigo => $nombre) {
                $hoja->setCellValue(Coordinate::stringFromColumnIndex($col).$filaTitulo, $nombre);
                $mapa[$tipo][$codigo] = $col++;
            }
            $hoja->setCellValue(Coordinate::stringFromColumnIndex($col).$filaTitulo, 'Total '.mb_strtolower($nombreGrupo));
            $mapa[$tipo]['__total'] = $col++;
            $rango = Coordinate::stringFromColumnIndex($desde).$filaGrupo.':'.Coordinate::stringFromColumnIndex($col - 1).$filaGrupo;
            $hoja->mergeCells($rango);
            $hoja->setCellValue(Coordinate::stringFromColumnIndex($desde).$filaGrupo, $nombreGrupo);
            $hoja->getStyle($rango)->applyFromArray([
                'font' => ['bold' => true],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF'.$color]],
            ]);
        }
        $colNeto = $col;
        $hoja->setCellValue(Coordinate::stringFromColumnIndex($colNeto).$filaTitulo, 'Neto a pagar');
        $ultimaCol = Coordinate::stringFromColumnIndex($colNeto);

        $fila = $filaTitulo + 1;
        foreach ($boletas as $boleta) {
            $c = $boleta->colaborador;
            $hoja->setCellValueExplicit("A{$fila}", (string) $c?->numero_documento, DataType::TYPE_STRING);
            $hoja->setCellValue("B{$fila}", trim(($c?->apellidos ?? '').', '.($c?->nombres ?? ''), ', '));
            $hoja->setCellValue("C{$fila}", $areas[$c?->area_id] ?? '');
            $hoja->setCellValue("D{$fila}", $c?->cargo ?? '');
            $hoja->setCellValue("E{$fila}", self::ESTADOS[$boleta->estado] ?? $boleta->estado);
            $hoja->setCellValue("F{$fila}", (float) $boleta->dias_pagados);
            foreach ($boleta->conceptos as $linea) {
                $codigo = $linea->concepto?->codigo ?? 'SIN_CODIGO';
                $columna = $mapa[$linea->tipo][$codigo] ?? null;
                if ($columna) {
                    $celda = Coordinate::stringFromColumnIndex($columna).$fila;
                    $hoja->setCellValue($celda, round((float) $hoja->getCell($celda)->getValue() + (float) $linea->monto, 2));
                }
            }
            $hoja->setCellValue(Coordinate::stringFromColumnIndex($mapa['ingreso']['__total']).$fila, round((float) $boleta->total_ingresos, 2));
            $hoja->setCellValue(Coordinate::stringFromColumnIndex($mapa['egreso']['__total']).$fila, round((float) $boleta->total_egresos, 2));
            $hoja->setCellValue(Coordinate::stringFromColumnIndex($mapa['aportacion']['__total']).$fila, round((float) $boleta->total_aportaciones, 2));
            $hoja->setCellValue(Coordinate::stringFromColumnIndex($colNeto).$fila, round((float) $boleta->neto_a_pagar, 2));
            $fila++;
        }

        // Fila de totales.
        $ultimaDato = $fila - 1;
        $hoja->setCellValue("A{$fila}", 'Totales');
        for ($i = count($fijas) + 1; $i <= $colNeto; $i++) {
            $letra = Coordinate::stringFromColumnIndex($i);
            $hoja->setCellValue("{$letra}{$fila}", $ultimaDato > $filaTitulo ? "=SUM({$letra}".($filaTitulo + 1).":{$letra}{$ultimaDato})" : 0);
        }
        $hoja->getStyle("A{$fila}:{$ultimaCol}{$fila}")->getFont()->setBold(true);

        $hoja->getStyle("A{$filaTitulo}:{$ultimaCol}{$filaTitulo}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF0B4F94']],
            'alignment' => ['wrapText' => true],
        ]);
        $primeraMonto = Coordinate::stringFromColumnIndex(count($fijas) + 1);
        $hoja->getStyle("{$primeraMonto}".($filaTitulo + 1).":{$ultimaCol}{$fila}")->getNumberFormat()->setFormatCode('#,##0.00');
        $hoja->freezePane('C'.($filaTitulo + 1));
        $hoja->setAutoFilter("A{$filaTitulo}:{$ultimaCol}{$ultimaDato}");
        foreach (['A' => 12, 'B' => 34, 'C' => 18, 'D' => 22, 'E' => 12, 'F' => 7] as $letra => $ancho) {
            $hoja->getColumnDimension($letra)->setWidth($ancho);
        }
        for ($i = count($fijas) + 1; $i <= $colNeto; $i++) {
            $hoja->getColumnDimension(Coordinate::stringFromColumnIndex($i))->setWidth(14);
        }
        $hoja->getRowDimension($filaTitulo)->setRowHeight(32);

        $flujo = fopen('php://temp', 'w+b');
        // Mismo ajuste de precision que PlanillaPagadaExcelExporter (evita
        // que Excel "repare" el archivo por ruido de punto flotante).
        $precisionOriginal = ini_get('precision');
        ini_set('precision', 10);
        try {
            (new Xlsx($libro))->save($flujo);
        } finally {
            ini_set('precision', $precisionOriginal);
        }
        rewind($flujo);
        $contenido = stream_get_contents($flujo);
        fclose($flujo);
        $libro->disconnectWorksheets();

        return $contenido === false ? '' : $contenido;
    }
}
