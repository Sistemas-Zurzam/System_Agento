<?php

namespace App\Modules\Nominas\Application\PagoMasivo;

use App\Models\User;
use App\Modules\Configuracion\Models\Banco;
use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Configuracion\Models\EmpresaCuentaBancaria;
use App\Modules\Configuracion\Support\EmpresaContext;
use App\Modules\Nominas\Application\BbvaNetCash\BbvaNetCashValidator;
use App\Modules\Nominas\Application\TelecreditoBcp\TelecreditoBcpValidator;
use App\Modules\Nominas\Domain\BbvaNetCash\BbvaNetCashExportException;
use App\Modules\Nominas\Domain\TelecreditoBcp\TelecreditoBcpExportException;
use App\Modules\Nominas\Infrastructure\BbvaNetCash\Export\BbvaNetCashTxtExporter;
use App\Modules\Nominas\Infrastructure\TelecreditoBcp\Export\TelecreditoBcpTxtExporter;
use App\Modules\Nominas\Models\Boleta;
use App\Modules\Nominas\Models\BoletaDatosPago;
use App\Modules\Nominas\Models\CicloRemunerativo;
use App\Modules\Nominas\Models\LotePago;
use App\Modules\Nominas\Models\LotePagoArchivo;
use App\Modules\Nominas\Models\LotePagoItem;
use App\Modules\Nominas\Models\RetencionJudicial;
use App\Modules\Nominas\Services\BoletaService;
use App\Modules\Nominas\Services\CicloRemunerativoService;
use App\Modules\Personas\Models\Colaborador;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Pago masivo de planilla: junta en un solo lote las boletas aprobadas de una
 * o varias empresas (y de varios ciclos), genera los archivos de abono de cada
 * banco y, cuando el banco confirma, las marca como pagadas con su constancia.
 *
 * - Nunca recalcula nómina ni mueve dinero: solo arma archivos con el snapshot
 *   bancario de cada boleta y registra lo que el banco informó.
 * - Reutiliza los exportadores existentes (Telecrédito BCP y BBVA Net Cash) y
 *   sus validadores, así el formato es el mismo que ya acepta cada banco.
 * - Otros bancos (Interbank, Scotiabank...) no tienen formato confirmado en el
 *   sistema: se entrega un Excel con los abonos para cargarlo a mano.
 * - La retención judicial se abona al beneficiario como una línea más del
 *   archivo de planilla, con sus propios datos bancarios.
 * - Una boleta no puede estar en dos lotes activos a la vez. Si el banco la
 *   rechaza, queda aprobada y puede ir en un lote nuevo.
 */
class PagoMasivoService
{
    private const LOCACION = 'Locacion de Servicios';

    public function __construct(
        private readonly TelecreditoBcpValidator $validadorBcp,
        private readonly BbvaNetCashValidator $validadorBbva,
        private readonly BoletaService $boletas,
        private readonly CicloRemunerativoService $ciclos,
    ) {}

    /** Lo que se puede pagar hoy, por empresa. */
    public function preparar(User $usuario): array
    {
        $empresas = Empresa::whereIn('id', $usuario->empresaIdsAutorizadas())->orderBy('nombre_comercial')->get();
        $resultado = [];

        foreach ($empresas as $empresa) {
            $datos = EmpresaContext::como($empresa->id, fn () => $this->prepararEmpresa($empresa));
            if ($datos['boletas'] !== [] || $datos['retenciones_por_reintentar'] !== []) {
                $resultado[] = $datos;
            }
        }

        return $resultado;
    }

