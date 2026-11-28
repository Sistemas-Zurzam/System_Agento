<?php

namespace App\Modules\Integraciones\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Integraciones\Application\CredencialesIntegracion;
use App\Modules\Integraciones\Models\CredencialIntegracion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Panel (Configuraciones → Integraciones): una empresa administra por pantalla las credenciales con las que un
 * sistema externo le envía datos, sin usar comandos. Primero se comprueba que el usuario administra la empresa y
 * recién después se valida el cuerpo. El token en claro solo viaja en la respuesta de «crear» (una vez): en la base
 * solo existe su hash, y nunca se devuelve en el listado ni se escribe en logs.
 */
class CredencialesIntegracionController extends Controller
{
    public function __construct(private readonly CredencialesIntegracion $credenciales) {}

    public function index(Request $request, Empresa $empresa): JsonResponse
    {
        $this->autorizar($request, $empresa);

        return response()->json(['data' => [
            'proveedores' => $this->proveedores($empresa),
            'credenciales' => $this->credenciales->listar($empresa->id)->map(fn (CredencialIntegracion $c) => $this->credencial($c))->values(),
        ]]);
    }

    public function store(Request $request, Empresa $empresa): JsonResponse
    {
        $this->autorizar($request, $empresa);

        $catalogo = (array) config('integraciones.proveedores', []);
        $datos = $request->validate([
            'proveedor' => ['required', 'string', 'in:'.implode(',', array_keys($catalogo))],
            'nombre' => ['nullable', 'string', 'max:100'],
            'expira_at' => ['nullable', 'date_format:Y-m-d', 'after:today'],
        ]);

        $proveedor = $catalogo[$datos['proveedor']];
        if (! $empresa->{$proveedor['requisito']}) {
            return response()->json(['message' => $proveedor['requisito_texto']], 422);
        }

        ['credencial' => $credencial, 'token' => $token] = $this->credenciales->crear(
            $empresa->id,
            $datos['proveedor'],
            ($datos['nombre'] ?? '') !== '' ? $datos['nombre'] : $proveedor['nombre'],
            $request->user('api')->id,
        );
        if (! empty($datos['expira_at'])) {
            $credencial->forceFill(['expira_at' => $datos['expira_at'].' 23:59:59'])->save();
        }

        // Solo identificadores: nunca el token.
        Log::info('integraciones.credencial.creada', [
            'credencial_id' => $credencial->id, 'empresa_id' => $empresa->id, 'proveedor' => $credencial->proveedor, 'user_id' => $request->user('api')->id,
        ]);

        return response()->json([
            'message' => 'Credencial creada. Copia el token ahora: no se volverá a mostrar.',
            'data' => [
                'credencial' => $this->credencial($credencial->fresh()),
                'token' => $token,
                'endpoint' => $this->endpoint($proveedor['ruta']),
            ],
        ], 201);
    }

    public function revocar(Request $request, Empresa $empresa, CredencialIntegracion $credencial): JsonResponse
    {
        $this->autorizar($request, $empresa);
        abort_unless($credencial->empresa_id === $empresa->id, 404);

        $this->credenciales->revocar($credencial);

        Log::info('integraciones.credencial.revocada', [
            'credencial_id' => $credencial->id, 'empresa_id' => $empresa->id, 'user_id' => $request->user('api')->id,
        ]);

        return response()->json(['message' => 'Credencial revocada. Su token ya no funciona.', 'data' => $this->credencial($credencial->fresh())]);
    }

    private function autorizar(Request $request, Empresa $empresa): void
    {
        abort_unless($request->user('api')->tieneAccesoA($empresa), 403);
    }

    private function endpoint(string $ruta): string
    {
        return rtrim((string) config('app.url'), '/').$ruta;
    }

    /** @return list<array<string, mixed>> */
    private function proveedores(Empresa $empresa): array
    {
        $resultado = [];
        foreach ((array) config('integraciones.proveedores', []) as $clave => $p) {
            $resultado[] = [
                'clave' => $clave,
                'nombre' => $p['nombre'],
                'descripcion' => $p['descripcion'],
                'endpoint' => $this->endpoint($p['ruta']),
                'habilitado' => (bool) $empresa->{$p['requisito']},
                'requisito_texto' => $p['requisito_texto'],
            ];
        }

        return $resultado;
    }

    /** @return array<string, mixed> */
    private function credencial(CredencialIntegracion $c): array
    {
        $estado = ! $c->activo ? 'revocada' : ($c->estaVigente() ? 'activa' : 'vencida');

        return [
            'id' => $c->id,
            'proveedor' => $c->proveedor,
            'proveedor_nombre' => config("integraciones.proveedores.{$c->proveedor}.nombre", $c->proveedor),
            'nombre' => $c->nombre,
            'token_prefijo' => $c->token_prefijo,
            'estado' => $estado,
            'ultimo_uso_at' => $c->ultimo_uso_at?->toIso8601String(),
            'expira_at' => $c->expira_at?->toIso8601String(),
            'created_at' => $c->created_at?->toIso8601String(),
        ];
    }
}
