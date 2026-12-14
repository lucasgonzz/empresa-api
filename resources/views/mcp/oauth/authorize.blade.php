<!DOCTYPE html>
{{-- Pantalla de consentimiento del MCP de empresa para ChatGPT (misión mcp-chatgpt-oauth, 14/12/2026).
     Autónoma (sin layout, sin assets externos y sin JS): la abre ChatGPT en el navegador del comerciante para que ponga su
     número de documento y su contraseña del sistema y permita o niegue la conexión. Todo texto que viene del pedido o del
     cliente registrado se imprime escapado ({{ }}).
     El formulario no lleva `action`: se envía a la misma dirección desde la que se abrió, así funciona igual con `/public`
     (hosting compartido) que sin él.
     Paleta de marca: fondo #f5f7fb, texto #101C28, acento #0B84F8 → #3A31FC. --}}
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
        .destino { font-size: 14px; color: #5b6878; }
        label { display: block; font-size: 14px; font-weight: 600; margin: 14px 0 4px; }
        input[type=text], input[type=password] { width: 100%; padding: 10px 12px; font-size: 16px; border: 1px solid #c9d2dd;
                        border-radius: 10px; background: #fff; color: inherit; }
        input[type=text]:focus, input[type=password]:focus { outline: 2px solid #0B84F8; outline-offset: 1px; border-color: #0B84F8; }
        .error { background: #fdecec; color: #a12424; border-radius: 10px; padding: 10px 12px; margin: 0 0 14px; font-size: 14px; }
        .botones { display: flex; gap: 10px; margin-top: 22px; }
        button { flex: 1; padding: 12px; font-size: 16px; font-weight: 600; border-radius: 10px; border: 1px solid transparent; cursor: pointer; }
        .permitir { background: #0B84F8; color: #fff; }
        .permitir:hover { background: #0a73d8; }
        .negar { background: transparent; color: #101C28; border-color: #c9d2dd; }
        @media (max-width: 419px) {
            .tarjeta { padding: 22px 18px; }
            .botones { flex-direction: column-reverse; }
        }
    </style>
</head>
<body>
<main class="tarjeta">
    <p class="marca"><span>ComercioCity</span></p>

    <h1>Conectar ChatGPT con tu sistema</h1>

    <p><strong>{{ $cliente_nombre }}</strong> ({{ $host }}) quiere usar tu asistente de <strong>{{ $negocio }}</strong>.
       Va a poder consultar ventas, stock, clientes, proveedores y cuentas corrientes, y preparar cargas que vos confirmás
       según cómo tengas configurado tu asistente.</p>

    <p class="destino">Para permitirlo, ingresá con tu número de documento y tu contraseña del sistema. Al terminar, vas a volver a <strong>{{ $host }}</strong>.</p>

    @if($error)
        <p class="error" role="alert">{{ $error }}</p>
    @endif

    <form method="POST">
        @csrf
        @foreach($parametros as $nombre => $valor)
            <input type="hidden" name="{{ $nombre }}" value="{{ $valor }}">
        @endforeach

        <label for="doc_number">Número de documento</label>
        <input id="doc_number" type="text" name="doc_number" inputmode="numeric" autocapitalize="none" spellcheck="false"
               value="{{ $documento }}" autocomplete="username" required>

        <label for="password">Contraseña</label>
        <input id="password" type="password" name="password" autocomplete="current-password">

        <div class="botones">
            <button class="negar" type="submit" name="decision" value="no_permitir" formnovalidate>No permitir</button>
            <button class="permitir" type="submit" name="decision" value="permitir">Permitir</button>
        </div>
    </form>
</main>
</body>
</html>
