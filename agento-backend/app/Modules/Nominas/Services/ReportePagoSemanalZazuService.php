<?php

namespace App\Modules\Nominas\Services;

use App\Models\User;
use App\Modules\Nominas\Models\PagoSemanalLote;
use App\Modules\Nominas\Models\PagoSemanalLoteDetalle;
use Barryvdh\DomPDF\Facade\Pdf;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Reporte de sustento de un lote de pagos semanales de Zazu (Excel y PDF).
 * Solo lee el lote ya calculado: nunca recalcula montos ni cambia estados.
 */
class ReportePagoSemanalZazuService
{
    private const CABECERAS = ['DNI', 'Colaborador (Agento)', 'Nombre en Zazu', 'Días', 'Entregados', 'Por días', 'Bonos',
        'Adicional', 'Descuento', 'Bruto', 'Ret. 4ta', 'Neto', 'Banco', 'Cuenta / CCI', 'Estado', 'Observación'];

    /** @return array<string, mixed> */
    public function datos(PagoSemanalLote $lote): array
    {
        $lote->load(['empresa:id,nombre_comercial,razon_social', 'detalles.colaborador.banco']);
        $usuarios = User::whereIn('id', array_filter([$lote->aprobado_por, $lote->pagado_por]))->pluck('name', 'id');

        $filas = $lote->detalles->map(function (PagoSemanalLoteDetalle $d): array {
            $c = $d->colaborador;
            $aprobado = in_array($d->estado, [PagoSemanalLote::APROBADO, PagoSemanalLote::PAGADO], true);
            $cuenta = $aprobado ? ($d->numero_cuenta_snapshot ?: $d->cci_snapshot) : ($c?->numero_cuenta ?: $c?->cci);

            return [
                'dni' => $d->numero_documento,
                'colaborador' => $c ? trim("{$c->apellido_paterno} {$c->apellido_materno} {$c->nombres}") : 'No encontrado en Agento',
                'nombre_zazu' => $d->nombre_origen.($d->alias_origen ? " ({$d->alias_origen})" : ''),
                'dias' => "{$d->dias_trabajados}/{$d->dias_base}",
                'entregados' => (int) $d->pedidos_entregados,
                'monto_dias' => (float) $d->monto_dias,
                'monto_bonos' => (float) $d->monto_bonos,
                'adicional' => (float) $d->adicional,
                'descuento' => (float) $d->descuento,
                'bruto' => (float) $d->monto_bruto,
                'retencion' => (float) $d->retencion_4ta,
                'neto' => (float) $d->monto_neto,
                'banco' => $c?->banco?->nombre ?? '—',
                'cuenta' => $cuenta ?: '—',
                'estado' => $d->estado,
                'observacion' => trim(($d->observacion ?? '').' '.($d->aviso ?? '')),
                'incluido' => in_array($d->estado, [PagoSemanalLote::APROBADO, PagoSemanalLote::PAGADO], true),
            ];
        })->values();

        $pagables = $filas->where('estado', '!=', PagoSemanalLote::OBSERVADO);

        return [
            'empresa' => $lote->empresa?->nombre_comercial ?? $lote->empresa?->razon_social,
            'referencia' => $lote->referencia,
            'semana' => $lote->semana_inicio->format('d/m/Y').' – '.$lote->semana_fin->format('d/m/Y'),
            'semana_iso' => $lote->semanaIso(),
            'estado' => $lote->estado,
            'enviado_por' => $lote->enviado_por,
            'recibido' => $lote->recibido_at?->format('d/m/Y H:i'),
            'aprobado' => $lote->aprobado_at ? $lote->aprobado_at->format('d/m/Y H:i').' · '.($usuarios[$lote->aprobado_por] ?? '—') : null,
            'pagado' => $lote->pagado_at ? $lote->pagado_at->format('d/m/Y H:i').' · '.($usuarios[$lote->pagado_por] ?? '—') : null,
            'referencia_pago' => $lote->referencia_pago,
            'generado' => now()->format('d/m/Y H:i'),
            'filas' => $filas->all(),
            'totales' => [
                'motorizados' => $filas->count(),
                'observados' => $filas->where('estado', PagoSemanalLote::OBSERVADO)->count(),
                'bruto' => round($filas->sum('bruto'), 2),
                'retencion' => round($filas->sum('retencion'), 2),
                'neto' => round($filas->sum('neto'), 2),
                'neto_a_pagar' => round($pagables->sum('neto'), 2),
                'validos' => $pagables->count(),
            ],
        ];
    }