    private function prepararEmpresa(Empresa $empresa): array
    {
        $ciclos = CicloRemunerativo::where('empresa_id', $empresa->id)->where('estado', 'cerrado')->orderBy('fecha_inicio')->get();
        $enLote = $this->boletasEnLoteActivo();

        $boletas = Boleta::whereIn('ciclo_id', $ciclos->pluck('id'))
            ->where('es_version_vigente', true)
            ->where('estado', 'aprobada')
            ->where('neto_a_pagar', '>', 0)
            ->whereNotIn('id', $enLote)
            ->with(['colaborador', 'datosPago.banco'])
            ->orderBy('ciclo_id')->orderBy('colaborador_id')
            ->get();

        $ciclosPorId = $ciclos->keyBy('id');

        return [
            'empresa' => ['id' => $empresa->id, 'nombre' => $empresa->nombre_comercial],
            'cuentas' => $this->cuentasCargo($empresa),
            'ciclos' => $ciclos->whereIn('id', $boletas->pluck('ciclo_id')->unique())->map(fn ($c) => [
                'id' => $c->id, 'nombre' => $c->nombre, 'fecha_pago' => $c->fecha_pago?->toDateString(),
            ])->values()->all(),
            'boletas' => $boletas->map(fn (Boleta $b) => [
                'id' => $b->id,
                'ciclo_id' => $b->ciclo_id,
                'colaborador_id' => $b->colaborador_id,
                'colaborador' => $this->nombre($b->colaborador),
                'documento' => $b->colaborador?->numero_documento,
                'tipo_planilla' => $b->regimen_laboral_snapshot === self::LOCACION ? 'honorarios' : 'planilla',
                'neto' => (float) $b->neto_a_pagar,
                'banco' => $b->datosPago?->banco?->nombre,
                'banco_codigo' => $b->datosPago?->banco?->codigo,
                'cuenta' => $this->enmascarar($b->datosPago?->numero_cuenta_snapshot ?: $b->datosPago?->cci_snapshot),
                'datos_bancarios_completos' => (bool) ($b->datosPago?->banco_id && ($b->datosPago->numero_cuenta_snapshot || $b->datosPago->cci_snapshot)),
                'retenciones' => array_map(fn ($r) => [
                    'retencion_id' => $r['retencion']->id,
                    'beneficiario' => $r['retencion']->beneficiario,
                    'monto' => $r['monto'],
                    'banco' => $r['retencion']->banco?->nombre,
                    'listo_para_abono' => $this->retencionTieneCuenta($r['retencion']),
                ], $this->retencionesDeBoleta($b, $ciclosPorId[$b->ciclo_id])),
            ])->values()->all(),
            'retenciones_por_reintentar' => $this->retencionesPorReintentar($empresa)->map(fn (LotePagoItem $i) => [
                'item_id' => $i->id,
                'boleta_id' => $i->boleta_id,
                'beneficiario' => $i->beneficiario_nombre,
                'monto' => (float) $i->monto,
                'motivo_rechazo' => $i->motivo_rechazo,
            ])->values()->all(),
        ];
    }

    /**
     * Crea el lote y sus archivos. Todo o nada: si algún abono tiene un
     * problema bloqueante no se guarda nada y se devuelven los hallazgos.
     *
     * @return array{lote: ?LotePago, hallazgos: list<array<string, mixed>>}
     */
    public function crear(User $usuario, array $datos): array
    {
        $fecha = Carbon::parse($datos['fecha_proceso']);
        $hallazgos = [];
        $planes = [];
        $enLote = $this->boletasEnLoteActivo();

        foreach ($datos['empresas'] as $pedido) {
            $empresa = Empresa::findOrFail($pedido['empresa_id']);
            abort_unless($usuario->tieneAccesoA($empresa), 403, "No tienes acceso a la empresa {$empresa->nombre_comercial}.");

            $plan = EmpresaContext::como($empresa->id, fn () => $this->planificarEmpresa($empresa, $pedido, $fecha, $enLote));
            $hallazgos = [...$hallazgos, ...$plan['hallazgos']];
            $planes[] = $plan;
        }

        if (collect($planes)->sum(fn ($p) => count($p['archivos'])) === 0) {
            $hallazgos[] = $this->hallazgo('LOTE_SIN_ABONOS', null, null, 'No hay abonos para pagar en la selección.', 'Selecciona al menos una boleta aprobada.');
        }

        if ($hallazgos !== []) {
            return ['lote' => null, 'hallazgos' => $hallazgos];
        }

        $lote = DB::transaction(function () use ($usuario, $datos, $fecha, $planes) {
            $lote = LotePago::create([
                'nombre' => $datos['nombre'],
                'fecha_proceso' => $fecha->toDateString(),
                'estado' => LotePago::GENERADO,
                'creado_por' => $usuario->id,
            ]);

            $total = 0.0;
            $abonos = 0;
            foreach ($planes as $plan) {
                foreach ($plan['archivos'] as $archivo) {
                    $registro = LotePagoArchivo::create([
                        'lote_pago_id' => $lote->id,
                        'empresa_id' => $plan['empresa']->id,
                        'cuenta_cargo_id' => $plan['cuenta']->id,
                        'formato' => $archivo['formato'],
                        'tipo_planilla' => $archivo['tipo_planilla'],
                        'nombre_archivo' => $this->nombreArchivo($archivo['formato'], $plan['empresa'], $archivo['tipo_planilla'], $lote->id),
                        'contenido_base64' => base64_encode($archivo['contenido']),
                        'abonos' => count($archivo['items']),
                        'monto' => $archivo['monto'],
                    ]);
                    foreach ($archivo['items'] as $item) {
                        LotePagoItem::create([...$item, 'lote_pago_id' => $lote->id, 'lote_pago_archivo_id' => $registro->id, 'estado' => LotePagoItem::PENDIENTE]);
                    }
                    $total += $archivo['monto'];
                    $abonos += count($archivo['items']);
                }
            }
            $lote->update(['total_abonos' => $abonos, 'monto_total' => round($total, 2)]);

            return $lote;
        });

        return ['lote' => $lote->fresh(), 'hallazgos' => []];
    }

