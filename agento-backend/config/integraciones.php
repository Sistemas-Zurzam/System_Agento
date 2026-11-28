<?php

/*
| Módulo Integraciones: sistemas externos que envían datos a Agento por API (máquina a máquina, sin JWT).
|
| Cada empresa recibe su propia credencial (token). La empresa SIEMPRE sale de la credencial, nunca del
| cuerpo de la petición.
*/
return [
    // Peticiones por minuto y por IP al endpoint de recepción (limitador «integraciones»).
    'limite_por_minuto' => (int) env('INTEGRACIONES_POR_MINUTO', 60),

    // Tope de clases por envío (un lote mensual de un estudio pequeño queda muy por debajo).
    'max_clases_por_envio' => (int) env('INTEGRACIONES_MAX_CLASES', 1000),

    // Sistemas externos que Agento sabe recibir. Un cliente nuevo con otro sistema = una entrada más aquí, su ruta de
    // recepción y su middleware de autenticación. El panel (Configuraciones → Integraciones) lista este catálogo.
    //  - ruta: endpoint de recepción (se le da al proveedor junto con el token).
    //  - requisito: columna booleana de `empresas` que la empresa debe tener activa para usar la integración.
    'proveedores' => [
        'firme_studio' => [
            'nombre' => 'Firme Studio',
            'descripcion' => 'Clases dictadas por instructora, para pagarles por clase.',
            'ruta' => '/api/integraciones/firme-studio/clases',
            'requisito' => 'pago_por_clases_habilitado',
            'requisito_texto' => 'Activa «Pago por clases habilitado» en la ficha de la empresa.',
        ],
    ],
];
