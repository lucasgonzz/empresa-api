<?php

/*
 | Conexión del asistente de empresa con ChatGPT por OAuth 2.1 (misión mcp-chatgpt-oauth, 14/12/2026).
 |
 | ChatGPT exige OAuth para conectarse a un servidor MCP y no acepta la clave Bearer de Sanctum que usa Claude.
 | Este archivo configura un servidor de autorización mínimo propio (registro dinámico de clientes, código con PKCE
 | S256, tokens opacos guardados sólo como hash) que convive con la clave de Claude sin tocarla.
 |
 | 🔴 Todas las claves tienen un valor por defecto: el deploy de empresa no toca el `.env` de cada cliente, así que
 | la conexión tiene que andar sin ninguna variable. Las variables sirven sólo para pisar el valor.
 */
return [

    /*
     | Interruptor general. Con `false` los metadatos, el registro, la autorización, el token y la administración
     | contestan 404, y un access token ya emitido deja de servir (401).
     */
    'enabled' => (bool) env('MCP_OAUTH_ENABLED', true),

    /*
     | Base pública de la instalación (issuer). Vacía = se calcula desde `users.api_url` del dueño de la instalación.
     | Es la escapatoria para un `api_url` mal cargado. Ejemplo: https://api-cliente.comerciocity.com/public
     */
    'base' => trim((string) env('MCP_OAUTH_BASE', '')),

    /*
     | Único scope que otorga el servidor (se acepta y se descarta `offline_access`).
     */
    'scope' => 'mcp',

    /*
     | Vida del código de autorización (segundos), del access token (segundos) y del refresh token (días).
     */
    'ttl_code_seg'     => 300,
    'ttl_access_seg'   => 3600,
    'ttl_refresh_dias' => 30,

    /*
     | Hosts permitidos para los `redirect_uri` de un cliente registrado (coincidencia exacta, sólo https). Hoy sólo
     | el de ChatGPT.
     */
    'redirect_hosts' => ['chatgpt.com'],

    /*
     | Rutas permitidas de un `redirect_uri` (expresiones regulares sobre el path): las dos que documenta OpenAI.
     */
    'redirect_paths' => [
        '#^/connector_platform_oauth_redirect$#',
        '#^/connector/oauth/[A-Za-z0-9_-]{1,120}$#',
    ],

    /*
     | Orígenes que pueden llamar a `api/mcp` con un access token OAuth cuando el request trae `Origin` (protección
     | contra DNS rebinding de la spec MCP). ChatGPT llama de servidor a servidor: sin Origin o con éste.
     */
    'allowed_origins' => ['https://chatgpt.com'],

    /*
     | Límite de intentos fallidos de credencial en el consentimiento (por documento + IP) y minutos de bloqueo.
     */
    'login_max_intentos' => 5,
    'login_bloqueo_min'  => 15,
];