    /** @param list<int> $enLote */
    private function planificarEmpresa(Empresa $empresa, array $pedido, Carbon $fecha, array $enLote): array
    {
        $cuenta = EmpresaCuentaBancaria::where('empresa_id', $empresa->id)->with('banco')->find($pedido['cuenta_cargo_id']);
        $hallazgos = [];
        if (! $cuenta || ! $cuenta->activo || $cuenta->uso !== 'haberes') {
            return ['empresa' => $empresa, 'cuenta' => $cuenta, 'archivos' => [], 'hallazgos' => [
                $this->hallazgo('LOTE_CUENTA_CARGO_INVALIDA', $empresa, null, 'La cuenta de cargo no existe, está inactiva o no es de pago de haberes.', 'Elige una cuenta de haberes activa de la empresa.'),
            ]];
        }

        $ids = array_values(array_unique($pedido['boleta_ids'] ?? []));
        $boletas = Boleta::where('empresa_id', $empresa->id)->whereIn('id', $ids)
            ->with(['colaborador', 'datosPago.banco', 'ciclo'])->get();
        if ($boletas->count() !== count($ids)) {
            abort(404, "Una o más boletas no pertenecen a {$empresa->nombre_comercial}.");
        }

        foreach ($boletas as $boleta) {
            $motivo = match (true) {
                ! $boleta->es_version_vigente => 'no es la versión vigente',
                $boleta->estado !== 'aprobada' => "está {$boleta->estado}, solo se pagan boletas aprobadas",
                $boleta->ciclo?->estado !== 'cerrado' => 'su ciclo no está cerrado',
                (float) $boleta->neto_a_pagar <= 0 => 'no tiene neto a pagar',
                in_array($boleta->id, $enLote, true) => 'ya está en otro lote de pago sin confirmar o pagado',
                default => null,
            };
            if ($motivo) {
                $hallazgos[] = $this->hallazgo('LOTE_BOLETA_NO_PAGABLE', $empresa, $boleta->colaborador, "La boleta {$motivo}.", 'Quítala del lote.');
            }
        }

        $formato = match ($cuenta->banco?->codigo) {
            'bcp' => LotePagoArchivo::TELECREDITO_BCP,
            'bbva' => LotePagoArchivo::BBVA_NETCASH,
            default => LotePagoArchivo::EXCEL_OTROS_BANCOS,
        };

        $archivos = [];
        $grupos = $boletas->groupBy(fn (Boleta $b) => $b->regimen_laboral_snapshot === self::LOCACION ? 'honorarios' : 'planilla');
        $reintentos = LotePagoItem::whereIn('id', $pedido['retencion_item_ids'] ?? [])->where('empresa_id', $empresa->id)->get();
        if ($reintentos->count() !== count($pedido['retencion_item_ids'] ?? [])) {
            abort(404, 'Una o más retenciones a reintentar no pertenecen a la empresa.');
        }
        if ($reintentos->isNotEmpty() && ! $grupos->has('planilla')) {
            $grupos['planilla'] = collect();
        }

        foreach ($grupos as $tipo => $grupo) {
            $subtipo = $this->subtipo($formato, $tipo);
            if ($formato !== LotePagoArchivo::EXCEL_OTROS_BANCOS && $grupo->isNotEmpty()) {
                $hallazgos = [...$hallazgos, ...$this->validarConBanco($formato, $empresa, $cuenta, $fecha, $subtipo, $grupo)];
            }

            $lineas = $grupo->values();
            $items = $grupo->map(fn (Boleta $b) => $this->itemHaber($b))->values()->all();

            if ($tipo === 'planilla' && ($pedido['incluir_retenciones'] ?? true)) {
                foreach ($grupo as $boleta) {
                    foreach ($this->retencionesDeBoleta($boleta, $boleta->ciclo) as $r) {
                        $this->agregarRetencion($r['retencion'], $r['monto'], $boleta, $cuenta, $empresa, $lineas, $items, $hallazgos);
                    }
                }
            }
            if ($tipo === 'planilla') {
                foreach ($reintentos as $previo) {
                    $retencion = RetencionJudicial::with('banco')->find($previo->retencion_judicial_id);
                    $boleta = Boleta::with(['colaborador', 'ciclo'])->find($previo->boleta_id);
                    if (! $retencion || ! $boleta || $previo->estado !== LotePagoItem::RECHAZADO) {
                        $hallazgos[] = $this->hallazgo('LOTE_REINTENTO_INVALIDO', $empresa, null, 'La retención a reintentar ya no está rechazada.', 'Actualiza la pantalla.');

                        continue;
                    }
                    $this->agregarRetencion($retencion, (float) $previo->monto, $boleta, $cuenta, $empresa, $lineas, $items, $hallazgos);
                }
            }

            if ($items === []) {
                continue;
            }

            $monto = round(array_sum(array_column($items, 'monto')), 2);
            $contenido = null;
            if (! collect($hallazgos)->contains(fn ($h) => $h['empresa_id'] === $empresa->id)) {
                try {
                    $contenido = $this->generarContenido($formato, $cuenta, $fecha, $subtipo, $lineas, $items);
                } catch (TelecreditoBcpExportException|BbvaNetCashExportException $e) {
                    $hallazgos[] = $this->hallazgo('LOTE_ERROR_ARCHIVO', $empresa, null, $e->getMessage(), 'Revisa los datos bancarios indicados.');
                }
            }

            $archivos[] = ['formato' => $formato, 'tipo_planilla' => $tipo, 'contenido' => $contenido, 'items' => $items, 'monto' => $monto];
        }

        return ['empresa' => $empresa, 'cuenta' => $cuenta, 'archivos' => $archivos, 'hallazgos' => $hallazgos];
    }