    public function nombreArchivo(PagoSemanalLote $lote, string $extension): string
    {
        return 'REPORTE_PAGO_SEMANAL_'.strtoupper(preg_replace('/[^A-Za-z0-9]+/', '_', $lote->empresa?->nombre_comercial ?? 'ZAZU')).'_'.$lote->semanaIso().'.'.$extension;
    }

    public function excel(PagoSemanalLote $lote): string
    {
        $d = $this->datos($lote);
        $libro = new Spreadsheet();
        $hoja = $libro->getActiveSheet()->setTitle('Pagos semanales');

        $hoja->setCellValue('A1', "Pago semanal de motorizados — {$d['empresa']}");
        $hoja->setCellValue('A2', "Semana {$d['semana']} ({$d['semana_iso']}) · Estado: {$d['estado']}");
        $hoja->setCellValue('A3', 'Enviado por '.($d['enviado_por'] ?: '—').' · Recibido '.($d['recibido'] ?: '—'));
        $hoja->setCellValue('A4', 'Aprobado: '.($d['aprobado'] ?: '—').' · Pagado: '.($d['pagado'] ?: '—').($d['referencia_pago'] ? " · Ref. {$d['referencia_pago']}" : ''));
        $hoja->getStyle('A1')->getFont()->setBold(true)->setSize(14);

        $hoja->fromArray(self::CABECERAS, null, 'A6');
        $fila = 7;
        foreach ($d['filas'] as $f) {
            $hoja->setCellValueExplicit("A{$fila}", $f['dni'], DataType::TYPE_STRING);
            $hoja->fromArray([$f['colaborador'], $f['nombre_zazu'], $f['dias'], $f['entregados'], $f['monto_dias'], $f['monto_bonos'],
                $f['adicional'], $f['descuento'], $f['bruto'], $f['retencion'], $f['neto'], $f['banco']], null, "B{$fila}");
            $hoja->setCellValueExplicit("N{$fila}", (string) $f['cuenta'], DataType::TYPE_STRING);
            $hoja->setCellValue("O{$fila}", $f['estado']);
            $hoja->setCellValue("P{$fila}", $f['observacion']);
            $fila++;
        }
        $t = $d['totales'];
        $hoja->setCellValue("A{$fila}", 'TOTAL');
        foreach (['F' => 'monto_dias', 'G' => 'monto_bonos', 'H' => 'adicional', 'I' => 'descuento', 'J' => 'bruto', 'K' => 'retencion', 'L' => 'neto'] as $col => $campo) {
            $hoja->setCellValue("{$col}{$fila}", round(array_sum(array_column($d['filas'], $campo)), 2));
        }
        $hoja->getStyle("A{$fila}:P{$fila}")->getFont()->setBold(true);
        $hoja->setCellValue('A'.($fila + 2), "Neto a pagar en el TXT ({$t['validos']} motorizados, sin observados): ".number_format($t['neto_a_pagar'], 2, '.', ','));
        $hoja->getStyle('A'.($fila + 2))->getFont()->setBold(true);

        $hoja->getStyle('A6:P6')->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
        $hoja->getStyle('A6:P6')->getFill()->setFillType('solid')->getStartColor()->setARGB('FF014693');
        $hoja->getStyle("F7:L{$fila}")->getNumberFormat()->setFormatCode('#,##0.00');
        $hoja->getStyle("D7:E{$fila}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $hoja->freezePane('A7');
        foreach (['A' => 12, 'B' => 34, 'C' => 30, 'D' => 8, 'E' => 11, 'F' => 11, 'G' => 11, 'H' => 11, 'I' => 11, 'J' => 12, 'K' => 10, 'L' => 12, 'M' => 14, 'N' => 24, 'O' => 12, 'P' => 60] as $col => $ancho) {
            $hoja->getColumnDimension($col)->setWidth($ancho);
        }

        $flujo = fopen('php://temp', 'w+');
        (new Xlsx($libro))->save($flujo);
        rewind($flujo);
        $contenido = stream_get_contents($flujo);
        fclose($flujo);

        return $contenido;
    }

    public function pdf(PagoSemanalLote $lote): string
    {
        return Pdf::loadView('nominas.pagos-semanales-reporte', $this->datos($lote))
            ->setPaper('a4', 'landscape')->setOption('isFontSubsettingEnabled', true)->output();
    }
}
