<?php

use App\Modules\Integraciones\Http\Controllers\ClasesExternasFirmeStudioController;
use App\Modules\Integraciones\Http\Controllers\CredencialesIntegracionController;
use App\Modules\Integraciones\Http\Controllers\LotesClasesExternasController;
use App\Modules\Integraciones\Http\Middleware\AutenticarIntegracion;
use Illuminate\Support\Facades\Route;

/*
| Módulo Integraciones: sistemas externos que envían datos a Agento por API. Incluido desde routes/api.php.
|
| /api/integraciones/...: recepción máquina a máquina. Sin JWT: se autentican con el token de X-Api-Key (una
|   credencial por empresa y proveedor), que determina la empresa. Todas llevan throttle. Contrato en
|   docs/integraciones/firme-studio.md.
|
| /api/empresas/{empresa}/integraciones/...: panel de Configuraciones (JWT, permiso empresas.editar + acceso a la
|   empresa): crear y revocar credenciales por pantalla, sin comandos.
|
| /api/clases-externas/...: panel (JWT) de revisión de lotes. Reutiliza los permisos nominas.* (no se crean permisos
|   nuevos): ver = nominas.ver, calcular = nominas.calcular, anular = nominas.aprobar. La tarifa por hora de cada instructora
|   ya no se carga aquí: es el salario de su remuneración «Por hora» en la ficha del colaborador.
|   NO paga: el pago de las instructoras sale del ciclo mensual de Nóminas (Ciclos y cálculos).
*/

Route::prefix('integraciones')->middleware('throttle:integraciones')->group(function () {
    Route::post('/firme-studio/clases', [ClasesExternasFirmeStudioController::class, 'store'])
        ->middleware(AutenticarIntegracion::class.':firme_studio');
});

Route::middleware('jwt')->prefix('clases-externas')->group(function () {
    Route::get('/lotes', [LotesClasesExternasController::class, 'index'])->middleware('permiso:nominas.ver');
    Route::get('/lotes/{lote}', [LotesClasesExternasController::class, 'show'])->middleware('permiso:nominas.ver');
    Route::get('/lotes/{lote}/resumen', [LotesClasesExternasController::class, 'resumen'])->middleware('permiso:nominas.ver');
    Route::post('/lotes/{lote}/calcular', [LotesClasesExternasController::class, 'calcular'])->middleware('permiso:nominas.calcular');
    Route::post('/lotes/{lote}/anular', [LotesClasesExternasController::class, 'anular'])->middleware('permiso:nominas.aprobar');
    // Confirmar a mano una clase «sin confirmar» (la instructora sí la dictó) y revertirlo; mismo permiso que recalcular.
    Route::post('/clases/{clase}/confirmar', [LotesClasesExternasController::class, 'confirmarClase'])->middleware('permiso:nominas.calcular');
    Route::delete('/clases/{clase}/confirmacion', [LotesClasesExternasController::class, 'revertirConfirmacion'])->middleware('permiso:nominas.calcular');
    // Anular el descuento (tardanza o falta) de una clase y revertirlo; mismo permiso que recalcular.
    Route::post('/clases/{clase}/anular-descuento', [LotesClasesExternasController::class, 'anularDescuento'])->middleware('permiso:nominas.calcular');
    Route::delete('/clases/{clase}/anulacion-descuento', [LotesClasesExternasController::class, 'revertirAnulacionDescuento'])->middleware('permiso:nominas.calcular');
});

Route::middleware('jwt')->prefix('empresas/{empresa}/integraciones')->group(function () {
    Route::get('/', [CredencialesIntegracionController::class, 'index'])->middleware('permiso:empresas.editar');
    Route::post('/credenciales', [CredencialesIntegracionController::class, 'store'])->middleware('permiso:empresas.editar');
    Route::post('/credenciales/{credencial}/revocar', [CredencialesIntegracionController::class, 'revocar'])->middleware('permiso:empresas.editar');
});
