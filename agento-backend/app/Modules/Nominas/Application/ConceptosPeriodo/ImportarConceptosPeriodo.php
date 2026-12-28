<?php

namespace App\Modules\Nominas\Application\ConceptosPeriodo;

use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Nominas\Domain\Plame\ConceptosPlame;
use App\Modules\Nominas\Models\CicloRemunerativo;
use App\Modules\Nominas\Models\ColaboradorConceptoPeriodo;
use App\Modules\Nominas\Models\ConceptoDefinicionPlame;
use App\Modules\Nominas\Models\ConceptoRemuneracion;
use App\Modules\Nominas\Services\BoletaService;
use App\Modules\Nominas\Services\CicloRemunerativoService;
use App\Modules\Personas\Models\Colaborador;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Carga masiva de bonos, comisiones, descuentos y reintegros de un ciclo
 * desde Excel. Dos pasos: validar (no guarda nada y devuelve cada fila con
 * su error) y aplicar (todo o nada). Cada fila se registra con las mismas
 * reglas que el registro manual (CicloRemunerativoService::registrarConcepto):
 * período editable, código PLAME obligatorio para bonificaciones y bonos,
 * y reintegros solo de conceptos remunerativos de meses anteriores.
 */
class ImportarConceptosPeriodo
{
    public const ENCABEZADOS = ['DNI', 'Colaborador', 'Concepto (código)', 'Código PLAME (solo bonos)', 'Mes de origen AAAA-MM (solo reintegros)', 'Monto', 'Motivo'];

    public const IMPORTABLES = ['COMISION', 'BONIFICACION', 'BONO_NO_REMUNERATIVO', 'ADELANTO_SUELDO', 'DESCUENTO_ERROR_OPERATIVO', 'DESCUENTO_COMPRA_MERCADERIA',
        'SUELDO_BASICO', 'ASIGNACION_FAMILIAR', 'HE_25', 'HE_35', 'HE_100'];

    public function __construct(
        private readonly BoletaService $boletas,
        private readonly CicloRemunerativoService $ciclos,
    ) {}

