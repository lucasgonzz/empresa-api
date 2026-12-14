<!DOCTYPE html>
{{-- Aviso del flujo OAuth del MCP de empresa (misión mcp-chatgpt-oauth, 14/12/2026): el pedido de conexión no es válido (400) o
     la página estuvo abierta demasiado tiempo (419). Mismo molde que la pantalla de consentimiento, sin formulario ni botones
     de consentimiento: no hay nada que permitir acá. Todo texto se imprime escapado. --}}
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Conectar ChatGPT con tu sistema</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 16px;
               font-family: -apple-system, "Segoe UI", Roboto, sans-serif; background: #f5f7fb; color: #101C28; }
        .tarjeta { width: 100%; max-width: 420px; background: #fff; border-radius: 16px; padding: 28px 24px;
                   box-shadow: 0 4px 24px rgba(16, 28, 40, .10); }
        .marca { font-size: 18px; font-weight: 700; letter-spacing: -.01em; margin: 0 0 18px; }
        .marca span { background: linear-gradient(90deg, #0B84F8, #3A31FC); -webkit-background-clip: text; background-clip: text;
                      -webkit-text-fill-color: transparent; color: #0B84F8; }
        h1 { font-size: 20px; line-height: 1.25; margin: 0 0 12px; }
        p { margin: 0 0 12px; line-height: 1.5; font-size: 15px; }
        .detalle { font-size: 13px; color: #5b6878; }
    </style>
</head>
<body>
<main class="tarjeta">
    <p class="marca"><span>ComercioCity</span></p>

    <h1>No se pudo continuar</h1>

    <p>{{ $mensaje }}</p>

    @if(!empty($detalle))
        <p class="detalle">{{ $detalle }}</p>
    @endif
</main>
</body>
</html>
