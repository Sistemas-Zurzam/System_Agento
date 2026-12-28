<?php

namespace App\Modules\Nominas\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Configuracion\Models\Role;
use App\Modules\Nominas\Application\PagoMasivo\PagoMasivoService;
use App\Modules\Nominas\Models\LotePago;
use App\Modules\Nominas\Models\LotePagoArchivo;
use App\Modules\Nominas\Models\LotePagoItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pago masivo de planilla (varias empresas y ciclos en un lote). Un lote solo
 * se muestra a quien tiene acceso a TODAS sus empresas.
 */
class PagoMasivoController extends Controller
{
    public function __construct(private readonly PagoMasivoService $servicio) {}

    public function preparar(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->servicio->preparar($request->user('api')),
            'motivos_rechazo' => LotePagoItem::MOTIVOS_RECHAZO,
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $usuario = $request->user('api');
        $autorizadas = $usuario->empresaIdsAutorizadas();

        $lotes = LotePago::query()->latest('id')->limit(50)->get()
            ->filter(fn (LotePago $l) => array_diff($l->empresaIds(), $autorizadas) === [])
            ->map(fn (LotePago $l) => $this->resumen($l))->values();

        return response()->json(['data' => $lotes]);
    }

    public function show(Request $request, LotePago $lote): JsonResponse
    {
        $this->autorizar($request->user('api'), $lote);

        return response()->json(['data' => $this->detalle($lote), 'motivos_rechazo' => LotePagoItem::MOTIVOS_RECHAZO]);
    }

    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'nombre' => ['required', 'string', 'max:120'],
            'fecha_proceso' => ['required', 'date', 'after_or_equal:today'],
            'empresas' => ['required', 'array', 'min:1', 'max:50'],
            'empresas.*.empresa_id' => ['required', 'integer', 'distinct'],
            'empresas.*.cuenta_cargo_id' => ['required', 'integer'],
            'empresas.*.boleta_ids' => ['present', 'array', 'max:5000'],
            'empresas.*.boleta_ids.*' => ['integer', 'distinct'],
            'empresas.*.incluir_retenciones' => ['sometimes', 'boolean'],
            'empresas.*.retencion_item_ids' => ['sometimes', 'array', 'max:500'],
            'empresas.*.retencion_item_ids.*' => ['integer', 'distinct'],
        ]);

        $usuario = $request->user('api');
        $resultado = $this->servicio->crear($usuario, $datos);

        if ($resultado['lote'] === null) {
            return response()->json([
                'message' => 'No se generó el lote: hay abonos con problemas. Corrígelos o quítalos del lote.',
                'hallazgos' => $resultado['hallazgos'],
            ], 422);
        }

        $lote = $resultado['lote'];
        Log::info('pago_masivo.lote_generado', [
            'usuario_id' => $usuario->id,
            'lote_id' => $lote->id,
            'empresas' => $lote->empresaIds(),
            'abonos' => $lote->total_abonos,
            'monto_total' => $lote->monto_total,
        ]);

        return response()->json(['data' => $this->detalle($lote)], 201);
    }

    public function descargarArchivo(Request $request, LotePago $lote, LotePagoArchivo $archivo): Response
    {
        $usuario = $request->user('api');
        $this->autorizar($usuario, $lote);
        abort_unless($archivo->lote_pago_id === $lote->id, 404);
        abort_if($lote->estado === LotePago::ANULADO, 422, 'El lote está anulado: sus archivos ya no deben cargarse en el banco.');
        $this->autorizarFormato($usuario, $archivo->formato);

        Log::info('pago_masivo.archivo_descargado', ['usuario_id' => $usuario->id, 'lote_id' => $lote->id, 'archivo_id' => $archivo->id]);

        $tipo = $archivo->formato === LotePagoArchivo::EXCEL_OTROS_BANCOS
            ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
            : 'text/plain; charset=windows-1252';

        return response(base64_decode($archivo->contenido_base64), 200, [
            'Content-Type' => $tipo,
            'Content-Disposition' => 'attachment; filename="'.$archivo->nombre_archivo.'"',
        ]);
    }

    public function descargarZip(Request $request, LotePago $lote): Response
    {
        $usuario = $request->user('api');
        $this->autorizar($usuario, $lote);
        abort_if($lote->estado === LotePago::ANULADO, 422, 'El lote está anulado: sus archivos ya no deben cargarse en el banco.');

        $archivos = $lote->archivos()->get();
        foreach ($archivos->pluck('formato')->unique() as $formato) {
            $this->autorizarFormato($usuario, $formato);
        }

        $ruta = tempnam(sys_get_temp_dir(), 'lote_zip_');
        $zip = new \ZipArchive;
        $zip->open($ruta, \ZipArchive::OVERWRITE);
        foreach ($archivos as $archivo) {
            $zip->addFromString($archivo->nombre_archivo, base64_decode($archivo->contenido_base64));
        }
        $zip->close();

        Log::info('pago_masivo.zip_descargado', ['usuario_id' => $usuario->id, 'lote_id' => $lote->id]);

        return response()->download($ruta, "LOTE_PAGO_{$lote->id}.zip", ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    public function confirmar(Request $request, LotePago $lote): JsonResponse
    {
        $usuario = $request->user('api');
        $this->autorizar($usuario, $lote);

        $datos = $request->validate([
            'comprobante' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'referencia_banco' => ['nullable', 'string', 'max:120'],
            'rechazos' => ['sometimes', 'array', 'max:5000'],
            'rechazos.*.item_id' => ['required', 'integer', 'distinct'],
            'rechazos.*.motivo' => ['required', 'string', Rule::in(LotePagoItem::MOTIVOS_RECHAZO)],
        ]);

        $lote = $this->servicio->confirmar($usuario, $lote, $request->file('comprobante'), $datos['rechazos'] ?? [], $datos['referencia_banco'] ?? null);

        Log::info('pago_masivo.lote_confirmado', ['usuario_id' => $usuario->id, 'lote_id' => $lote->id, 'rechazados' => count($datos['rechazos'] ?? [])]);

        return response()->json(['data' => $this->detalle($lote)]);
    }

    public function anular(Request $request, LotePago $lote): JsonResponse
    {
        $this->autorizar($request->user('api'), $lote);

        return response()->json(['data' => $this->detalle($this->servicio->anular($lote))]);
    }

    public function comprobante(Request $request, LotePago $lote): Response
    {
        $this->autorizar($request->user('api'), $lote);
        abort_unless($lote->comprobante_ruta && Storage::disk('local')->exists($lote->comprobante_ruta), 404, 'El lote no tiene constancia.');

        return Storage::disk('local')->download($lote->comprobante_ruta, $lote->comprobante_nombre ?: 'constancia');
    }

    private function autorizar(User $usuario, LotePago $lote): void
    {
        foreach (Empresa::whereIn('id', $lote->empresaIds())->get() as $empresa) {
            abort_unless($usuario->tieneAccesoA($empresa), 403, 'No tienes acceso a todas las empresas de este lote.');
        }
    }

    private function autorizarFormato(User $usuario, string $formato): void
    {
        $permiso = match ($formato) {
            LotePagoArchivo::TELECREDITO_BCP => 'nominas.telecredito_exportar',
            LotePagoArchivo::BBVA_NETCASH => 'nominas.bbva_netcash_exportar',
            default => 'nominas.pagar',
        };
        $rol = $usuario->currentRole();
        $permitido = $rol?->clave === Role::ADMINISTRADOR || ($rol && $rol->permissions->contains('clave', $permiso));
        abort_unless($permitido, 403, 'No tienes permiso para descargar este archivo bancario.');
    }

    private function resumen(LotePago $l): array
    {
        $items = $l->items()->get(['estado', 'empresa_id']);

        return [
            'id' => $l->id,
            'nombre' => $l->nombre,
            'fecha_proceso' => $l->fecha_proceso?->toDateString(),
            'estado' => $l->estado,
            'total_abonos' => $l->total_abonos,
            'monto_total' => (float) $l->monto_total,
            'empresas' => Empresa::whereIn('id', $items->pluck('empresa_id')->unique())->pluck('nombre_comercial')->all(),
            'pagados' => $items->where('estado', LotePagoItem::PAGADO)->count(),
            'rechazados' => $items->where('estado', LotePagoItem::RECHAZADO)->count(),
            'creado_at' => $l->created_at?->toIso8601String(),
            'confirmado_at' => $l->confirmado_at?->toIso8601String(),
        ];
    }

    private function detalle(LotePago $l): array
    {
        $empresas = Empresa::whereIn('id', $l->empresaIds())->pluck('nombre_comercial', 'id');

        return [
            ...$this->resumen($l),
            'referencia_banco' => $l->referencia_banco,
            'tiene_comprobante' => (bool) $l->comprobante_ruta,
            'comprobante_nombre' => $l->comprobante_nombre,
            'archivos' => $l->archivos()->withCount([
                'items as rechazados' => fn ($q) => $q->where('estado', LotePagoItem::RECHAZADO),
            ])->get()->map(fn (LotePagoArchivo $a) => [
                'id' => $a->id,
                'empresa_id' => $a->empresa_id,
                'empresa' => $empresas[$a->empresa_id] ?? null,
                'formato' => $a->formato,
                'tipo_planilla' => $a->tipo_planilla,
                'nombre_archivo' => $a->nombre_archivo,
                'abonos' => $a->abonos,
                'monto' => (float) $a->monto,
                'rechazados' => $a->rechazados,
            ])->values(),
            'items' => $l->items()->orderBy('empresa_id')->orderBy('id')->get()->map(fn (LotePagoItem $i) => [
                'id' => $i->id,
                'archivo_id' => $i->lote_pago_archivo_id,
                'empresa' => $empresas[$i->empresa_id] ?? null,
                'boleta_id' => $i->boleta_id,
                'colaborador_id' => $i->colaborador_id,
                'tipo' => $i->tipo,
                'beneficiario' => $i->beneficiario_nombre,
                'documento' => $i->beneficiario_documento,
                'banco' => $i->banco,
                'cuenta' => $i->cuenta_enmascarada,
                'monto' => (float) $i->monto,
                'estado' => $i->estado,
                'motivo_rechazo' => $i->motivo_rechazo,
            ])->values(),
        ];
    }
}