    private function agregarRetencion(RetencionJudicial $retencion, float $monto, Boleta $boleta, EmpresaCuentaBancaria $cuenta, Empresa $empresa, Collection &$lineas, array &$items, array &$hallazgos): void
    {
        if ($monto <= 0) {
            return;
        }
        $mismoBanco = $retencion->banco?->codigo && $retencion->banco->codigo === $cuenta->banco?->codigo;
        $falta = match (true) {
            ! $retencion->banco_id => 'el banco',
            blank($retencion->documento_beneficiario) => 'el documento',
            $mismoBanco && (blank($retencion->numero_cuenta) || blank($retencion->tipo_cuenta)) => 'el número y tipo de cuenta',
            ! $mismoBanco && ! preg_match('/^\d{20}$/', (string) $retencion->cci) => 'el CCI de 20 dígitos',
            default => null,
        };
        if ($falta) {
            $hallazgos[] = $this->hallazgo('LOTE_RETENCION_SIN_CUENTA', $empresa, $boleta->colaborador,
                "Retención judicial a {$retencion->beneficiario}: falta {$falta} del beneficiario.",
                'Complétalo en la retención judicial del colaborador o paga el lote sin retenciones.');

            return;
        }

        $lineas->push($this->boletaVirtualRetencion($retencion, $monto, $boleta));
        $items[] = [
            'empresa_id' => $boleta->empresa_id,
            'ciclo_id' => $boleta->ciclo_id,
            'boleta_id' => $boleta->id,
            'colaborador_id' => $boleta->colaborador_id,
            'tipo' => LotePagoItem::RETENCION,
            'retencion_judicial_id' => $retencion->id,
            'beneficiario_nombre' => $retencion->beneficiario,
            'beneficiario_documento' => $retencion->documento_beneficiario,
            'banco' => $retencion->banco?->nombre,
            'cuenta_enmascarada' => $this->enmascarar($retencion->numero_cuenta ?: $retencion->cci),
            'monto' => round($monto, 2),
        ];
    }

