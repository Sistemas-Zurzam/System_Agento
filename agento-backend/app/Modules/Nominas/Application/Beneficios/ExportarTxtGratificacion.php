<?php

namespace App\Modules\Nominas\Application\Beneficios;

use App\Modules\Configuracion\Models\Banco;
use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Configuracion\Models\EmpresaCuentaBancaria;
use App\Modules\Nominas\Domain\BbvaNetCash\BbvaNetCashExportException;
use App\Modules\Nominas\Domain\TelecreditoBcp\TelecreditoBcpExportException;
use App\Modules\Nominas\Infrastructure\BbvaNetCash\Export\BbvaNetCashTxtExporter;
use App\Modules\Nominas\Infrastructure\TelecreditoBcp\Export\TelecreditoBcpTxtExporter;
use App\Modules\Nominas\Models\BeneficioSocial;
use App\Modules\Nominas\Models\BeneficioSocialDetalle;
use App\Modules\Nominas\Models\Boleta;
use App\Modules\Nominas\Models\BoletaDatosPago;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * TXT bancario (Telecrédito BCP o BBVA Net Cash) para pagar la gratificación
 * calculada: el neto de cada colaborador a su cuenta de haberes, con la misma
 * adaptación a "boletas" que usan las planillas complementarias y los pagos
 * semanales, y los mismos exportadores. No cambia ningún estado: el pago se
 * confirma con «Marcar como pagado».
 */
class ExportarTxtGratificacion
{
    public const TELECREDITO = 'telecredito-bcp';

    public const NETCASH = 'bbva-netcash';

    public function exportarBcp(Empresa $empresa, BeneficioSocial $beneficio, EmpresaCuentaBancaria $cuentaCargo, string $fechaProceso): string
    {
        $boletas = $this->boletasDePago($empresa, $beneficio, self::TELECREDITO);
        try {
            return TelecreditoBcpTxtExporter::generar($cuentaCargo, str_replace('-', '', $fechaProceso), 'X', $this->referencia($beneficio), $boletas);
        } catch (TelecreditoBcpExportException $e) {
            throw ValidationException::withMessages(['telecredito_bcp' => $e->getMessage()]);
        }
    }

    public function exportarBbva(Empresa $empresa, BeneficioSocial $beneficio, EmpresaCuentaBancaria $cuentaCargo): string
    {
        $boletas = $this->boletasDePago($empresa, $beneficio, self::NETCASH);
        try {
            return BbvaNetCashTxtExporter::generar($cuentaCargo, '5', $this->referencia($beneficio), $boletas);
        } catch (BbvaNetCashExportException $e) {
            throw ValidationException::withMessages(['bbva_netcash' => $e->getMessage()]);
        }
    }

    /** Ej. BBVA_GRATIFICACION_DICIEMBRE_LIVEX_2026.txt */
    public function nombreArchivo(string $banco, Empresa $empresa, BeneficioSocial $beneficio): string
    {
        $prefijo = $banco === self::TELECREDITO ? 'TELECREDITO' : 'BBVA';
        $semestre = $beneficio->tipo === 'gratificacion_julio' ? 'JULIO' : 'DICIEMBRE';
        $empresaSlug = Str::upper(Str::slug((string) $empresa->nombre_comercial, '_'));

        return "{$prefijo}_GRATIFICACION_{$semestre}_{$empresaSlug}_{$beneficio->anio}.txt";
    }

    /**
     * Neto de cada detalle (sin observaciones) adaptado a la forma que
     * esperan los exportadores. Si a alguien le falta la cuenta para ese
     * banco, no se genera nada: nunca un archivo parcial.
     *
     * @return Collection<int, Boleta>
     */
    public function boletasDePago(Empresa $empresa, BeneficioSocial $beneficio, string $banco): Collection
    {
        if ((int) $beneficio->empresa_id !== (int) $empresa->id) {
            abort(404);
        }
        if (! str_starts_with($beneficio->tipo, 'gratificacion_')) {
            throw ValidationException::withMessages(['tipo' => 'Este archivo es solo para la gratificación.']);
        }
        if (! $beneficio->es_version_vigente || ! in_array($beneficio->estado, ['calculado', 'pagado'], true)) {
            throw ValidationException::withMessages(['estado' => 'Calcula la gratificación antes de generar el archivo del banco.']);
        }

        $detalles = $beneficio->detalles()->with('colaborador')->where('neta', '>', 0)->get();
        if ($detalles->contains(fn (BeneficioSocialDetalle $d) => ($d->detalle_calculo['estado'] ?? null) === 'observado')) {
            throw ValidationException::withMessages(['estado' => 'Hay colaboradores con observaciones en la gratificación; resuélvelas y vuelve a calcular antes de generar el archivo.']);
        }
        if ($detalles->isEmpty()) {
            throw ValidationException::withMessages(['detalles' => 'La gratificación no tiene montos a pagar.']);
        }

        $bancos = Banco::whereIn('id', $detalles->pluck('colaborador.banco_id')->filter()->unique())->get()->keyBy('id');
        $sinCuenta = $detalles->reject(fn (BeneficioSocialDetalle $d) => $this->tieneCuenta($d, $bancos->get($d->colaborador?->banco_id), $banco))
            ->map(fn (BeneficioSocialDetalle $d) => trim(($d->colaborador?->nombres ?? '').' '.($d->colaborador?->apellidos ?? '')));
        if ($sinCuenta->isNotEmpty()) {
            $nombreBanco = $banco === self::TELECREDITO ? 'BCP' : 'BBVA';
            throw ValidationException::withMessages(['cuentas' => "Falta cuenta {$nombreBanco} o CCI de 20 dígitos para: ".$sinCuenta->implode(', ').'.']);
        }

        return $detalles->map(function (BeneficioSocialDetalle $d) use ($bancos): Boleta {
            $colaborador = $d->colaborador;
            $boleta = (new Boleta)->forceFill(['colaborador_id' => $d->colaborador_id, 'neto_a_pagar' => number_format((float) $d->neta, 2, '.', '')]);
            $boleta->setRelation('colaborador', $colaborador);
            $datosPago = (new BoletaDatosPago)->forceFill([
                'banco_id' => $colaborador?->banco_id,
                'tipo_cuenta_snapshot' => $colaborador?->tipo_cuenta,
                'moneda_snapshot' => $colaborador?->moneda_cuenta ?: 'PEN',
                'numero_cuenta_snapshot' => $colaborador?->numero_cuenta,
                'cci_snapshot' => $colaborador?->cci,
                'fecha_snapshot' => now(),
            ]);
            $datosPago->setRelation('banco', $bancos->get($colaborador?->banco_id));
            $boleta->setRelation('datosPago', $datosPago);

            return $boleta;
        })->values();
    }

    private function tieneCuenta(BeneficioSocialDetalle $d, ?Banco $bancoColaborador, string $banco): bool
    {
        $cci = $d->colaborador?->cci;
        $tieneCci = is_string($cci) && preg_match('/^\d{20}$/', $cci) === 1;
        $codigo = $banco === self::TELECREDITO ? 'bcp' : 'bbva';

        return ($bancoColaborador?->codigo === $codigo && filled($d->colaborador?->numero_cuenta)) || $tieneCci;
    }

    private function referencia(BeneficioSocial $beneficio): string
    {
        return 'GRATI '.($beneficio->tipo === 'gratificacion_julio' ? 'JUL' : 'DIC').' '.$beneficio->anio;
    }
}
