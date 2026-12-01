{{-- Reporte de pagos semanales de motorizados (Zazu). dompdf: CSS 2.1, tablas, sin flex. Colores: tokens agento-blue. --}}
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Pago semanal {{ $semana_iso }}</title>
<style>
    @page { margin: 22px 26px; }
    * { font-family: "DejaVu Sans", sans-serif; }
    body { font-size: 8px; color: #1f2937; margin: 0; }
    table { width: 100%; border-collapse: collapse; }
    .marca { font-size: 15px; font-weight: bold; color: #014693; }
    .sub { color: #6b7280; font-size: 8px; padding: 1px 0; }
    .resumen td { border: 1px solid #e5e7eb; padding: 5px 8px; width: 25%; }
    .resumen .et { font-size: 7px; color: #6b7280; text-transform: uppercase; }
    .resumen .v { font-size: 12px; font-weight: bold; }
    .matriz th { background: #014693; color: #fff; padding: 4px; font-size: 7px; text-transform: uppercase; text-align: right; }
    .matriz th.izq, .matriz td.izq { text-align: left; }
    .matriz td { padding: 3px 4px; border-bottom: 1px solid #f3f4f6; text-align: right; vertical-align: top; }
    .matriz .obs td { background: #fffbeb; }
    .matriz .totales td { background: #e6eefb; color: #001a3d; font-weight: bold; }
    .nota { color: #b45309; font-size: 7px; }
    .firmas td { width: 33%; padding-top: 34px; text-align: center; font-size: 8px; }
    .firmas .linea { border-top: 1px solid #9ca3af; margin: 0 14px; padding-top: 3px; }
</style>
</head>
<body>
<div class="marca">Pago semanal de motorizados — {{ $empresa }}</div>
<div class="sub">Semana {{ $semana }} ({{ $semana_iso }}) · Estado: <b>{{ strtoupper($estado) }}</b> · Ref. Zazu: {{ $referencia }}</div>
<div class="sub">Enviado por {{ $enviado_por ?: '—' }} · Recibido {{ $recibido ?: '—' }} · Aprobado: {{ $aprobado ?: '—' }} · Pagado: {{ $pagado ?: '—' }}@if($referencia_pago) · Ref. pago: {{ $referencia_pago }}@endif</div>
<br>

<table class="resumen">
    <tr>
        <td><div class="et">Motorizados</div><div class="v">{{ $totales['motorizados'] }} @if($totales['observados'])({{ $totales['observados'] }} obs.)@endif</div></td>
        <td><div class="et">Bruto</div><div class="v">S/ {{ number_format($totales['bruto'], 2) }}</div></td>
        <td><div class="et">Retención 4ta</div><div class="v">S/ {{ number_format($totales['retencion'], 2) }}</div></td>
        <td><div class="et">Neto a pagar (TXT · {{ $totales['validos'] }})</div><div class="v">S/ {{ number_format($totales['neto_a_pagar'], 2) }}</div></td>
    </tr>
</table>
<br>

<table class="matriz">
    <thead>
        <tr>
            <th class="izq">Motorizado</th><th>Días</th><th>Entreg.</th><th>Por días</th><th>Bonos</th><th>Adic.</th><th>Desc.</th>
            <th>Bruto</th><th>Ret. 4ta</th><th>Neto</th><th class="izq">Banco / cuenta</th><th class="izq">Estado</th>
        </tr>
    </thead>
    <tbody>
    @foreach($filas as $f)
        <tr class="{{ $f['estado'] === 'observado' ? 'obs' : '' }}">
            <td class="izq"><b>{{ $f['colaborador'] }}</b><br>DNI {{ $f['dni'] }} · Zazu: {{ $f['nombre_zazu'] }}</td>
            <td>{{ $f['dias'] }}</td>
            <td>{{ $f['entregados'] }}</td>
            <td>{{ number_format($f['monto_dias'], 2) }}</td>
            <td>{{ $f['monto_bonos'] > 0 ? number_format($f['monto_bonos'], 2) : '—' }}</td>
            <td>{{ $f['adicional'] > 0 ? number_format($f['adicional'], 2) : '—' }}</td>
            <td>{{ $f['descuento'] > 0 ? number_format($f['descuento'], 2) : '—' }}</td>
            <td>{{ number_format($f['bruto'], 2) }}</td>
            <td>{{ $f['retencion'] > 0 ? number_format($f['retencion'], 2) : '—' }}</td>
            <td><b>{{ number_format($f['neto'], 2) }}</b></td>
            <td class="izq">{{ $f['banco'] }}<br>{{ $f['cuenta'] }}</td>
            <td class="izq">{{ ucfirst($f['estado']) }}@if($f['observacion'])<br><span class="nota">{{ $f['observacion'] }}</span>@endif</td>
        </tr>
    @endforeach
        <tr class="totales">
            <td class="izq">TOTAL</td><td></td><td></td>
            <td>{{ number_format(array_sum(array_column($filas, 'monto_dias')), 2) }}</td>
            <td>{{ number_format(array_sum(array_column($filas, 'monto_bonos')), 2) }}</td>
            <td>{{ number_format(array_sum(array_column($filas, 'adicional')), 2) }}</td>
            <td>{{ number_format(array_sum(array_column($filas, 'descuento')), 2) }}</td>
            <td>{{ number_format($totales['bruto'], 2) }}</td>
            <td>{{ number_format($totales['retencion'], 2) }}</td>
            <td>{{ number_format($totales['neto'], 2) }}</td>
            <td></td><td></td>
        </tr>
    </tbody>
</table>
<p class="nota">Las líneas observadas no entran al TXT bancario ni al pago; se pagan en un envío posterior una vez corregidas.</p>

<table class="firmas">
    <tr>
        <td><div class="linea">Elaborado por</div></td>
        <td><div class="linea">Aprobado por</div></td>
        <td><div class="linea">Gerencia / Tesorería</div></td>
    </tr>
</table>
<div class="sub" style="margin-top: 10px;">Generado el {{ $generado }}</div>
</body>
</html>
