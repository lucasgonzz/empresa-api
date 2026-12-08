<?php

/*
|--------------------------------------------------------------------------
| Acceso a datos para tableros externos (mision api-datos-tableros, f2)
|--------------------------------------------------------------------------
|
| Limites de la API de solo lectura que consumen Power BI, Excel y Looker Studio. Se leen en cada request (no se
| cachean), asi que bajarlos en un test o en el .env surte efecto al instante.
*/
return [
    // Consultas por minuto y POR CLAVE (hosting compartido: una clave filtrada no puede tirar el servidor).
    'consultas_por_minuto' => (int) env('API_DATOS_CONSULTAS_POR_MINUTO', 120),

    // Intentos con clave invalida por minuto y por IP (freno a quien prueba claves; la IP es falsificable, el
    // limite real es la entropia de la clave y el limite por clave).
    'fallos_por_minuto' => (int) env('API_DATOS_FALLOS_POR_MINUTO', 30),

    // Filas por pagina del JSON: la que se usa sin `limite` y el maximo (se recorta).
    'limite_json' => 500,
    'limite_json_maximo' => 1000,

    // Tope de filas de un CSV (default y maximo).
    'limite_csv' => 50000,

    // El CSV se arma recorriendo el dataset de a bloques de esta cantidad de filas (con una de mas para saber si
    // quedan; por eso queda debajo de 1000: ninguna consulta pasa de 1000 filas).
    'bloque_csv' => 900,

    // Claves activas por dueño.
    'max_claves' => 10,

    // Dias que se conserva el registro de uso.
    'retencion_dias' => 90,
];