    /**
     * Valida con el mismo validador que usa el exportador del banco, ciclo por
     * ciclo, solo sobre las boletas elegidas. Devuelve solo los bloqueantes.
     */
    private function validarConBanco(string $formato, Empresa $empresa, EmpresaCuentaBancaria $cuenta, Carbon $fecha, string $subtipo, Collection $boletas): array
    {
        $hallazgos = [];
        $vistos = [];
        foreach ($boletas->groupBy('ciclo_id') as $grupo) {
            $ciclo = $grupo->first()->ciclo;
            $ids = $grupo->pluck('id')->all();
            $validacion = $formato === LotePagoArchivo::TELECREDITO_BCP
                ? $this->validadorBcp->validar($ciclo, $cuenta, $fecha->toDateString(), $subtipo, $ids)
                : $this->validadorBbva->validar($ciclo, $cuenta, $subtipo, $ids);

            foreach ($validacion['hallazgos'] as $h) {
                if ($h['severity'] !== 'error') {
                    continue;
                }
                $clave = ($h['code'] ?? '').'|'.($h['colaborador_id'] ?? '').'|'.($h['message'] ?? '');
                if (isset($vistos[$clave])) {
                    continue;
                }
                $vistos[$clave] = true;
                $hallazgos[] = [
                    'code' => $h['code'] ?? 'BANCO',
                    'empresa_id' => $empresa->id,
                    'empresa' => $empresa->nombre_comercial,
                    'colaborador_id' => $h['colaborador_id'] ?? null,
                    'colaborador' => $h['colaborador_nombre'] ?? null,
                    'message' => $h['message'] ?? '',
                    'action' => $h['action'] ?? '',
                ];
            }
        }

        return $hallazgos;
    }

    private function generarContenido(string $formato, EmpresaCuentaBancaria $cuenta, Carbon $fecha, string $subtipo, Collection $lineas, array $items): string
    {
        $mes = ucfirst(mb_strtolower($fecha->locale('es')->translatedFormat('F'), 'UTF-8'));

        return match ($formato) {
            LotePagoArchivo::TELECREDITO_BCP => TelecreditoBcpTxtExporter::generar($cuenta, $fecha->format('Ymd'), $subtipo, "Planilla {$mes} {$fecha->format('Y')}", $lineas),
            LotePagoArchivo::BBVA_NETCASH => BbvaNetCashTxtExporter::generar($cuenta, $subtipo, ($subtipo === '4' ? 'RH ' : 'HABERES ').mb_strtoupper($mes, 'UTF-8'), $lineas),
            default => $this->excelOtrosBancos($cuenta, $fecha, $lineas),
        };
    }