    /** Plantilla .xlsx con los colaboradores del ciclo y una hoja de códigos. */
    public function plantilla(Empresa $empresa, CicloRemunerativo $ciclo): string
    {
        $libro = new Spreadsheet;
        $hoja = $libro->getActiveSheet();
        $hoja->setTitle('Conceptos');
        $hoja->fromArray(self::ENCABEZADOS, null, 'A1');
        $hoja->getStyle('A1:G1')->getFont()->setBold(true);
        $hoja->getStyle('A1:G1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E8EEF9');
        $fila = 2;
        foreach ($this->elegibles($empresa, $ciclo) as $c) {
            $hoja->setCellValueExplicit("A{$fila}", (string) $c->numero_documento, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $hoja->setCellValue("B{$fila}", trim($c->nombres.' '.$c->apellidos));
            $fila++;
        }
        foreach (range('A', 'G') as $col) {
            $hoja->getColumnDimension($col)->setAutoSize(true);
        }

        $codigos = $libro->createSheet();
        $codigos->setTitle('Códigos');
        $codigos->fromArray(['Concepto (código)', 'Nombre', 'Tipo', 'Códigos PLAME válidos'], null, 'A1');
        $codigos->getStyle('A1:D1')->getFont()->setBold(true);
        $r = 2;
        $definiciones = ConceptoDefinicionPlame::where('activo', true)->get()->groupBy('concepto_remuneracion_id');
        foreach (ConceptoRemuneracion::whereIn('codigo', self::IMPORTABLES)->where('activo', true)->orderBy('tipo')->get() as $concepto) {
            $plame = in_array($concepto->codigo, ConceptosPlame::CON_DEFINICION, true)
                ? ($definiciones->get($concepto->id)?->map(fn ($d) => "{$d->codigo_plame} {$d->nombre}")->join(' | ') ?: 'Configura una definición PLAME primero')
                : ($concepto->codigo_plame ?: '—');
            $tipo = $concepto->tipo === 'egreso' ? 'Descuento' : (in_array($concepto->codigo, ['SUELDO_BASICO', 'ASIGNACION_FAMILIAR', 'HE_25', 'HE_35', 'HE_100'], true) ? 'Solo como reintegro' : 'Ingreso');
            $codigos->fromArray([$concepto->codigo, $concepto->nombre, $tipo, $plame], null, "A{$r}");
            $r++;
        }
        foreach (range('A', 'D') as $col) {
            $codigos->getColumnDimension($col)->setAutoSize(true);
        }

        $ruta = tempnam(sys_get_temp_dir(), 'conceptos_').'.xlsx';
        (new Xlsx($libro))->save($ruta);

        return $ruta;
    }

    /**
     * @return array{filas: array<int, array<string, mixed>>, validas: int, con_error: int, total_ingresos: float, total_descuentos: float}
     */
    public function validar(Empresa $empresa, CicloRemunerativo $ciclo, string $ruta): array
    {
        $hoja = IOFactory::load($ruta)->getSheet(0);
        $elegibles = $this->elegibles($empresa, $ciclo)->keyBy(fn (Colaborador $c) => ltrim((string) $c->numero_documento, ' '));
        $conceptos = ConceptoRemuneracion::whereIn('codigo', self::IMPORTABLES)->where('activo', true)->get()->keyBy('codigo');
        $definiciones = ConceptoDefinicionPlame::where('activo', true)->get();

        $filas = [];
        foreach ($hoja->toArray(null, true, false, false) as $i => $celdas) {
            if ($i === 0) {
                continue;
            }
            [$dni, $nombre, $codigo, $plame, $origen, $monto, $motivo] = array_pad(array_map(fn ($v) => is_string($v) ? trim($v) : $v, $celdas), 7, null);
            if (blank($codigo) && blank($monto)) {
                continue; // fila de la plantilla sin usar
            }
            $errores = [];
            $colaborador = $elegibles->get(trim((string) $dni));
            if (! $colaborador) {
                $errores[] = 'DNI no está en la planilla de este ciclo';
            }
            $codigo = strtoupper((string) $codigo);
            $concepto = $conceptos->get($codigo);
            if (! $concepto) {
                $errores[] = 'Concepto no válido (ver hoja Códigos)';
            }
            $origen = $origen instanceof \DateTimeInterface ? $origen->format('Y-m') : (blank($origen) ? null : (string) $origen);
            if ($origen !== null && ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $origen)) {
                $errores[] = 'Mes de origen con formato AAAA-MM';
                $origen = null;
            }
            if ($concepto && in_array($codigo, ['SUELDO_BASICO', 'ASIGNACION_FAMILIAR', 'HE_25', 'HE_35', 'HE_100'], true) && ! $origen) {
                $errores[] = 'Este concepto solo se paga como reintegro: indica el mes de origen';
            }
            if ($origen && $concepto && ! in_array($codigo, ColaboradorConceptoPeriodo::REINTEGRABLES, true)) {
                $errores[] = 'Este concepto no se paga como reintegro';
            }
            if ($origen && $origen >= $ciclo->fecha_inicio->format('Y-m')) {
                $errores[] = 'El mes de origen debe ser anterior al ciclo';
            }
            $definicionId = null;
            $esHonorarios = $colaborador?->esHonorarios() ?? false;
            if ($concepto && in_array($codigo, ConceptosPlame::CON_DEFINICION, true) && ! $esHonorarios) {
                $definicion = $definiciones->first(fn ($d) => $d->concepto_remuneracion_id === $concepto->id && ltrim((string) $d->codigo_plame, '0') === ltrim((string) $plame, '0') && filled($plame));
                if (! $definicion) {
                    $errores[] = 'Falta el código PLAME del bono (ver hoja Códigos)';
                }
                $definicionId = $definicion?->id;
            }
            if ($esHonorarios && $origen) {
                $errores[] = 'Los reintegros son para trabajadores en planilla';
            }
            if ($esHonorarios && $concepto && $concepto->tipo === 'ingreso' && ! in_array($codigo, ['COMISION', 'BONIFICACION', 'BONO_NO_REMUNERATIVO'], true)) {
                $errores[] = 'A un locador solo se le registran comisiones, bonos o descuentos';
            }
            $valor = is_numeric($monto) ? round((float) $monto, 2) : null;
            if ($valor === null || $valor <= 0) {
                $errores[] = 'Monto debe ser mayor a 0';
            }

            $filas[] = [
                'fila' => $i + 1,
                'dni' => (string) $dni,
                'colaborador' => $colaborador ? trim($colaborador->nombres.' '.$colaborador->apellidos) : (string) $nombre,
                'colaborador_id' => $colaborador?->id,
                'codigo' => $codigo,
                'concepto' => $concepto?->nombre,
                'concepto_id' => $concepto?->id,
                'tipo' => $concepto?->tipo,
                'concepto_definicion_id' => $definicionId,
                'periodo_origen' => $origen,
                'monto' => $valor,
                'motivo' => blank($motivo) ? null : mb_substr((string) $motivo, 0, 255),
                'errores' => $errores,
            ];
        }

        $validas = collect($filas)->where('errores', []);

        return [
            'filas' => $filas,
            'validas' => $validas->count(),
            'con_error' => count($filas) - $validas->count(),
            'total_ingresos' => round($validas->where('tipo', 'ingreso')->sum('monto'), 2),
            'total_descuentos' => round($validas->where('tipo', 'egreso')->sum('monto'), 2),
        ];
    }

    /** Registra todas las filas o ninguna. */
    public function aplicar(Empresa $empresa, CicloRemunerativo $ciclo, string $ruta, int $usuarioId): array
    {
        $resultado = $this->validar($empresa, $ciclo, $ruta);
        if ($resultado['con_error'] > 0 || $resultado['validas'] === 0) {
            throw ValidationException::withMessages(['archivo' => $resultado['validas'] === 0
                ? 'El archivo no tiene filas con concepto y monto.'
                : "Hay {$resultado['con_error']} fila(s) con error. Corrígelas y vuelve a cargar el archivo."]);
        }
        $colaboradores = Colaborador::whereIn('id', collect($resultado['filas'])->pluck('colaborador_id'))->get()->keyBy('id');

        DB::transaction(function () use ($empresa, $ciclo, $resultado, $colaboradores, $usuarioId) {
            foreach ($resultado['filas'] as $fila) {
                $this->ciclos->registrarConcepto($empresa, $ciclo, $colaboradores[$fila['colaborador_id']], [
                    'concepto_id' => $fila['concepto_id'],
                    'concepto_definicion_id' => $fila['concepto_definicion_id'],
                    'monto' => $fila['monto'],
                    'motivo' => $fila['motivo'] ?? 'Carga masiva desde Excel',
                    'periodo_origen' => $fila['periodo_origen'],
                ], $usuarioId);
            }
        });

        return $resultado;
    }

    private function elegibles(Empresa $empresa, CicloRemunerativo $ciclo)
    {
        return $this->boletas->colaboradoresElegibles($empresa, $ciclo->fecha_inicio->toDateString(), $ciclo->fecha_fin->toDateString())
            ->sortBy('apellidos')->values();
    }
}
