<?php

namespace App\Modules\Integraciones\Http\Requests;

use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Integraciones\Models\ClaseExterna;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Contrato del envío de clases dictadas (ver docs/integraciones/firme-studio.md). La autenticación se hace
 * antes, en el controlador, con el token; aquí solo se valida el formato del cuerpo.
 */
class RecibirClasesRequest extends FormRequest
{
    /**
     * Cada empresa define su forma de pagar: solo recibe clases si activó «Pago por clases» en su ficha. La
     * empresa sale de la credencial (AutenticarIntegracion), nunca del cuerpo.
     */
    public function authorize(): Response
    {
        $credencial = $this->attributes->get('credencial_integracion');
        $habilitada = $credencial && (bool) Empresa::whereKey($credencial->empresa_id)->value('pago_por_clases_habilitado');

        return $habilitada
            ? Response::allow()
            : Response::deny('La empresa no tiene habilitado el pago por clases en Agento.');
    }

    /**
     * Acepta también el formato simple de Firme Studio: `dni` y `nombre` planos son la instructora que REALMENTE dictó la
     * clase; si la clase la suplió otra persona, la titular viaja aparte en `dni_titular` y `nombre_titular`. Se traduce
     * al contrato completo antes de validar:
     *  - `dni`/`nombre` pasan a `instructora_que_dicto` (si la clase se dictó);
     *  - la titular es `dni_titular`/`nombre_titular` si vienen y, si no, la misma persona (no hay suplencia). En una clase
     *    no dictada, `dni` es la instructora asignada, o sea la titular;
     *  - «cancelada» pasa a `cancelada_estudio` y «falta»/«programada» a `no_dictada` (no se pagan); «sin_confirmar» se
     *    conserva y tampoco se paga hasta que llegue como «dictada».
     * Si una clase cambia de instructora, Firme Studio puede enviarla en dos filas con el mismo `clase_id`: la de quien
     * dictó («dictada») y la de la titular que faltó. Se unen en una sola clase de suplencia (ver unirSuplencias). Los
     * campos que no se usan (p. ej. `asistentes`, `hora_llegada`) se ignoran. El formato completo no se toca.
     */
    protected function prepareForValidation(): void
    {
        $clases = $this->input('clases');
        if (! is_array($clases)) {
            return;
        }

        $clases = $this->unirSuplencias($clases);

        $this->merge(['clases' => array_map(fn ($clase) => is_array($clase) ? $this->normalizarClase($clase) : $clase, $clases)]);
    }

    /**
     * Una clase reemplazada llega como varias filas con el mismo `clase_id`: la titular que no la dictó (p. ej. «falta»)
     * y quien la dictó («dictada»). Se une en UNA sola clase: la que dictó, con la titular como `dni_titular`. Así se paga
     * una sola vez y con la tarifa de quien dictó. Si ninguna fila está dictada, queda una sola fila (no se paga). Si más de
     * una está «dictada» no se adivina cuál es la real: se dejan todas y la validación `distinct` rechaza el envío, para
     * no pagar dos veces la misma clase.
     *
     * @param  array<int|string, mixed>  $clases
     * @return array<int, mixed>
     */
    private function unirSuplencias(array $clases): array
    {
        $grupos = [];
        foreach ($clases as $posicion => $clase) {
            $id = is_array($clase) && isset($clase['clase_id']) && is_scalar($clase['clase_id']) ? 'id:'.$clase['clase_id'] : 'pos:'.$posicion;
            $grupos[$id][] = $clase;
        }

        $resultado = [];
        foreach ($grupos as $grupo) {
            if (count($grupo) === 1 || in_array(false, array_map('is_array', $grupo), true)) {
                array_push($resultado, ...$grupo);

                continue;
            }

            $dictadas = array_values(array_filter($grupo, fn (array $c) => ($c['estado'] ?? null) === ClaseExterna::DICTADA));
            $otras = array_values(array_filter($grupo, fn (array $c) => ($c['estado'] ?? null) !== ClaseExterna::DICTADA));

            if (count($dictadas) > 1) {
                array_push($resultado, ...$grupo);
            } elseif (count($dictadas) === 1) {
                $fila = $dictadas[0];
                $titular = $otras[0] ?? null;
                if ($titular && isset($titular['dni']) && ! isset($fila['dni_titular']) && ! isset($fila['instructora_titular'])) {
                    $fila['dni_titular'] = $titular['dni'];
                    $fila['nombre_titular'] = $titular['nombre'] ?? null;
                }
                $resultado[] = $fila;
            } else {
                $resultado[] = $grupo[0];
            }
        }

        return $resultado;
    }

    /** @param  array<string, mixed>  $clase */
    private function normalizarClase(array $clase): array
    {
        $clase['estado'] = match ($clase['estado'] ?? null) {
            'cancelada' => ClaseExterna::CANCELADA_ESTUDIO,
            'falta', 'programada' => ClaseExterna::NO_DICTADA,
            default => $clase['estado'] ?? null,
        };

        if (! isset($clase['instructora_titular']) && isset($clase['dni'])) {
            $quien = ['dni' => $clase['dni'], 'nombre' => $clase['nombre'] ?? null];
            $clase['instructora_titular'] = isset($clase['dni_titular'])
                ? ['dni' => $clase['dni_titular'], 'nombre' => $clase['nombre_titular'] ?? null]
                : $quien;
            if (($clase['estado'] ?? null) === ClaseExterna::DICTADA && ! isset($clase['instructora_que_dicto'])) {
                $clase['instructora_que_dicto'] = $quien;
            }
        }

        return $clase;
    }

    public function rules(): array
    {
        return [
            'ruc' => ['nullable', 'string', 'size:11'],
            'referencia' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9._-]+$/'],
            'periodo_inicio' => ['required', 'date_format:Y-m-d'],
            'periodo_fin' => ['required', 'date_format:Y-m-d', 'after_or_equal:periodo_inicio'],
            'enviado_por' => ['nullable', 'string', 'max:150'],
            'clases' => ['required', 'array', 'min:1', 'max:'.(int) config('integraciones.max_clases_por_envio')],
            'clases.*.clase_id' => ['required', 'string', 'max:60', 'distinct'],
            'clases.*.fecha' => ['required', 'date_format:Y-m-d'],
            'clases.*.hora_inicio' => ['required', 'date_format:H:i'],
            'clases.*.hora_fin' => ['required', 'date_format:H:i'],
            'clases.*.hora_llegada' => ['nullable', 'date_format:H:i'],
            'clases.*.tipo_clase' => ['nullable', 'string', 'max:60'],
            'clases.*.sede' => ['nullable', 'string', 'max:100'],
            'clases.*.estado' => ['required', Rule::in(ClaseExterna::ESTADOS)],
            'clases.*.motivo_suplencia' => ['nullable', 'string', 'max:120'],
            'clases.*.instructora_titular' => ['required', 'array'],
            'clases.*.instructora_titular.dni' => ['required', 'string', 'max:20'],
            'clases.*.instructora_titular.nombre' => ['required', 'string', 'max:150'],
            'clases.*.instructora_que_dicto' => ['nullable', 'array'],
            'clases.*.instructora_que_dicto.dni' => ['required_with:clases.*.instructora_que_dicto', 'string', 'max:20'],
            'clases.*.instructora_que_dicto.nombre' => ['required_with:clases.*.instructora_que_dicto', 'string', 'max:150'],
        ];
    }
}