    private function excelOtrosBancos(EmpresaCuentaBancaria $cuenta, Carbon $fecha, Collection $lineas): string
    {
        $libro = new Spreadsheet;
        $hoja = $libro->getActiveSheet();
        $hoja->setTitle('Abonos');
        $hoja->fromArray([['Banco de cargo', $cuenta->banco?->nombre, 'Fecha de proceso', $fecha->format('d/m/Y')]], null, 'A1');
        $hoja->fromArray([['Beneficiario', 'Tipo doc.', 'N.° documento', 'Banco', 'Tipo de cuenta', 'N.° de cuenta', 'CCI', 'Moneda', 'Importe']], null, 'A3');
        $fila = 4;
        foreach ($lineas as $linea) {
            $c = $linea->colaborador;
            $d = $linea->datosPago;
            $hoja->fromArray([[
                $this->nombre($c), strtoupper((string) $c?->tipo_documento), (string) $c?->numero_documento, $d?->banco?->nombre,
                $d?->tipo_cuenta_snapshot, (string) $d?->numero_cuenta_snapshot, (string) $d?->cci_snapshot, $d?->moneda_snapshot ?: 'PEN',
                (float) $linea->neto_a_pagar,
            ]], null, "A{$fila}");
            foreach (['C', 'F', 'G'] as $col) {
                $hoja->getCell("{$col}{$fila}")->setValueExplicit((string) $hoja->getCell("{$col}{$fila}")->getValue(), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            }
            $fila++;
        }
        $hoja->setCellValue("H{$fila}", 'Total');
        $hoja->setCellValue("I{$fila}", '=SUM(I4:I'.($fila - 1).')');
        foreach (range('A', 'I') as $col) {
            $hoja->getColumnDimension($col)->setAutoSize(true);
        }

        $ruta = tempnam(sys_get_temp_dir(), 'lote_xlsx_');
        (new Xlsx($libro))->save($ruta);
        $contenido = (string) file_get_contents($ruta);
        @unlink($ruta);

        return $contenido;
    }

    /**
     * Registra lo que informó el banco: los abonos rechazados quedan con su
     * motivo y el resto se marca pagado (la boleta pasa a "pagada" con la
     * referencia del lote). Si un ciclo queda con todas sus boletas pagadas,
     * el ciclo también pasa a "pagado".
     *
     * @param  list<array{item_id: int, motivo: string}>  $rechazos
     */
    public function confirmar(User $usuario, LotePago $lote, UploadedFile $comprobante, array $rechazos, ?string $referencia): LotePago
    {
        if ($lote->estado !== LotePago::GENERADO) {
            throw ValidationException::withMessages(['estado' => 'Este lote ya fue confirmado o anulado.']);
        }

        $motivos = collect($rechazos)->mapWithKeys(fn ($r) => [(int) $r['item_id'] => $r['motivo']]);
        $items = $lote->items()->get();
        if ($motivos->keys()->diff($items->pluck('id'))->isNotEmpty()) {
            throw ValidationException::withMessages(['rechazos' => 'Uno o más abonos rechazados no pertenecen a este lote.']);
        }

        $ruta = $comprobante->store("lotes-pago/{$lote->id}", 'local');

        try {
            DB::transaction(function () use ($usuario, $lote, $items, $motivos, $ruta, $comprobante, $referencia) {
                $textoReferencia = Str::limit(trim("Lote de pago #{$lote->id} ".($referencia ?? '')), 250, '');
                $ciclosTocados = [];

                foreach ($items as $item) {
                    if ($motivos->has($item->id)) {
                        $item->update(['estado' => LotePagoItem::RECHAZADO, 'motivo_rechazo' => $motivos[$item->id]]);

                        continue;
                    }
                    if ($item->tipo === LotePagoItem::HABER) {
                        EmpresaContext::como($item->empresa_id, function () use ($item, $usuario, $textoReferencia) {
                            $boleta = Boleta::findOrFail($item->boleta_id);
                            $this->boletas->marcarPagada(Empresa::findOrFail($item->empresa_id), $boleta, $usuario->id, $textoReferencia);
                        });
                        $ciclosTocados[$item->ciclo_id] = $item->empresa_id;
                    }
                    $item->update(['estado' => LotePagoItem::PAGADO]);
                }

                foreach ($ciclosTocados as $cicloId => $empresaId) {
                    EmpresaContext::como($empresaId, function () use ($cicloId, $empresaId) {
                        $ciclo = CicloRemunerativo::findOrFail($cicloId);
                        $pendientes = $ciclo->boletas()->where('es_version_vigente', true)->where('estado', '!=', 'pagada')->exists();
                        if ($ciclo->estado === 'cerrado' && ! $pendientes) {
                            $this->ciclos->marcarPagado(Empresa::findOrFail($empresaId), $ciclo);
                        }
                    });
                }

                $lote->update([
                    'estado' => $motivos->isEmpty() ? LotePago::PAGADO : LotePago::PAGADO_CON_RECHAZOS,
                    'comprobante_ruta' => $ruta,
                    'comprobante_nombre' => Str::limit($comprobante->getClientOriginalName(), 250, ''),
                    'referencia_banco' => $referencia,
                    'confirmado_por' => $usuario->id,
                    'confirmado_at' => now(),
                ]);
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($ruta);
            throw $e;
        }

        return $lote->fresh();
    }

    public function anular(LotePago $lote): LotePago
    {
        if ($lote->estado !== LotePago::GENERADO) {
            throw ValidationException::withMessages(['estado' => 'Solo se puede anular un lote que aún no fue confirmado.']);
        }
        $lote->update(['estado' => LotePago::ANULADO]);

        return $lote;
    }

    /**
     * Reparte el monto retenido en la boleta entre las órdenes vigentes, en
     * proporción a lo que pide cada una (si hubo tope del 60%, cada una recibe
     * su parte del tope).
     *
     * @return list<array{retencion: RetencionJudicial, monto: float}>
     */
    public function retencionesDeBoleta(Boleta $boleta, CicloRemunerativo $ciclo): array
    {
        $linea = DB::table('boleta_conceptos')
            ->join('conceptos_remuneracion', 'conceptos_remuneracion.id', '=', 'boleta_conceptos.concepto_id')
            ->where('boleta_conceptos.boleta_id', $boleta->id)
            ->where('conceptos_remuneracion.codigo', 'RETENCION_JUDICIAL')
            ->selectRaw('SUM(boleta_conceptos.monto) as monto, MAX(boleta_conceptos.base_utilizada) as base')
            ->first();
        $total = round((float) ($linea->monto ?? 0), 2);
        if ($total <= 0) {
            return [];
        }

        $ordenes = RetencionJudicial::with('banco')->where('colaborador_id', $boleta->colaborador_id)
            ->vigentesEntre($ciclo->fecha_inicio->toDateString(), $ciclo->fecha_fin->toDateString())
            ->orderBy('id')->get();
        if ($ordenes->isEmpty()) {
            return [];
        }

        $base = (float) ($linea->base ?? 0);
        $pedidos = $ordenes->map(fn (RetencionJudicial $o) => $o->tipo === 'porcentaje' ? $base * (float) $o->valor / 100 : (float) $o->valor);
        $suma = $pedidos->sum() ?: 1;

        $resultado = [];
        $asignado = 0.0;
        foreach ($ordenes->values() as $i => $orden) {
            $monto = $i === $ordenes->count() - 1 ? round($total - $asignado, 2) : round($total * $pedidos[$i] / $suma, 2);
            $asignado += $monto;
            $resultado[] = ['retencion' => $orden, 'monto' => $monto];
        }

        return $resultado;
    }

    /** @return list<int> Boletas con su neto en un lote pendiente o ya pagado. */
    private function boletasEnLoteActivo(): array
    {
        return LotePagoItem::query()
            ->join('lotes_pago', 'lotes_pago.id', '=', 'lote_pago_items.lote_pago_id')
            ->where('lotes_pago.estado', '!=', LotePago::ANULADO)
            ->where('lote_pago_items.tipo', LotePagoItem::HABER)
            ->whereIn('lote_pago_items.estado', [LotePagoItem::PENDIENTE, LotePagoItem::PAGADO])
            ->pluck('lote_pago_items.boleta_id')->map(fn ($id) => (int) $id)->all();
    }

    /** Retenciones rechazadas por el banco que aún no se volvieron a enviar. */
    private function retencionesPorReintentar(Empresa $empresa): Collection
    {
        $rechazadas = LotePagoItem::where('empresa_id', $empresa->id)->where('tipo', LotePagoItem::RETENCION)
            ->where('estado', LotePagoItem::RECHAZADO)->get();

        return $rechazadas->filter(function (LotePagoItem $i) {
            return ! LotePagoItem::query()
                ->join('lotes_pago', 'lotes_pago.id', '=', 'lote_pago_items.lote_pago_id')
                ->where('lotes_pago.estado', '!=', LotePago::ANULADO)
                ->where('lote_pago_items.id', '>', $i->id)
                ->where('lote_pago_items.boleta_id', $i->boleta_id)
                ->where('lote_pago_items.retencion_judicial_id', $i->retencion_judicial_id)
                ->whereIn('lote_pago_items.estado', [LotePagoItem::PENDIENTE, LotePagoItem::PAGADO])
                ->exists();
        })->values();
    }

    /** Arma una "boleta" en memoria para que el exportador del banco escriba la línea del beneficiario. */
    private function boletaVirtualRetencion(RetencionJudicial $retencion, float $monto, Boleta $boleta): Boleta
    {
        $beneficiario = (new Colaborador)->forceFill([
            'tipo_documento' => strtolower($retencion->tipo_documento_beneficiario ?: 'DNI'),
            'numero_documento' => $retencion->documento_beneficiario,
            'apellido_paterno' => $retencion->beneficiario,
            'apellido_materno' => '',
            'nombres' => '',
            'apellidos' => $retencion->beneficiario,
        ]);
        $beneficiario->id = $boleta->colaborador_id;

        $datosPago = (new BoletaDatosPago)->forceFill([
            'banco_id' => $retencion->banco_id,
            'tipo_cuenta_snapshot' => $retencion->tipo_cuenta ?: 'ahorro',
            'moneda_snapshot' => 'PEN',
            'numero_cuenta_snapshot' => $retencion->numero_cuenta,
            'cci_snapshot' => $retencion->cci,
        ]);
        $datosPago->setRelation('banco', $retencion->banco ?? Banco::find($retencion->banco_id));

        $virtual = (new Boleta)->forceFill(['colaborador_id' => $boleta->colaborador_id, 'neto_a_pagar' => number_format($monto, 2, '.', '')]);
        $virtual->setRelation('colaborador', $beneficiario);
        $virtual->setRelation('datosPago', $datosPago);

        return $virtual;
    }

    private function itemHaber(Boleta $b): array
    {
        return [
            'empresa_id' => $b->empresa_id,
            'ciclo_id' => $b->ciclo_id,
            'boleta_id' => $b->id,
            'colaborador_id' => $b->colaborador_id,
            'tipo' => LotePagoItem::HABER,
            'retencion_judicial_id' => null,
            'beneficiario_nombre' => $this->nombre($b->colaborador),
            'beneficiario_documento' => $b->colaborador?->numero_documento,
            'banco' => $b->datosPago?->banco?->nombre,
            'cuenta_enmascarada' => $this->enmascarar($b->datosPago?->numero_cuenta_snapshot ?: $b->datosPago?->cci_snapshot),
            'monto' => round((float) $b->neto_a_pagar, 2),
        ];
    }

    private function cuentasCargo(Empresa $empresa): array
    {
        return EmpresaCuentaBancaria::where('empresa_id', $empresa->id)->where('activo', true)->where('uso', 'haberes')
            ->with('banco')->orderByDesc('es_predeterminada')->get()
            ->map(fn (EmpresaCuentaBancaria $c) => [
                'id' => $c->id,
                'banco' => $c->banco?->nombre,
                'banco_codigo' => $c->banco?->codigo,
                'tipo_cuenta' => $c->tipo_cuenta,
                'moneda' => $c->moneda,
                'numero_enmascarado' => $this->enmascarar($c->numero_cuenta),
                'es_predeterminada' => (bool) $c->es_predeterminada,
                'formato' => match ($c->banco?->codigo) {
                    'bcp' => LotePagoArchivo::TELECREDITO_BCP,
                    'bbva' => LotePagoArchivo::BBVA_NETCASH,
                    default => LotePagoArchivo::EXCEL_OTROS_BANCOS,
                },
            ])->values()->all();
    }

    private function retencionTieneCuenta(RetencionJudicial $r): bool
    {
        return (bool) ($r->banco_id && $r->documento_beneficiario && ($r->numero_cuenta || $r->cci));
    }

    private function subtipo(string $formato, string $tipo): string
    {
        return match ($formato) {
            LotePagoArchivo::TELECREDITO_BCP => $tipo === 'honorarios' ? '4' : 'X',
            LotePagoArchivo::BBVA_NETCASH => $tipo === 'honorarios' ? '4' : '5',
            default => $tipo === 'honorarios' ? '4' : '5',
        };
    }

    private function nombreArchivo(string $formato, Empresa $empresa, string $tipo, int $loteId): string
    {
        $prefijo = match ($formato) {
            LotePagoArchivo::TELECREDITO_BCP => 'TELECREDITO_BCP',
            LotePagoArchivo::BBVA_NETCASH => 'BBVA_NETCASH',
            default => 'ABONOS_OTROS_BANCOS',
        };
        $extension = $formato === LotePagoArchivo::EXCEL_OTROS_BANCOS ? 'xlsx' : 'txt';
        $empresaSlug = Str::upper(Str::slug($empresa->nombre_comercial, '_'));

        return "{$prefijo}_{$empresaSlug}_".Str::upper($tipo)."_LOTE{$loteId}.{$extension}";
    }

    private function hallazgo(string $code, ?Empresa $empresa, ?Colaborador $colaborador, string $message, string $action): array
    {
        return [
            'code' => $code,
            'empresa_id' => $empresa?->id,
            'empresa' => $empresa?->nombre_comercial,
            'colaborador_id' => $colaborador?->id,
            'colaborador' => $colaborador ? $this->nombre($colaborador) : null,
            'message' => $message,
            'action' => $action,
        ];
    }

    private function nombre(?Colaborador $c): string
    {
        if (! $c) {
            return '';
        }

        return trim(($c->nombres ?? '').' '.($c->apellidos ?: trim(($c->apellido_paterno ?? '').' '.($c->apellido_materno ?? ''))));
    }

    private function enmascarar(?string $numero): ?string
    {
        if (blank($numero)) {
            return null;
        }
        $limpio = preg_replace('/\D/', '', $numero);

        return '•••• '.substr($limpio, -4);
    }
}
