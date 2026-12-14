<?php

return [
    'store' => env('ASISTENTE_CUPOS_STORE'),
    // Mayor que el timeout FPM de 300 s; nunca se sostiene durante una llamada al modelo.
    'lock_ttl' => 360,
    'herramientas' => ['persona_minuto' => 30, 'persona_hora' => 300, 'negocio_minuto' => 60, 'negocio_hora' => 600],
    'escrituras' => ['persona_minuto' => 6, 'persona_hora' => 60, 'negocio_minuto' => 12, 'negocio_hora' => 120],
    'concurrencia_persona' => 1,
    'concurrencia_negocio' => 2,
    'mcp_batch' => 20,
    'mcp_bytes' => 262144,
    /*
     * Misión mcp-listas-excel (10/12/2026): topes de las tools de Excel del MCP, por clave (= por persona).
     *  - pesadas_hora: exportar con formato sistema + importar, juntos, por hora.
     *  - estados_hora: estado_exportacion + estado_importacion, juntos, por hora (una por minuto).
     *  - max_articulos_exportacion: artículos como máximo en una exportación pedida por MCP.
     *  - max_bytes_archivo: bytes como máximo del Excel a importar (20 MiB).
     *  - segundos_descarga: timeout de la descarga de un Excel por URL.
     */
    'mcp_excel' => [
        'pesadas_hora' => 10,
        'estados_hora' => 60,
        'max_articulos_exportacion' => 100000,
        'max_bytes_archivo' => 20971520,
        'segundos_descarga' => 60,
    ],
    'masivas' => [
        'tamanio' => 50,
        'pausa' => 5,
        'pendientes' => 2,
        'deadline_segundos' => 7200,
        'reconciliar_cada' => 120,
        'reconciliar_maximo' => 10,
    ],
];
