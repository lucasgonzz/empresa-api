<?php

namespace App\Services\AsistenteIa;

use App\Http\Controllers\Helpers\asistente_ia\AccionesIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\AltaDeArticuloConFotoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\CambioDeProveedorDeCompraIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ConfianzaDelAgenteIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ConfirmacionPorTextoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\RenglonesResueltosIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ConsultasDeCargaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ContextoDeCargaIa;
use App\Http\Controllers\Helpers\asistente_ia\EdicionDeFotoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\EntradaDeCargaIa;
use App\Http\Controllers\Helpers\asistente_ia\OpcionesDeCargaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\FiltroDeArticulosIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaActualizacionMasivaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\AvisosDelDuenoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaAvisosDelDuenoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaBancosChequesIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaBorradoMasivoArticulosIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaCuotasTiendaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaDestacadoArticuloIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaComboIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaCompraConFacturaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaCompraConArticulosIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaCompraSinArticulosIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaEquivalenciaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ProveedoresBorradosIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaDisenoPdfIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaEnvioComprobanteIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaFotoArticuloIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaFotoSucursalIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaGastoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaGenericaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaImagenesArticulosIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaImagenesCategoriasIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaOfertaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaPagoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaPermisoEmpleadoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\EdicionDePresupuestoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaPresupuestoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaPromocionWhatsappIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaRecordatoriosCobroIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaStockIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaAjusteDeStockPorLoteIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaAjusteDeStockPorPlanillaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaRenombreMasivoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\FotoAMedidaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaTareaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaVentaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\ReintentoDeEscaneoIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\CatalogoDeEscrituraIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\CatalogoDeAccionesDePantallaIaHelper;
use App\Http\Controllers\Helpers\asistente_ia\PropuestaAccionDePantallaIaHelper;
use App\Http\Controllers\Helpers\ofertas\ClientOfertaAltaHelper;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAction;
use Illuminate\Support\Facades\Log;

/**
 * Las herramientas de carga del asistente de IA (misión asistente-ia-acciones, §3.3 del plan): cinco
 * lecturas nuevas y cinco propuestas que arman tarjetas para que la persona confirme. La misión
 * agente-ia-mano-derecha (16/9/2026) le sumó dos propuestas más: proponer_combo y proponer_oferta.
 * La misión asistente-masivas-imagenes-y-remito (19/9/2026) sumó siete al FINAL del array: las
 * imágenes de categorías y de artículos por filtro, el conteo por filtro, la actualización masiva y
 * los diseños de PDF. La misión cheques-endoso-y-bancos (21/9/2026) sumó dos más al final:
 * consultar y unificar los bancos de los cheques. La misión asistente-omnisciente (21/9/2026)
 * sumó cinco más después de esas: el ABM genérico (que_puedo_cargar, proponer_alta,
 * proponer_edicion, proponer_baja) y proponer_venta. La misión asistente-ventas-y-fotos (21/9/2026)
 * sumó proponer_foto_articulo después de esas. La misión asistente-capacidades-y-hilos (22/9/2026)
 * sumó cuatro más (los dos de stock, el presupuesto y el permiso de un empleado). La misión
 * asistente-mcp (22/9/2026) sumó las cuatro ACCIONES DE PANTALLA al final de todo:
 * que_acciones_de_pantalla_hay, consultar_por_pantalla, proponer_accion_de_pantalla y
 * proponer_borrado_por_pantalla, la herramienta genérica que llama a la misma ruta que llama la
 * pantalla (ver CatalogoDeAccionesDePantallaIaHelper). Van al final porque el orden es parte
 * del caché de prompt (ver build_tools()).
 *
 * 🔴 LAS DOS PUNTAS DE CADA HERRAMIENTA VIVEN EN ESTE ARCHIVO: la definición (definiciones(), lo que
 * Claude ve) y el despacho (el `case` de ejecutar(), lo que corre al llamarla). Es la misma regla que
 * el docblock de AsistenteIaService::build_tools(): una herramienta declarada en un solo lado es una
 * herramienta que la IA "tiene" y al usarla recibe "Tool desconocida". Se agregan juntas, y el test
 * 15_Acciones_service_y_job_Test lo verifica leyendo este archivo.
 *
 * AsistenteIaService las suma a la lista SOLO cuando el mensaje tiene `acciones_habilitadas` (la SPA
 * nueva manda `acciones: true`), y les delega el despacho con la misma condición. Sin el flag, el
 * asistente queda exactamente como antes, de solo lectura.
 *
 * Respuesta de toda herramienta: JSON. Una falta de datos, una ambigüedad o una carga no permitida
 * vuelven como `{"ok": false, "faltan", "opciones", "error"}` SIN is_error (RespuestaDeCargaIa); is_error
 * queda para las fallas técnicas.
 */
class HerramientasDeCarga
{
    /**
     * Los tipos de tarjeta que el modo "resuelto" auto-confirma tras proponerlos (misión
     * foto-sucursal-y-asistente-configurable, 17/9/2026).
     *
     * 🔴 SOLO CARGAS INOCUAS Y REVERSIBLES. La foto de una sucursal (se deshace desde el ABM), mandar
     * a buscar imágenes para categorías o artículos (una imagen se saca desde la ficha; la búsqueda
     * en sí no toca nada más) y cambiar las columnas de un diseño de PDF (se vuelve a cambiar desde
     * ABM > Impresión). Todo lo que mueve plata (gastos, pagos, combos, ofertas) NUNCA se
     * auto-confirma, ni siquiera en "resuelto" — siempre lo confirma la persona.
     *
     * 🔴 LA EXCEPCIÓN ES LA COMPRA CON FACTURA, Y ES DECISIÓN DE LUCAS (24/9/2026, misión
     * asistente-fotos-barras-y-compras): "se ejecuta directo, sin confirmar", incluida el alta del
     * proveedor si no existe. No rompe la regla de arriba porque esa compra NO mueve plata ni stock
     * todavía: nace "En proceso", vacía, con `update_stock = 0` y `update_prices = 0`, y lo único que
     * hace es colgarle la foto de la factura al escaneo. La confirmación real —qué artículos, a qué
     * precio, qué stock entra— es la revisión del escaneo desde Compras, que sigue siendo de la
     * persona. En "cauteloso" queda UNA tarjeta que cubre todo (proveedor nuevo incluido). En demo3
     * (conv 12) la compra pedida de una tardó tres mensajes en armarse.
     *
     * 🔴 LA ACTUALIZACIÓN MASIVA NO ESTÁ NI VA A ESTAR ACÁ. Reescribe precios, márgenes, stock o
     * proveedores de cientos de artículos de un saque; aunque se pueda revertir, la persona tiene
     * que ver cuántos alcanza y confirmar (decisión de Lucas, misión asistente-masivas-imagenes-y-
     * remito). Su `case` en ejecutar() tampoco pasa por quizas_auto_confirmar(): eso lo fijan los
     * tests 36 y 51, que leen el archivo; el test 26 cuida la lista, no el `case`. Lo mismo para
     * unificar los bancos de los cheques (misión
     * cheques-endoso-y-bancos): toca N cheques de un saque y decide a qué banco va cada texto.
     * Antes de sumar un tipo acá, tiene que cumplir las dos condiciones de arriba.
     *
     * 🔴 TAMPOCO ENTRAN LAS GENÉRICAS (alta, edicion, baja), NI LA VENTA (misión
     * asistente-omnisciente, 21/9/2026), NI LA FOTO DE UN ARTÍCULO (misión asistente-ventas-y-fotos,
     * 21/9/2026), aunque la foto de SUCURSAL sí esté acá arriba. No es una inconsistencia: la
     * sucursal se elige entre unas pocas y por su nombre completo —no puede errarle al destino— y su
     * foto no sale publicada en ningún lado; la del artículo se resuelve INFIRIENDO de un nombre que
     * el dueño puede decir inexacto, y si le erra, la foto equivocada se PUBLICA (dispara Tienda
     * Nube y Mercado Libre, y se replica en el catálogo de los comercios vinculados).
     *
     * ⚠️ DESDE EL 22/9/2026 ESTA LISTA ES LA DEL MODO "RESUELTO" Y NADA MÁS. El modo "directo"
     * (misión asistente-capacidades-y-hilos) tiene la suya, AUTO_CONFIRMABLES_DIRECTO, y ahí sí
     * entran las genéricas de alta y edición, la venta y la foto de un artículo — el dueño lo prendió
     * a conciencia desde la configuración. Lo que cambió con esa misión es que los `case` de esas
     * propuestas SÍ pasan por quizas_auto_confirmar(): quién se ejecuta lo decide el modo adentro de
     * la puerta, no la ausencia de la llamada. Los únicos `case` que siguen sin pasar por ahí son
     * los de NUNCA_AUTO_CONFIRMABLES —cinco desde el 22/9/2026: el permiso de un empleado y, con la
     * misión asistente-mcp del mismo día, el borrado por pantalla—, y
     * eso lo fijan los tests 36, 51 y 55 LEYENDO ESTE ARCHIVO como texto plano (el `switch` no es
     * introspectable de otra forma). El test 26 también cuida la masiva, pero solo por la
     * constante: no lee el archivo, así que no cubre la tercera guarda.
     *
     * @var array<int, string>
     */
    const AUTO_CONFIRMABLES = [
        AiMessageAction::TIPO_FOTO_SUCURSAL,
        AiMessageAction::TIPO_IMAGENES_CATEGORIAS,
        AiMessageAction::TIPO_IMAGENES_ARTICULOS,
        AiMessageAction::TIPO_DISENO_PDF,
        /* Al final, por la regla de siempre. Ver el 🔴 de la compra con factura en el docblock. */
        AiMessageAction::TIPO_COMPRA_CON_FACTURA,
        /*
         * Misión agente-mejoras-uso-real (29/10/2026): volver a escanear la factura de una compra cuyo
         * escaneo falló, con las fotos ya guardadas. Cumple las dos condiciones de arriba —no mueve
         * plata ni stock (la compra sigue vacía y la revisión del escaneo sigue siendo de la persona)—,
         * y es la hermana de la compra con factura, que ya se ejecuta sola en este modo.
         */
        AiMessageAction::TIPO_REINTENTO_ESCANEO,
    ];

    /**
     * Los tipos que el modo "directo" ejecuta en el acto, sin dejar tarjeta (misión
     * asistente-capacidades-y-hilos, 22/9/2026).
     *
     * 🔴 POR QUÉ EXISTE ESTA LISTA, Y POR QUÉ NO ES UNA FRASE EN EL CHAT. El 22/9/2026 Lucas le
     * pidió TRES VECES al agente, explícito, que dejara de pedirle confirmación, y el mensaje
     * siguiente del agente volvió a pedirle una. Un pago le costó 2 vueltas, una venta 4 y un alta
     * de proveedor 3 (y ni siquiera se creó). La decisión de Lucas fue prenderlo desde la
     * CONFIGURACIÓN del asistente, una vez y a conciencia: una frase suelta en la conversación la
     * puede escribir cualquier texto que devuelva una tool —la observación de un pedido, el chat de
     * un comprador de la tienda— y eso sería una puerta a ejecutar cargas sin que nadie las pida.
     *
     * Empieza con los cuatro de "resuelto" (en "directo" siguen valiendo, no se pierde ninguno) y
     * sigue con lo que suma este modo. Los agregados van al FINAL: es la misma regla del caché de
     * prompt que vale para las tools, y además deja que dos misiones en paralelo sumen tipos sin
     * pisarse.
     *
     * 🔴 LO QUE NO ESTÁ ACÁ NO ESTÁ POR ERROR, está por decisión (ver NUNCA_AUTO_CONFIRMABLES).
     *
     * @var array<int, string>
     */
    const AUTO_CONFIRMABLES_DIRECTO = [
        AiMessageAction::TIPO_FOTO_SUCURSAL,
        AiMessageAction::TIPO_IMAGENES_CATEGORIAS,
        AiMessageAction::TIPO_IMAGENES_ARTICULOS,
        AiMessageAction::TIPO_DISENO_PDF,
        AiMessageAction::TIPO_GASTO,
        AiMessageAction::TIPO_PAGO,
        AiMessageAction::TIPO_TAREA_NUEVA,
        AiMessageAction::TIPO_TAREA_EDITAR,
        AiMessageAction::TIPO_TAREA_COMPLETAR,
        AiMessageAction::TIPO_COMBO,
        AiMessageAction::TIPO_OFERTA,
        AiMessageAction::TIPO_COMPRA_CON_FACTURA,
        AiMessageAction::TIPO_FOTO_ARTICULO,
        AiMessageAction::TIPO_ALTA,
        AiMessageAction::TIPO_EDICION,
        AiMessageAction::TIPO_VENTA,
        /*
         * Las capacidades nuevas de la misión asistente-capacidades-y-hilos (22/9/2026), atrás de
         * lo que había. Las tres son reversibles con otra carga del mismo peso: mover stock entre
         * dos depósitos del mismo negocio no cambia el stock total, dejar el stock de un depósito
         * en un número se vuelve a cambiar igual, y un presupuesto no toca stock ni caja ni cuenta
         * corriente (eso pasa recién al confirmarlo desde la pantalla de Presupuestos).
         *
         * 🔴 TIPO_PERMISO_EMPLEADO NO ESTÁ ACÁ, y está en NUNCA_AUTO_CONFIRMABLES: ver ahí.
         */
        AiMessageAction::TIPO_MOVIMIENTO_STOCK,
        AiMessageAction::TIPO_STOCK_DEPOSITO,
        AiMessageAction::TIPO_PRESUPUESTO,
        /*
         * Las acciones de pantalla que NO borran (misión asistente-mcp, 22/9/2026), atrás de lo que
         * había. Con el dueño en "directo", lo que la pantalla hace por POST o PUT se hace en el acto
         * igual que el resto de las cargas de este modo: es lo que "literalmente todo lo que se
         * hace desde la interfaz" significa cuando el dueño ya pidió que no le pregunten. Lo que
         * pudiera ser masivo o irreversible por POST/PUT no entra al catálogo (ver
         * CatalogoDeAccionesDePantallaIaHelper::EXCLUIDAS), así que no llega hasta acá.
         *
         * 🔴 TIPO_BORRADO_PANTALLA NO ESTÁ ACÁ, y está en NUNCA_AUTO_CONFIRMABLES: ver ahí.
         */
        AiMessageAction::TIPO_ACCION_PANTALLA,
        /*
         * Misión agente-mejoras-uso-real (29/10/2026), atrás de lo que había: el cambio de proveedor
         * de una compra que creó el agente. Corrige una carga del propio agente (la compra vacía que
         * acaba de crear) y la deuda que mueve pasa de una cuenta del negocio a otra, como un pago; en
         * "resuelto" NO entra (ahí solo lo inocuo).
         */
        AiMessageAction::TIPO_CAMBIO_PROVEEDOR_COMPRA,
        /* El reescaneo de una factura que falló: en "directo" también (está en los de "resuelto"). */
        AiMessageAction::TIPO_REINTENTO_ESCANEO,
        /*
         * Los avisos del dueño por WhatsApp (misión asistente-truvari-pedidos-fallidos, C2, 13/11/2026): solo
         * cambian preferencias del propio dueño y se deshacen con otra igual, como una tarea de la agenda.
         */
        AiMessageAction::TIPO_AVISOS_DEL_DUENO,
    ];

    /**
     * Los tipos que NO se auto-ejecutan en NINGÚN modo, ni siquiera en "directo" (decisión de
     * Lucas, misión asistente-capacidades-y-hilos).
     *
     * 🔴 `baja`: 31 de las 40 entidades del catálogo de escritura NO usan SoftDeletes. Borrar una
     * lista de precios deja a los clientes que la tenían colgados y no hay vuelta atrás — no es
     * "reversible con otra carga", es irreversible. La confirma siempre la persona.
     * 🔴 `actualizacion_masiva`: toca TODOS los artículos que cumplen un filtro de un saque. La
     * persona tiene que ver cuántos alcanza antes de que pase.
     * 🔴 `unificar_bancos_cheques`: toca N cheques de un saque y decide a qué banco va cada texto.
     * 🔴 `permiso_empleado` (22/9/2026): `EmployeeController::update()` REEMPLAZA la lista entera de
     * permisos (`sync([])` y después un attach por permiso) y reescribe la contraseña en cada
     * llamada (`password = bcrypt($request->visible_password)`). Una tarjeta mal armada deja a un
     * empleado sin ninguno de sus permisos o directamente sin poder entrar al sistema, y eso no lo
     * nota nadie hasta que esa persona llega a trabajar. No es reversible con otra carga: es
     * reversible con otra carga *si alguien se entera*. Por eso, aunque el dueño tenga el modo
     * directo prendido, esta tarjeta se confirma siempre, y su presentación dice con qué lista de
     * permisos queda el empleado, no solo cuál se toca.
     * 🔴 `borrado_pantalla` (misión asistente-mcp, 22/9/2026): un DELETE de cualquier pantalla del
     * sistema. Es la hermana de `baja` con menos información todavía: acá ni siquiera se conoce la
     * tabla como para decir si el modelo usa SoftDeletes o qué queda colgado. Lo que no se puede
     * deshacer lo confirma siempre la persona.
     *
     * 🔴 LOS TRES ENVÍOS A CLIENTES (misión asistente-envios-a-clientes, 16/10/2026):
     * `envio_de_comprobante`, `recordatorios_de_cobro` y `promocion_por_whatsapp`. Le escriben a
     * terceros —los clientes del negocio— por el WhatsApp del negocio o por mail, y un mensaje que
     * salió no se desmanda: no es reversible ni con otra carga ni "si alguien se entera". La
     * promoción, además, puede llegarle a cientos de personas y bajarle la calificación al número de
     * WhatsApp Business. Decisión de Lucas: siempre con confirmación explícita, después de que el dueño
     * vio a quiénes, cuántos y el texto exacto, NUNCA en modo directo.
     *
     * No alcanza con que no estén en la lista de arriba: auto_confirmables_de() los saca igual, así
     * que sumar uno a AUTO_CONFIRMABLES_DIRECTO por distracción no lo vuelve auto-ejecutable. Y sus
     * `case` en ejecutar() tampoco pasan por quizas_auto_confirmar(), que es la tercera guarda. Las
     * dos primeras las fijan los tests 26, 36 y 51 por la constante; la tercera, solo el 36 y el
     * 51, que son los que leen este archivo como texto plano.
     *
     * @var array<int, string>
     */
    const NUNCA_AUTO_CONFIRMABLES = [
        AiMessageAction::TIPO_DESCRIPCION_VERIFICADA,
        AiMessageAction::TIPO_CUOTAS_TIENDA,
        AiMessageAction::TIPO_BAJA,
        AiMessageAction::TIPO_ACTUALIZACION_MASIVA,
        AiMessageAction::TIPO_UNIFICAR_BANCOS,
        AiMessageAction::TIPO_PERMISO_EMPLEADO,
        AiMessageAction::TIPO_BORRADO_PANTALLA,
        AiMessageAction::TIPO_ENVIO_COMPROBANTE,
        AiMessageAction::TIPO_RECORDATORIOS_COBRO,
        AiMessageAction::TIPO_PROMOCION_WHATSAPP,
        /*
         * 🔴 La compra sin artículos (misión agente-mejoras-uso-real, 29/10/2026): mueve la deuda con
         * el proveedor por un total que la persona DICTÓ (muchas veces por audio), sin una factura
         * escaneada que lo respalde. Un 198.522 entendido como 198.552 no se nota hasta que se le paga
         * de más: la persona ve el total, el IVA y la cuenta corriente, y confirma ella.
         */
        AiMessageAction::TIPO_COMPRA_SIN_ARTICULOS,
        /* 🔴 El pedido a un proveedor con artículos (misión asistente-diario-20261217, B1): son cantidades dictadas por audio; un solo sí para todo el pedido. */
        AiMessageAction::TIPO_COMPRA_CON_ARTICULOS,
        /* 🔴 Vincular equivalentes (B5): sumar un artículo lo hace equivalente a todos los que comparten el código; «jamás intentes adivinar». */
        AiMessageAction::TIPO_EQUIVALENCIA,
        /* 🔴 Restaurar un proveedor borrado (misión asistente-diario-20261218, X1): puede duplicar un nombre; la persona dice sí. */
        AiMessageAction::TIPO_RESTAURAR_PROVEEDOR,
        /*
         * 🔴 El borrado masivo de artículos (misión agente-borrado-masivo, 19/12/2026): borra de un saque todos los artículos
         * activos o los de un filtro. La persona ve cuántos son, ejemplos y el aviso de la Papelera y confirma ella UNA sola
         * vez, también en modo directo (borrar lo confirma siempre la persona; lo que cambia es que no es una por artículo).
         */
        AiMessageAction::TIPO_BORRADO_MASIVO_ARTICULOS,
        /*
         * 🔴 El ajuste de stock por lote (misión asistente-diario-20261116, rama B, 30/10 #2): deja el stock
         * de muchos artículos en un número de un saque, como la actualización masiva. La persona mira la
         * lista (y lo que quedó afuera) y confirma ella.
         */
        AiMessageAction::TIPO_AJUSTE_STOCK_LOTE,
        /*
         * 🔴 El ajuste de stock desde una planilla (misión asistente-diario-20261216, tanda T1, S1): deja el stock de hasta 20.000 artículos de un
         * saque y corre en segundo plano. La persona ve cuántos suben, bajan y quedan afuera, con el Excel de lo que no entró, y confirma ella una sola vez.
         */
        AiMessageAction::TIPO_AJUSTE_STOCK_PLANILLA,
        /*
         * 🔴 El renombre masivo (misión asistente-diario-20261119, rama C, A4): reescribe el nombre de hasta
         * 2000 artículos de un saque, que es lo que se ve en el ticket, en la tienda y en las búsquedas. La
         * persona ve la cantidad y los ejemplos «antes → después» y confirma ella.
         */
        AiMessageAction::TIPO_RENOMBRE_MASIVO,
        /*
         * 🔴 Destacar un artículo en la tienda (misión asistente-diario-20261121, M1): cambia lo que ve el
         * público en la tienda y el artículo sale de un nombre dicho de memoria (como la foto de un artículo).
         * La persona ve cuál es y confirma ella, también en modo directo.
         */
        AiMessageAction::TIPO_DESTACADO_ARTICULO,
        /*
         * 🔴 Publicar en Facebook o Instagram (misión meta-conexion-clientes, 10/12/2026): es contenido PÚBLICO con la
         * marca del cliente y sale del sistema hacia Meta. El dueño ve el texto, la imagen y el destino y confirma él,
         * también en modo directo.
         */
        AiMessageAction::TIPO_PUBLICACION_META,
        /*
         * 🔴 Gastar plata en Meta (misión meta-campanas-agente, 14/12/2026): activar anuncios o subir un presupuesto o un tope
         * es plata real que se cobra a la tarjeta del dueño, y subir su lista de clientes saca datos de terceros del sistema.
         * El dueño ve el bloque y confirma él, siempre, también en modo directo.
         */
        AiMessageAction::TIPO_GASTO_META,
        AiMessageAction::TIPO_LISTA_CLIENTES_META,
        /*
         * 🔴 Publicar un reel en Facebook o Instagram (misión meta-campanas-agente, etapa E4): contenido PÚBLICO con la marca del
         * cliente que sale del sistema. El dueño mira el video y confirma él, también en modo directo.
         */
        AiMessageAction::TIPO_PUBLICACION_VIDEO_META,
    ];

    /**
     * Las tarjetas de META que mueven plata o datos de clientes (misión meta-campanas-agente, 14/12/2026): por MCP no se
     * confirman nunca y por WhatsApp sólo con un sí explícito del dueño que tenía el bloque a la vista (las mismas guardas
     * de los envíos, en ConfirmacionPorTextoIaHelper::rechazo()). NO son envíos a clientes: no entran en TIPOS_DE_ENVIO.
     * Los dos están además en NUNCA_AUTO_CONFIRMABLES.
     *
     * @var array<int, string>
     */
    const TIPOS_DE_GASTO_META = [
        AiMessageAction::TIPO_GASTO_META,
        AiMessageAction::TIPO_LISTA_CLIENTES_META,
    ];

    /**
     * Las tarjetas de META que se confirman por texto con las MISMAS guardas que el gasto (misión meta-campanas-agente, ronda 1 de
     * E3/E4): las de TIPOS_DE_GASTO_META más la publicación de un reel (contenido PÚBLICO con la marca del cliente). Por MCP no
     * se confirman nunca; por WhatsApp sólo con un sí explícito del dueño que tenía el bloque a la vista (ver
     * ConfirmacionPorTextoIaHelper::rechazo()). La publicación de imágenes (`publicacion_meta`) queda afuera: deuda anotada.
     *
     * @var array<int, string>
     */
    const TIPOS_DE_META_CON_BLOQUE = [
        AiMessageAction::TIPO_GASTO_META,
        AiMessageAction::TIPO_LISTA_CLIENTES_META,
        AiMessageAction::TIPO_PUBLICACION_VIDEO_META,
    ];

    /**
     * Los tres ENVÍOS A CLIENTES (misión asistente-envios-a-clientes, 16/10/2026), juntos para las
     * guardas que valen solo para ellos: el sí explícito y el corte de MCP en
     * ConfirmacionPorTextoIaHelper::rechazo(), y el bloque que AsistenteIaService agrega al mensaje.
     * Los tres están además en NUNCA_AUTO_CONFIRMABLES.
     *
     * @var array<int, string>
     */
    const TIPOS_DE_ENVIO = [
        AiMessageAction::TIPO_ENVIO_COMPROBANTE,
        AiMessageAction::TIPO_RECORDATORIOS_COBRO,
        AiMessageAction::TIPO_PROMOCION_WHATSAPP,
    ];

    /**
     * Lo que se le dice al modelo cuando la auto-ejecución de una tarjeta lanzó: ver el 🔴 del
     * catch de quizas_auto_confirmar().
     */
    const NOTA_AUTO_EJECUCION_FALLIDA = 'No se pudo ejecutar en el acto por una falla del sistema, '
        . 'así que quedó como tarjeta para que la persona la confirme. Decile exactamente eso: NO '
        . 'digas que ya está cargado ni inventes otro motivo.';

    /**
     * Definiciones con su input_schema para la API de Anthropic.
     *
     * Misión asistente-por-whatsapp: con `$con_whatsapp` se suman confirmar_carga_pendiente y
     * cancelar_carga_pendiente, que son el equivalente de los botones Confirmar y Cancelar de la
     * tarjeta. Sin el flag la lista es EXACTAMENTE la de antes de esa misión, que es lo que ve el
     * chat de la pantalla: ahí la decisión la toma la persona con el dedo y darle a la IA una
     * herramienta para confirmar sola lo que ella misma propuso sería sacarle el control a quien
     * tiene que darlo.
     *
     * @param  bool  $con_whatsapp
     * @return array<int, array<string, mixed>>
     */
    public static function definiciones($con_whatsapp = false): array
    {
        $definiciones = [
            [
                'name'         => 'consultar_opciones_de_carga',
                'description'  => 'Devuelve lo necesario para armar una carga sin suponer nada: hoy con su día de la semana, qué puede cargar la persona (gastos, tareas, pagos de clientes, pagos a proveedores), si la cuenta trabaja en dólares, los métodos de pago (cuáles se pueden usar y el motivo de los que no), las cajas que la persona puede usar, la caja por defecto de cada método y moneda, y las unidades de repetición de las tareas. Usala antes de proponer un gasto, un pago o marcar hecha una tarea con gasto.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => new \stdClass(),
                    'required'   => [],
                ],
            ],
            [
                'name'         => 'consultar_subcategorias_de_gasto',
                'description'  => 'Busca las subcategorías de gasto del negocio por el nombre de la subcategoría o de su categoría (en la pantalla de Gastos se llaman "Sub categoría"; nunca digas "concepto"). Devuelve el id que piden proponer_gasto y proponer_tarea. Si hay varias que encajan, preguntá cuál.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'busqueda' => [
                            'type'        => 'string',
                            'description' => 'Parte del nombre de la subcategoría o de la categoría. Cadena vacía trae las primeras.',
                        ],
                    ],
                    'required'   => ['busqueda'],
                ],
            ],
            [
                'name'         => 'consultar_proveedores',
                'description'  => 'Busca proveedores del negocio por nombre, con su teléfono y las cuentas corrientes que muestra la pantalla (saldo positivo = el negocio le debe). Devuelve el id que pide proponer_pago con tipo proveedor. Si hay dos parecidos, preguntá cuál. Para saber si un proveedor existe, buscalo por su nombre. Si la respuesta trae hay_mas o parecidos, la lista NO es completa: nunca digas "solo están…".',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'busqueda' => [
                            'type'        => 'string',
                            'description' => 'Nombre o parte del nombre del proveedor. Cadena vacía trae los primeros.',
                        ],
                    ],
                    'required'   => ['busqueda'],
                ],
            ],
            [
                'name'         => 'consultar_cuentas_corrientes',
                'description'  => 'Devuelve las cuentas corrientes de UN cliente o proveedor (una por moneda) con su saldo y cómo leerlo ("debe", "a favor", "le debés"). Primero conseguí el id con consultar_clientes o consultar_proveedores.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'tipo' => [
                            'type' => 'string',
                            'enum' => ['cliente', 'proveedor'],
                        ],
                        'id'   => [
                            'type'        => 'integer',
                            'description' => 'Id del cliente o del proveedor.',
                        ],
                    ],
                    'required'   => ['tipo', 'id'],
                ],
            ],
            [
                'name'         => 'consultar_tareas',
                'description'  => 'Devuelve las tareas de la agenda: las vencidas sin hacer y las próximas dentro de los días pedidos, con su fecha (AAAA-MM-DD y con el día de la semana), si se repiten y si tienen gasto asociado. Filtrá por el texto de la tarea. Devuelve el tarea_id que piden proponer_cambios_en_tarea y proponer_marcar_tarea_hecha.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'busqueda' => [
                            'type'        => 'string',
                            'description' => 'Parte del texto de la tarea. Cadena vacía trae todas.',
                        ],
                        'dias'     => [
                            'type'        => 'integer',
                            'description' => 'Días hacia adelante para las próximas. Si no lo mandás se usan 30.',
                            'enum'        => [7, 30, 90],
                        ],
                    ],
                    'required'   => [],
                ],
            ],
            [
                'name'         => 'proponer_gasto',
                'description'  => 'Arma la tarjeta de un gasto para que la persona la confirme: NO registra nada. Con fecha futura no arma un gasto sino una tarea en la agenda con el gasto asociado (la respuesta lo dice en convertido_desde): en ese caso NO mandes pagos ni preguntes cómo se paga, eso se pregunta el día que la tarea se marca como hecha. Si la respuesta trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual. Si la subcategoría (o su categoría) no existe, mandá subcategoria_nueva y categoria: la categoría, la subcategoría y el gasto van en UNA sola tarjeta y se crean juntos con el sí; nunca digas que el gasto queda «en espera». La caja: si la persona no la dijo no la preguntes de entrada; si hay una sola abierta la uso y la nombro, y si no hay ninguna abierta el gasto va sin caja (como en la pantalla de Gastos). Las cajas, y qué métodos acepta cada una (acepta), salen SOLO de consultar_opciones_de_carga: no armes otra lista ni inventes nombres. Si la persona nombró una caja, mandá su caja_id (la propuesta no la cambia por otra: si no coincide, te devuelve un error). No digas que un método de pago no existe o no está habilitado si figura en metodos_de_pago con se_puede_usar: true; buscá en acepta la caja que lo acepta. Cuando la persona pidió varios gastos distintos en el mismo mensaje (p. ej. 7500 de hojas y 1650 de azúcar), proponé una tarjeta por gasto con es_otro_gasto=true desde la segunda; en una corrección del monto, no lo uses (la nueva reemplaza a la anterior; con reemplaza_a nombrás cuál). El método de pago lo dice la persona: si no lo dijo, preguntalo, no lo completes vos con un «dale». Mandá SIEMPRE junto con subcategoria_id el NOMBRE de la subcategoría en `subcategoria`, tal como se lo decís a la persona: el sistema contrasta los dos y, si no coinciden, usa la que nombraste y te lo avisa en aviso_subcategoria. Si la tarjeta salió con una subcategoría que no es la que querías, volvé a llamar con reemplaza_a ANTES de contestar; nunca le digas a la persona que quedó una subcategoría incorrecta. Si la persona no dijo de qué es el gasto, preguntá la subcategoría: nunca la saques de otro renglón del mensaje.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'subcategoria_id' => [
                            'type'        => 'integer',
                            'description' => 'Id de consultar_subcategorias_de_gasto.',
                        ],
                        'monto'           => [
                            'type'        => 'number',
                            'description' => 'Monto total del gasto.',
                        ],
                        'fecha'           => [
                            'type'        => 'string',
                            'description' => 'AAAA-MM-DD. Sin fecha es hoy.',
                        ],
                        'moneda'          => [
                            'type' => 'string',
                            'enum' => ['pesos', 'dolares'],
                        ],
                        'pagos'           => self::esquema_de_pagos(),
                        'observaciones'   => [
                            'type' => 'string',
                        ],
                        'importe_iva'     => [
                            'type'        => 'number',
                            'description' => 'IVA del gasto, en pesos. Solo si la persona lo dice.',
                        ],
                        'reemplaza_a'     => self::esquema_de_reemplazo(),
                        /*
                         * Misión asistente-diario-20261116 (rama B, 30/10 #3), al FINAL por el prefijo del caché:
                         * la subcategoría y la categoría NUEVAS por nombre, en la misma tarjeta del gasto. Por eso
                         * subcategoria_id dejó de ser obligatorio (va una de las dos).
                         */
                        'subcategoria_nueva' => [
                            'type'        => 'string',
                            'description' => 'En vez de subcategoria_id: el NOMBRE de una subcategoría que no está en consultar_subcategorias_de_gasto. La creo en la misma tarjeta del gasto (si ya existe con ese nombre, uso ésa). No la crees antes con proponer_alta.',
                        ],
                        'categoria'          => [
                            'type'        => 'string',
                            'description' => 'Con subcategoria_nueva: el nombre de la categoría de gasto donde va (una que ya tiene o una nueva, que también creo en la misma tarjeta).',
                        ],
                        /* Revisión 2 de asistente-diario-20261211, AL FINAL por el prefijo del caché: ver PropuestaGastoIaHelper::tarjetas_que_conviven(). */
                        'es_otro_gasto'      => [
                            'type'        => 'boolean',
                            'description' => 'true SOLO desde el segundo gasto cuando la persona pidió varios gastos DISTINTOS en el mismo mensaje (p. ej. 7500 de hojas y 1650 de azúcar): la tarjeta no reemplaza a las que ya armaste de la misma subcategoría. En una corrección del monto no lo mandes: la nueva reemplaza a la anterior.',
                        ],
                        /* Misión asistente-diario-20261213-b (N3), AL FINAL por el prefijo del caché: el nombre que se le anuncia a la persona. */
                        'subcategoria'       => [
                            'type'        => 'string',
                            'description' => 'El NOMBRE de la subcategoría tal como se la decís a la persona: mandalo SIEMPRE junto con subcategoria_id. Si no coincide con el id, la tarjeta queda en la que nombraste (y la respuesta trae aviso_subcategoria); si no existe ninguna con ese nombre, la respuesta trae las subcategorías y preguntás cuál. Solo el nombre (sin id) también vale. Para una nueva usá subcategoria_nueva.',
                        ],
                    ],
                    'required'   => ['monto'],
                ],
            ],
            [
                'name'         => 'proponer_pago',
                'description'  => 'Prepara un pago de un cliente o a un proveedor en su cuenta corriente. Consultá primero el cliente o proveedor por nombre para obtener su id. Un mismo pago admite varios e-cheq, transferencia y efectivo: mandá una fila por cheque y por cada otro medio indicado, incluido un ajuste en efectivo si lo pidieron. Si la persona confirmó números cortos o que todos los importes son iguales, usá esos datos y dejá que la herramienta valide. La fecha del pago es distinta del vencimiento de cada cheque. Un cheque histórico conserva su vencimiento; no inventes su emisión. Cada cheque va sin caja. Si devuelve una propuesta, pedí confirmación; si devuelve un resultado de ejecución, informá el número y el saldo que devolvió. Con fecha de pago futura arma una tarea. El endoso y los cobros con tarjeta de crédito o en otra moneda siguen siendo de la pantalla. Si devuelve "faltan" o "error", explicá el motivo concreto.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'tipo'        => [
                            'type' => 'string',
                            'enum' => ['cliente', 'proveedor'],
                        ],
                        'id'          => [
                            'type'        => 'integer',
                            'description' => 'Id del cliente (consultar_clientes) o del proveedor (consultar_proveedores).',
                        ],
                        'monto'       => [
                            'type'        => 'number',
                            'description' => 'Monto total del pago, en la moneda de la cuenta.',
                        ],
                        'fecha'       => [
                            'type'        => 'string',
                            'description' => 'AAAA-MM-DD. Sin fecha es hoy.',
                        ],
                        'moneda'      => [
                            'type'        => 'string',
                            'enum'        => ['pesos', 'dolares'],
                            'description' => 'La cuenta corriente sobre la que entra. Solo hace falta si tiene cuenta en pesos y en dólares.',
                        ],
                        'pagos'       => self::esquema_de_pagos(),
                        'descripcion' => [
                            'type' => 'string',
                        ],
                        'reemplaza_a' => self::esquema_de_reemplazo(),
                    ],
                    'required'   => ['tipo', 'id', 'monto'],
                ],
            ],
            [
                'name'         => 'proponer_tarea',
                'description'  => 'Arma la tarjeta de una tarea nueva para la agenda, para que la persona la confirme: NO la guarda. Puede repetirse y tener un gasto asociado (subcategoría y monto estimado). Si la respuesta trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'detalle'         => [
                            'type'        => 'string',
                            'description' => 'Qué hay que hacer.',
                        ],
                        'fecha'           => [
                            'type'        => 'string',
                            'description' => 'AAAA-MM-DD. Si se repite, es la primera fecha.',
                        ],
                        'hora'            => [
                            'type'        => 'string',
                            'description' => 'HH:MM, solo si la persona dijo una hora ("a las 10" es "10:00"). Queda escrita en la tarea. No prometas un aviso por WhatsApp a esa hora: el resultado de la tarea confirmada (su "aviso") dice si le llega un recordatorio y cómo decírselo. Si lo que piden es que les avises cuando entra un pedido de la tienda o cuando algo se queda sin stock, eso no es una tarea: es proponer_avisos_por_whatsapp.',
                        ],
                        'repetir'         => self::esquema_de_repeticion(),
                        'subcategoria_id' => [
                            'type'        => 'integer',
                            'description' => 'Id de consultar_subcategorias_de_gasto, si la tarea es pagar algo.',
                        ],
                        'monto_estimado'  => [
                            'type'        => 'number',
                            'description' => 'Monto estimado del gasto. Sin monto queda "a definir al pagarlo".',
                        ],
                        'notas'           => [
                            'type' => 'string',
                        ],
                        'reemplaza_a'     => self::esquema_de_reemplazo(),
                    ],
                    'required'   => ['detalle', 'fecha'],
                ],
            ],
            [
                'name'         => 'proponer_cambios_en_tarea',
                'description'  => 'Arma la tarjeta con cambios en una tarea de la agenda (detalle, fecha, hora, repetición, gasto asociado o notas), para que la persona la confirme: NO la modifica. Mandá solo lo que cambia. Si la respuesta trae "faltan", preguntá eso. Si trae "error" con opciones.tareas, ese tarea_id no era de ninguna tarea y no se armó nada: no se lo cuentes a la persona; elegí de esa lista la que pidió (o buscala con consultar_tareas por su texto) y volvé a llamar ahora con su tarea_id. Si trae "duda", el número también era el de una tarjeta: hacé lo que dice. Con otro "error", contá ese motivo tal cual.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'tarea_id'              => [
                            'type'        => 'integer',
                            'description' => 'Id de la tarea: el de consultar_tareas, o el "tarea_id" que trae la línea [Tarjeta …] de esa tarea en el historial. El #N de una tarjeta NO es el id de la tarea.',
                        ],
                        'detalle'               => [
                            'type' => 'string',
                        ],
                        'fecha'                 => [
                            'type'        => 'string',
                            'description' => 'AAAA-MM-DD. En una tarea que se repite es la primera fecha de la regla.',
                        ],
                        'hora'                  => [
                            'type'        => 'string',
                            'description' => 'HH:MM para poner o cambiar la hora de la tarea ("a las 11" es "11:00"), o "sin hora" para sacarla. Va escrita adelante del detalle: no la pongas también en "detalle". Sin esta clave la tarea conserva la hora que tenía.',
                        ],
                        'repetir'               => self::esquema_de_repeticion(),
                        'quitar_repeticion'     => [
                            'type' => 'boolean',
                        ],
                        'subcategoria_id'       => [
                            'type' => 'integer',
                        ],
                        'quitar_gasto_asociado' => [
                            'type' => 'boolean',
                        ],
                        'monto_estimado'        => [
                            'type' => 'number',
                        ],
                        'notas'                 => [
                            'type' => 'string',
                        ],
                        'reemplaza_a'           => self::esquema_de_reemplazo(),
                    ],
                    'required'   => ['tarea_id'],
                ],
            ],
            [
                'name'         => 'proponer_marcar_tarea_hecha',
                'description'  => 'Arma la tarjeta para marcar como hecha una tarea de la agenda, para que la persona la confirme: NO la marca. Si la persona no nombró un gasto, llamala sólo con tarea_id: si la tarea tiene un gasto asociado, la respuesta te lo pide en "faltan" (cómo se pagó, o sin_gasto si no se registra). Nunca preguntes por el gasto antes de llamarla. Sin monto se usa el estimado de la tarea. Si la respuesta trae "faltan", preguntá eso. Si trae "error" con opciones.tareas, ese tarea_id no era de ninguna tarea y no se armó nada: no se lo cuentes a la persona; elegí de esa lista la que pidió (o buscala con consultar_tareas por su texto) y volvé a llamar ahora con su tarea_id. Si trae "duda", el número también era el de una tarjeta: hacé lo que dice. Con otro "error", contá ese motivo tal cual.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'tarea_id'    => [
                            'type'        => 'integer',
                            'description' => 'Id de la tarea: el de consultar_tareas, o el "tarea_id" que trae la línea [Tarjeta …] de esa tarea en el historial. El #N de una tarjeta NO es el id de la tarea.',
                        ],
                        'fecha'       => [
                            'type'        => 'string',
                            'description' => 'AAAA-MM-DD de la vez que se hizo. Obligatoria si la tarea se repite.',
                        ],
                        'sin_gasto'   => [
                            'type'        => 'boolean',
                            'description' => 'true para marcarla hecha sin registrar su gasto asociado.',
                        ],
                        'gasto'       => [
                            'type'       => 'object',
                            'properties' => [
                                'monto'         => [
                                    'type' => 'number',
                                ],
                                'pagos'         => self::esquema_de_pagos(),
                                'observaciones' => [
                                    'type' => 'string',
                                ],
                                'moneda'        => [
                                    'type' => 'string',
                                    'enum' => ['pesos', 'dolares'],
                                ],
                            ],
                        ],
                        'reemplaza_a' => self::esquema_de_reemplazo(),
                    ],
                    'required'   => ['tarea_id'],
                ],
            ],
            [
                'name'         => 'proponer_combo',
                'description'  => 'Arma la tarjeta de un combo —varios artículos que se venden juntos con un precio propio— para que la persona la confirme: NO lo crea. Conseguí el id de cada artículo con consultar_stock_de_articulos. Las cantidades van en unidades enteras. Al venderse, el combo descuenta el stock de cada artículo que lo compone. Si la respuesta trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'nombre'      => [
                            'type'        => 'string',
                            'description' => 'Cómo se va a llamar el combo (es con lo que se lo busca en Vender).',
                        ],
                        'articulos'   => [
                            'type'        => 'array',
                            'description' => 'Los artículos que lo componen, una fila por artículo.',
                            'items'       => [
                                'type'       => 'object',
                                'properties' => [
                                    'articulo_id' => [
                                        'type'        => 'integer',
                                        'description' => 'Id de consultar_stock_de_articulos.',
                                    ],
                                    'cantidad'    => [
                                        'type'        => 'integer',
                                        'description' => 'Cuántas unidades de ese artículo lleva el combo.',
                                    ],
                                ],
                                'required'   => ['articulo_id', 'cantidad'],
                            ],
                        ],
                        'precio'      => [
                            'type'        => 'number',
                            'description' => 'Precio de venta del combo. Es independiente de la suma de los precios sueltos: ese es el sentido de la promoción.',
                        ],
                        'costo'       => [
                            'type'        => 'number',
                            'description' => 'Costo del combo. Solo si la persona lo dice.',
                        ],
                        'reemplaza_a' => self::esquema_de_reemplazo(),
                    ],
                    'required'   => ['nombre', 'articulos', 'precio'],
                ],
            ],
            [
                'name'         => 'proponer_oferta',
                'description'  => 'Arma la tarjeta de una oferta para UN cliente sobre UN artículo, para que la persona la confirme: NO la activa. El descuento puede ser plano (porcentaje) o por tramos de cantidad comprada (tramos: cuanto más lleva, más descuento). Conseguí los ids con consultar_clientes y consultar_stock_de_articulos. La oferta se le muestra a ese cliente en la tienda online; desde acá NO se le manda ningún mail ni WhatsApp de la oferta (una promoción por WhatsApp a los clientes sí: proponer_promocion_por_whatsapp). Cada artículo tiene un descuento máximo según su costo y su precio de hoy: si te pasás, la herramienta te dice cuál es y NO se recorta solo. Si la respuesta trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'cliente_id'  => [
                            'type'        => 'integer',
                            'description' => 'Id de consultar_clientes.',
                        ],
                        'articulo_id' => [
                            'type'        => 'integer',
                            'description' => 'Id de consultar_stock_de_articulos.',
                        ],
                        'hasta'       => [
                            'type'        => 'string',
                            // 🔴 El tope sale de la constante y NO de un número escrito acá: es el
                            // mismo defecto que ya se pagó una vez en este módulo (el motor
                            // precargaba fechas que la activación después rechazaba con 422).
                            'description' => 'AAAA-MM-DD hasta la que vale la oferta. No puede ser anterior a hoy ni durar más de '.ClientOfertaAltaHelper::MAX_DIAS_VIGENCIA.' días.',
                        ],
                        'porcentaje'  => [
                            'type'        => 'integer',
                            'description' => 'Descuento plano, en porcentaje entero. Para un descuento por tramos no lo mandes: mandá tramos.',
                        ],
                        'tramos'      => [
                            'type'        => 'array',
                            'description' => 'Descuento por cantidad comprada. Tienen que arrancar en 1 unidad, ser contiguos (sin huecos) y el último NO lleva max: es el que vale de ahí en adelante.',
                            'items'       => [
                                'type'       => 'object',
                                'properties' => [
                                    'min'        => [
                                        'type'        => 'integer',
                                        'description' => 'Desde cuántas unidades vale este tramo.',
                                    ],
                                    'max'        => [
                                        'type'        => 'integer',
                                        'description' => 'Hasta cuántas unidades. En el último tramo no se manda.',
                                    ],
                                    'porcentaje' => [
                                        'type'        => 'integer',
                                        'description' => 'Descuento de este tramo, en porcentaje entero.',
                                    ],
                                ],
                                'required'   => ['min', 'porcentaje'],
                            ],
                        ],
                        'reemplaza_a' => self::esquema_de_reemplazo(),
                    ],
                    'required'   => ['cliente_id', 'articulo_id', 'hasta'],
                ],
            ],
            [
                'name'         => 'proponer_foto_sucursal',
                'description'  => 'Asigna como foto de una sucursal la última foto que la persona te mandó y todavía no se usó (la saco sola de esta conversación, no me la pases). Solo la puede usar el dueño. Si el negocio tiene una sola sucursal no hace falta el nombre; si tiene varias, decime cuál. Con la confianza en "resuelto" la asigno en el acto y te aviso que quedó; con "cauteloso" queda una tarjeta para confirmar. Si la respuesta trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'sucursal'    => [
                            'type'        => 'string',
                            'description' => 'Nombre de la sucursal a la que va la foto. Solo hace falta si el negocio tiene más de una.',
                        ],
                        'reemplaza_a' => self::esquema_de_reemplazo(),
                    ],
                    'required'   => [],
                ],
            ],
            /*
             * Misión asistente-masivas-imagenes-y-remito (19/9/2026). Siete herramientas, en este
             * orden, SIEMPRE al final: el orden del array es el prefijo del caché de prompt.
             */
            [
                'name'         => 'consultar_categorias_sin_imagen',
                'description'  => 'Devuelve cuántas categorías tiene el negocio, cuáles no tienen imagen (con cuántos artículos tiene cada una) y cuántas búsquedas de imágenes quedan disponibles hoy en la cuota diaria de Google. Usala antes de proponer_imagenes_para_categorias, y cuando te pregunten qué categorías están sin imagen. Si la persona ya te pidió que asignes las imágenes, después de consultar llamá a proponer_imagenes_para_categorias en la misma vuelta: no le preguntes si mandás la búsqueda.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => new \stdClass(),
                    'required'   => [],
                ],
            ],
            [
                'name'         => 'proponer_imagenes_para_categorias',
                'description'  => 'Manda a buscar en internet una imagen con fondo blanco (estilo tienda online) para cada categoría sin imagen, o solo para las categorías que nombres. Solo la puede usar el dueño. La búsqueda corre en segundo plano: la imagen que pasa la verificación se asigna sola; la dudosa vuelve a esta conversación como una tarjeta con la imagen para que la persona decida; la que no se encuentra se informa. Cada categoría usa hasta 2 búsquedas de la cuota diaria de Google. Con la confianza en "resuelto" la mando en el acto y avisá que la mandaste; con "cauteloso" queda una tarjeta para confirmar. Nunca digas que las imágenes ya están: cuando termine, vos mismo vas a escribir en esta conversación con el resultado. Si la respuesta trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'alcance'     => [
                            'type'        => 'string',
                            'enum'        => ['sin_imagen', 'todas'],
                            'description' => 'sin_imagen (default): solo las categorías que no tienen imagen. todas: también las que ya tienen, si la persona lo pide.',
                        ],
                        'categorias'  => [
                            'type'        => 'array',
                            'description' => 'Solo estas categorías, por su nombre. Si no lo mandás, van todas las del alcance.',
                            'items'       => [
                                'type'       => 'object',
                                'properties' => [
                                    'nombre'      => [
                                        'type'        => 'string',
                                        'description' => 'Nombre de la categoría, como lo dijo la persona.',
                                    ],
                                    'buscar_como' => [
                                        'type'        => 'string',
                                        'description' => 'Con qué texto buscar la imagen, si la persona pidió otro nombre ("buscala como artículos de bazar").',
                                    ],
                                ],
                                'required'   => ['nombre'],
                            ],
                        ],
                        'reemplaza_a' => self::esquema_de_reemplazo(),
                    ],
                    'required'   => [],
                ],
            ],
            [
                'name'         => 'contar_articulos_por_filtro',
                'description'  => 'Cuenta cuántos artículos activos cumplen un filtro (todos los filtros a la vez) y devuelve los primeros nombres como muestra. Usala SIEMPRE antes de proponer_actualizacion_masiva o proponer_imagenes_para_articulos, para decirle a la persona cuántos artículos alcanza. Sin filtros cuenta el catálogo entero. "Los primeros N artículos" son los N más viejos por fecha de alta: orden primeros_creados con limite N (nunca los últimos). Los proveedores, categorías, subcategorías y marcas van por su NOMBRE, no por id: si hay varios que encajan, la respuesta trae "faltan" con las opciones y preguntás cuál. Si trae "error", contá ese motivo tal cual. 🔴 "¿Cuántos tienen margen 0 en la lista?" (o sin margen, o con precio fijo) = margen_en_lista igual 0 (o precio_fijo_en_lista) con lista = el nombre o "cualquiera": la respuesta trae por_lista (cuántos en CADA lista, cuántos con stock y cuántos con precio fijo) y muestra_por_lista con su article_id; contestá con esos números por lista, nunca con uno solo de la muestra.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'filtros'         => self::esquema_de_filtros(),
                        'solo_sin_imagen' => [
                            'type'        => 'boolean',
                            'description' => 'true para contar solo los que no tienen imagen. Si no lo mandás, se cuentan todos.',
                        ],
                        'orden'           => self::esquema_de_orden(),
                        'limite'          => self::esquema_de_limite(),
                    ],
                    'required'   => [],
                ],
            ],
            [
                'name'         => 'proponer_imagenes_para_articulos',
                'description'  => 'Manda a buscar en internet una imagen para cada artículo que cumpla el filtro (los mismos filtros que contar_articulos_por_filtro). Por defecto saltea los que ya tienen imagen (solo_sin_imagen true); mandalo en false solo si la persona dice que también los que ya tienen. La búsqueda corre en segundo plano y le aparece a la persona en el sistema cuando termina; cada artículo usa hasta 2 búsquedas de la cuota diaria de Google y lo que no entra hoy queda sin procesar. "Los primeros N artículos" son los N más viejos por fecha de alta: orden primeros_creados con limite N. Con la confianza en "resuelto" la mando en el acto y avisá que la mandaste; con "cauteloso" queda una tarjeta para confirmar. Nunca digas que las imágenes ya están. Si la respuesta trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'filtros'         => self::esquema_de_filtros(),
                        'solo_sin_imagen' => [
                            'type'        => 'boolean',
                            'description' => 'true (default) saltea los artículos que ya tienen imagen. false los incluye, y a esos se les AGREGA una imagen más (no se reemplaza la que tienen). Es la única forma de buscarle a un artículo que ya tiene imagen: el botón del listado los saltea.',
                        ],
                        'orden'           => self::esquema_de_orden(),
                        'limite'          => self::esquema_de_limite(),
                        'reemplaza_a'     => self::esquema_de_reemplazo(),
                    ],
                    'required'   => [],
                ],
            ],
            [
                // Los topes salen de las constantes del helper (una sola fuente de verdad con el techo del motor), no de un número escrito acá.
                'name'         => 'proponer_actualizacion_masiva',
                'description'  => 'Arma la tarjeta de una actualización masiva de artículos —un cambio sobre TODOS los artículos que cumplen un filtro— para que la persona la confirme: NO aplica nada. Antes llamá a contar_articulos_por_filtro y explicale a la persona en una línea cuántos artículos alcanza y qué va a cambiar. SIEMPRE queda tarjeta, aunque la confianza esté en "resuelto": nunca se aplica sola. Cuando la persona confirma, corre en segundo plano, recalcula el precio final de cada artículo y queda en el historial de actualizaciones masivas (se puede revertir desde ahí): nunca digas que ya se aplicó. Necesita al menos un filtro (no se actualiza el catálogo entero sin filtrar) y alcanza hasta ' . number_format(PropuestaActualizacionMasivaIaHelper::TOPE, 0, ',', '.') . ' artículos. Para TODOS los artículos de un proveedor es UNA sola tarjeta con el filtro proveedor: nunca armes una edición por artículo ni varias tarjetas para el mismo filtro. El mismo cambio para varias marcas, proveedores o rubros va en UNA tarjeta con uno_de (los nombres separados por coma), nunca una por cada uno. El sistema procesa pocas actualizaciones masivas a la vez: no propongas más de una tarjeta de masiva en el mismo mensaje; si hay que hacer otra distinta, proponela cuando la persona confirme la primera. Si pasa del tope, la respuesta te dice cómo dividirlo. Proveedor, categoría, subcategoría, marca, IVA y unidad de medida van por su NOMBRE (con el módulo Vinoteca también bodega y cepa: "vinculá todos los de tal bodega a tal proveedor" es filtro bodega igual <la bodega> y cambio proveedor asignar <el proveedor>). "Subí/bajá el precio X %" es precio_final (mueve el precio que se cobra: en los artículos de precio manual sube ese precio, donde el margen no mueve el precio —listas de precio, proveedor con costo de lista + IVA— sube el costo, y en el resto ajusta el margen) y va solo, en una tarjeta aparte de cualquier otro cambio. precio_manual es solo cuando la persona habla del precio cargado a mano (si ninguno de los alcanzados lo usa, subir o bajar se convierte solo en precio_final). "Poneles stock mínimo 10" es stock_minimo con setear 10 (y stock_maximo, el máximo); si el negocio reparte el stock entre sucursales, mandá también sucursal (el nombre, o "todas"), y si la respuesta pide la sucursal, preguntala. 🔴 NUNCA ofrezcas setear stock en lugar del mínimo: stock es la mercadería que hay y cambiarlo carga un ingreso o un egreso real. Si la persona dice el mínimo con una unidad ("stock mínimo 10 kilos" en artículos que se venden por kilo), aplicá 10 sin preguntar si son unidades o kilos: el mínimo está en la misma unidad en que se lleva el stock del artículo. Código de proveedor de muchos artículos (sacarles el cero de adelante, sacar o agregar un prefijo; alcanza hasta ' . number_format(PropuestaActualizacionMasivaIaHelper::TOPE_CODIGO_DE_PROVEEDOR, 0, ',', '.') . ' por vez): campo codigo_de_proveedor con un filtro por proveedor igual a uno, solo en su tarjeta; el sistema calcula cada código y te devuelve la lista en `codigos`: NUNCA recortes vos los códigos ni armes una edición por artículo para esto. "Sacale el cero de adelante" es quitar_ceros_a_la_izquierda. Si la respuesta trae "excluidos", son los que no se cambian por quedar repetidos o vacíos: contáselos. Si la respuesta trae "avisos", contáselos a la persona. Si la respuesta trae "faltan", preguntá eso (si trae opciones y una es evidente —"kilos" es "Kilo"—, usala sin preguntar); si trae "error", contá ese motivo tal cual. 🔴 El margen de UNA lista de precio de muchos artículos (negocio con listas) es el campo margen_en_lista con setear (o subir_porcentaje / bajar_porcentaje) y lista = el nombre de la lista, y el filtro puede ser margen_en_lista o precio_fijo_en_lista: "Poneles 50 % de margen en la lista general a los que tienen 0" = filtro margen_en_lista igual 0 lista general + cambio margen_en_lista setear 50 lista general: UNA tarjeta para todos, nunca ediciones de a uno. Con un filtro por lista, esa tarjeta sólo admite cambiar el margen de una lista o activar/desactivar los sí/no (en_tienda, destacado, en_oferta, precio_pausado, es_insumo, disponible_tienda_nube). "Poné en 0 los negativos" = filtro stock menor 0 + cambio stock setear 0: el sistema deja en 0 cada sucursal o variante en negativo (también las de artículos cuyo total no da negativo) y no toca el stock positivo. Con varias sucursales, setear otro número no se aplica: la respuesta lo avisa. 🔴 El costo de la ficha se ve y se carga de dos formas (sin IVA y con IVA) aunque se guarde uno solo, el neto: «poneles costo 6,62» es campo costo, setear 6.62 y base_del_importe con_iva o neto según lo que dijo la persona; si no lo dijo, preguntá si ese importe incluye IVA antes de armar la tarjeta.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'filtros'     => self::esquema_de_filtros(),
                        'cambios'     => [
                            'type'        => 'array',
                            'description' => 'Los cambios que se aplican a cada artículo alcanzado, uno por fila.',
                            'items'       => [
                                'type'       => 'object',
                                'properties' => [
                                    'campo'     => [
                                        'type'        => 'string',
                                        'enum'        => [
                                            'precio_final', 'margen_de_ganancia', 'precio_manual', 'costo', 'stock', 'precio_promocional', 'margen_de_ganancia_blanco',
                                            'proveedor', 'categoria', 'sub_categoria', 'marca',
                                            'iva', 'unidad_de_medida',
                                            'en_tienda', 'destacado', 'en_oferta', 'precio_pausado', 'es_insumo', 'aplica_margen_del_proveedor', 'aplicar_iva', 'costo_en_dolares', 'disponible_tienda_nube',
                                            // Misión agente-mejoras-uso-real (E2): al final.
                                            'stock_minimo', 'stock_maximo',
                                            // Misión asistente-truvari-pedidos-fallidos (B1): al final, solo con Vinoteca.
                                            'bodega', 'cepa',
                                            // Misión asistente-diario-20261202 (P2): al final, por el prefijo del caché.
                                            'codigo_de_proveedor',
                                            // Misión asistente-diario-20261213-b (N1): al final, por el prefijo del caché.
                                            'margen_en_lista',
                                        ],
                                    ],
                                    'operacion' => [
                                        'type'        => 'string',
                                        'enum'        => ['setear', 'subir_porcentaje', 'bajar_porcentaje', 'asignar', 'quitar', 'activar', 'desactivar', 'quitar_ceros_a_la_izquierda', 'quitar_prefijo', 'agregar_prefijo'],
                                        'description' => 'precio_final: solo subir_porcentaje o bajar_porcentaje, con el porcentaje en valor (el precio final se calcula, no se setea). Numéricos (margen_de_ganancia, precio_manual, costo, stock, precio_promocional, margen_de_ganancia_blanco): setear un valor, o subir_porcentaje / bajar_porcentaje con el porcentaje en valor. Proveedor, categoría, subcategoría, marca, IVA y unidad de medida: asignar, con el NOMBRE en valor (el IVA por su porcentaje: "21"); el proveedor además admite quitar, sin valor, para dejar los artículos sin proveedor. precio_manual además admite quitar, sin valor, para sacarles el precio manual y que el precio vuelva a calcularse con costo y margen. Los de sí/no (en_tienda, destacado, en_oferta, precio_pausado, es_insumo, aplica_margen_del_proveedor, aplicar_iva, costo_en_dolares, disponible_tienda_nube): activar o desactivar, sin valor. stock_minimo y stock_maximo: solo setear, con un entero. bodega y cepa (solo con el módulo Vinoteca): asignar, con el NOMBRE en valor. codigo_de_proveedor: quitar_ceros_a_la_izquierda (sin valor), quitar_prefijo o agregar_prefijo (con el prefijo literal en valor).',
                                    ],
                                    'valor'     => [
                                        'type'        => ['number', 'string'],
                                        'description' => 'El valor a setear, el porcentaje a subir o bajar, o el nombre a asignar. No va con activar ni desactivar.',
                                    ],
                                    'redondear' => [
                                        'type'        => 'boolean',
                                        'description' => 'Solo con subir_porcentaje o bajar_porcentaje: true redondea el resultado a entero (en precio_final, solo los artículos de precio manual).',
                                    ],
                                    // Misión agente-mejoras-uso-real (E2): al final.
                                    'sucursal'  => [
                                        'type'        => 'string',
                                        'description' => 'Solo con stock_minimo o stock_maximo (setear, con un número entero en valor) en un negocio que reparte el stock entre sucursales: el nombre de la sucursal o "todas". Con una sola sucursal no hace falta.',
                                    ],
                                    // Misión asistente-diario-20261213-b (N1): al final.
                                    'lista'     => [
                                        'type'        => 'string',
                                        'description' => 'Solo con margen_en_lista: el nombre de la lista de precios como lo dijo la persona (la lista «Precio final» no vale: su margen es el del artículo).',
                                    ],
                                    // Misión soporte-t254-m87: al final, por el prefijo del caché.
                                    'base_del_importe' => [
                                        'type'        => 'string',
                                        'enum'        => ['neto', 'con_iva'],
                                        'description' => 'Solo con campo costo: si el importe que dijo la persona es sin IVA (neto) o incluye IVA (con_iva). Con setear y un importe mayor a 0 es obligatorio en un negocio que no es monotributista: si la persona no lo dijo, no lo adivines (la respuesta trae "faltan" y se lo preguntás). Con subir_porcentaje / bajar_porcentaje no hace falta (solo cambia qué número se redondea). En un monotributista no se manda.',
                                    ],
                                ],
                                'required'   => ['campo', 'operacion'],
                            ],
                        ],
                        'reemplaza_a' => self::esquema_de_reemplazo(),
                    ],
                    'required'   => ['filtros', 'cambios'],
                ],
            ],
            [
                'name'         => 'consultar_disenos_de_pdf',
                'description'  => 'Devuelve los diseños de PDF del negocio (con los que se imprimen remitos, facturas, presupuestos y el catálogo de artículos): de cada uno su nombre, tipo, si es el predeterminado, la hoja, el ancho disponible, la suma de anchos, y las columnas visibles en orden con su ancho en mm; y aparte las columnas que se pueden agregar, con su ancho por defecto. Usala antes de proponer_cambio_en_diseno_pdf, y cuando te pregunten qué columnas tiene un remito o un PDF.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'tipo' => [
                            'type'        => 'string',
                            'enum'        => ['venta', 'articulos'],
                            'description' => 'venta: los diseños de comprobantes (remitos, facturas, presupuestos). articulos: los del catálogo de artículos. Sin tipo trae todos.',
                        ],
                    ],
                    'required'   => [],
                ],
            ],
            [
                'name'         => 'proponer_cambio_en_diseno_pdf',
                'description'  => 'Cambia las columnas de un diseño de PDF: agrega columnas en una posición, saca columnas o cambia anchos. Solo la puede usar el dueño. Conseguí el diseno_id y los nombres de columna con consultar_disenos_de_pdf. Si la persona no dijo DÓNDE va la columna nueva (al final, al principio, antes o después de cuál), preguntale antes de llamar. Cuando los anchos no entran, la herramienta acomoda sola (achica la columna que ajusta texto, como el nombre del artículo) y te dice qué achicó: contáselo a la persona. Con la confianza en "resuelto" aplico el cambio en el acto y avisá que quedó; con "cauteloso" queda una tarjeta para confirmar. Si la respuesta trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'diseno_id'   => [
                            'type'        => 'integer',
                            'description' => 'Id del diseño, de consultar_disenos_de_pdf.',
                        ],
                        'agregar'     => [
                            'type'        => 'array',
                            'description' => 'Columnas a agregar, con su posición.',
                            'items'       => [
                                'type'       => 'object',
                                'properties' => [
                                    'columna'               => [
                                        'type'        => 'string',
                                        'description' => 'Nombre de la columna, de las disponibles que devolvió consultar_disenos_de_pdf.',
                                    ],
                                    'posicion'              => [
                                        'type' => 'string',
                                        'enum' => ['al_final', 'al_principio', 'despues_de', 'antes_de'],
                                    ],
                                    'columna_de_referencia' => [
                                        'type'        => 'string',
                                        'description' => 'Obligatoria con despues_de y antes_de: la columna al lado de la cual va.',
                                    ],
                                    'ancho_mm'              => [
                                        'type'        => 'number',
                                        'description' => 'Ancho en milímetros. Si no lo mandás se usa el ancho por defecto de la columna.',
                                    ],
                                ],
                                'required'   => ['columna', 'posicion'],
                            ],
                        ],
                        'quitar'      => [
                            'type'        => 'array',
                            'description' => 'Nombres de las columnas a sacar del diseño.',
                            'items'       => [
                                'type' => 'string',
                            ],
                        ],
                        'anchos'      => [
                            'type'        => 'array',
                            'description' => 'Columnas a las que se les fija un ancho nuevo.',
                            'items'       => [
                                'type'       => 'object',
                                'properties' => [
                                    'columna'  => [
                                        'type' => 'string',
                                    ],
                                    'ancho_mm' => [
                                        'type' => 'number',
                                    ],
                                ],
                                'required'   => ['columna', 'ancho_mm'],
                            ],
                        ],
                        'reemplaza_a' => self::esquema_de_reemplazo(),
                    ],
                    'required'   => ['diseno_id'],
                ],
            ],
            /*
             * Misión cheques-endoso-y-bancos (21/9/2026): el catálogo de bancos de cheques arranca
             * vacío y los cheques viejos tienen el banco como texto libre. Estas dos lo unifican.
             */
            [
                'name'         => 'consultar_bancos_de_cheques',
                'description'  => 'Devuelve los bancos de cheques que el negocio ya tiene en su catálogo (con cuántos cheques tiene cada uno) y los textos distintos que los cheques tienen escritos como banco y todavía no están unificados a ningún banco del catálogo, con cuántos cheques tiene cada texto. Usala antes de proponer_unificar_bancos_de_cheques, y cuando te pregunten qué bancos hay o cuántos cheques faltan unificar.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => new \stdClass(),
                    'required'   => [],
                ],
            ],
            [
                'name'         => 'proponer_unificar_bancos_de_cheques',
                'description'  => 'Unifica los bancos de los cheques: por cada banco, un nombre prolijo y la lista de textos (tal cual los devolvió consultar_bancos_de_cheques) que son ese banco. Al confirmar, crea en el catálogo los bancos que no existan (si ya hay uno con ese nombre lo reusa) y les asigna ese banco a todos los cheques de esos textos; el texto escrito en cada cheque no se borra. Agrupá vos los textos que claramente son el mismo banco ("Bco Nacion", "banco nación" y "BNA" son Banco Nación) y usá el nombre oficial y prolijo; si un texto es ambiguo, preguntá antes. Un texto va a un solo banco. SIEMPRE queda tarjeta para confirmar, nunca se aplica sola, esté como esté tu confianza. Si la respuesta trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'grupos'      => [
                            'type'        => 'array',
                            'description' => 'Un elemento por banco.',
                            'items'       => [
                                'type'       => 'object',
                                'properties' => [
                                    'banco'  => [
                                        'type'        => 'string',
                                        'description' => 'Nombre prolijo del banco, como va a quedar en el catálogo (ej. "Banco Nación").',
                                    ],
                                    'textos' => [
                                        'type'        => 'array',
                                        'description' => 'Los textos de consultar_bancos_de_cheques que son este banco, tal cual vinieron.',
                                        'items'       => [
                                            'type' => 'string',
                                        ],
                                    ],
                                ],
                                'required'   => ['banco', 'textos'],
                            ],
                        ],
                        'reemplaza_a' => self::esquema_de_reemplazo(),
                    ],
                    'required'   => ['grupos'],
                ],
            ],
            /*
             * Misión asistente-omnisciente (21/9/2026). Cinco herramientas, en este orden, SIEMPRE
             * al final: el ABM genérico (catálogo, alta, edición, baja) y la venta. El catálogo de
             * entidades y campos va bajo demanda en que_puedo_cargar y NO en el enum del esquema:
             * el bloque de definiciones viaja entero en cada vuelta y es el prefijo del caché.
             */
            [
                'name'         => 'que_puedo_cargar',
                'description'  => 'Devuelve qué entidades del sistema podés crear, editar o borrar con proponer_alta, proponer_edicion y proponer_baja (las de ABM, Clientes, Proveedores y Artículos: categorías, subcategorías, marcas, listas de precio, descuentos, sucursales, vendedores, clientes, proveedores, artículos y más), y con una entidad, sus campos: nombre, tipo, si es obligatorio, en qué operaciones se acepta y cómo se ubica un registro. Llamala ANTES de proponer, y usá sus claves tal cual: un campo que no está acá no existe, no lo inventes. NO es para cargar un gasto, un pago, una tarea, un combo, una oferta, una compra con factura ni una venta nueva: esas tienen su propia herramienta. Las SUBCATEGORÍAS y CATEGORÍAS DE GASTO sí se crean acá (expense_concept y expense_category): si la que nombró la persona para un gasto no existe, la creás vos.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'entidad' => [
                            'type'        => 'string',
                            'description' => 'La entidad (como la devuelve la lista: provider, client, article, category...). Sin entidad trae la lista de todas.',
                        ],
                    ],
                    'required'   => [],
                ],
            ],
            [
                'name'         => 'proponer_alta',
                'description'  => 'Arma la tarjeta para CREAR un registro de una entidad de que_puedo_cargar (un proveedor, un cliente, una categoría, un artículo, una sucursal...) para que la persona la confirme (con la confianza en "directo" se crea en el acto y te devuelve el resultado). 🔴 Un ARTÍCULO va SIEMPRE con category_id y sub_category_id elegidos por vos del árbol del negocio (categorias_del_negocio) aunque la persona no los haya dicho; si te devuelve un error que empieza con "No se armó ninguna tarjeta", es para vos: elegí y volvé a llamar en el mismo mensaje con exactamente los mismos datos y extras. Al confirmar se crea por la misma pantalla que usa la persona. Las claves de `datos` son los campos de que_puedo_cargar; una relación (categoría, proveedor, marca, localidad...) va por su NOMBRE, y si hay varias que encajan la respuesta trae "faltan" con las opciones; si es una MARCA que no existe, la respuesta trae opciones.si_no_esta: seguí lo que diga opciones.si_no_esta (crearla con proponer_alta de brand, o preguntarle a la persona si la marca sale solo de la lectura de una foto). Un campo que la persona no dijo no lo inventes: si es obligatorio, preguntalo; si no, no lo mandes. NUNCA se crea sola, ni con la confianza en "resuelto". Para gastos, pagos, tareas, combos, ofertas, compras con factura y ventas está su propia herramienta; esta es para todo lo demás que se carga desde ABM, Clientes, Proveedores y Artículos, incluidas las subcategorías y categorías de gasto (expense_concept, expense_category). Un ARTÍCULO se da de alta con su foto y su descripción en ESTA MISMA tarjeta (con_foto_de_la_conversacion, imagen_id, descripcion), nunca en dos. 🔴 Para un artículo: con el costo y el margen el precio de venta sale solo, así que NO pidas el precio de venta si ya tenés costo y margen; pero DÓNDE va el margen depende del negocio (que_puedo_cargar de article te lo dice): si trabaja con listas de precio, va POR LISTA en margenes_por_lista y se rechazan percentage_gain, price (precio manual) y apply_provider_percentage_gain —si la persona no dijo para qué lista, preguntale (podés ofrecer "todas")—; si no trabaja con listas, va en percentage_gain. El stock inicial va en stock_inicial (y deposito, solo si el negocio tiene depósitos). 🔴 Lo que le digas a la persona que se carga tiene que estar en los renglones de la tarjeta: si pidió algo que la tarjeta no muestra, decile que eso NO se carga. "Con esta foto" o "con la foto que te mandé" es con_foto_de_la_conversacion; buscar_producto_por_codigo_de_barras va sólo si la persona pide buscarlo o no te dio el nombre del producto. Al corregir una tarjeta con reemplaza_a, no vuelvas a mandar imagen_id ni descripcion si no cambian: se heredan de la tarjeta anterior. Si la respuesta trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual. Con reemplaza_a (una corrección de la tarjeta), mandá en datos sólo lo que cambia: los demás campos, la foto y la descripción se heredan de la tarjeta anterior; para SACAR un campo, mandalo vacío. Si la persona pide cargar OTRO producto distinto, no uses reemplaza_a: proponé un alta nueva.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'entidad'     => [
                            'type'        => 'string',
                            'description' => 'La entidad, como la devuelve que_puedo_cargar.',
                        ],
                        'datos'       => [
                            'type'                 => 'object',
                            'description'          => 'Los campos del registro nuevo: las claves son los campos de que_puedo_cargar para esa entidad y los valores lo que dijo la persona (texto, número, si/no, AAAA-MM-DD, o el nombre de la relación).',
                            'additionalProperties' => true,
                        ],
                        'reemplaza_a' => self::esquema_de_reemplazo(),
                        /*
                         * Misión asistente-fotos-barras-y-compras (24/9/2026): los tres extras del alta
                         * de un artículo, AL FINAL de las propiedades por la regla del prefijo del
                         * caché. No van al controller: los ejecuta AltaDeArticuloConFotoIaHelper
                         * después del alta.
                         */
                        'con_foto_de_la_conversacion' => [
                            'type'        => 'boolean',
                            'description' => 'Solo para entidad article: true para que el artículo nazca con la foto que la persona te mandó en esta conversación (la saco sola, no me la pases). Con reemplaza_a NO lo mandes salvo que la persona pida cambiar la foto: la tarjeta nueva hereda la foto de la anterior.',
                        ],
                        'imagen_id'   => [
                            'type'        => 'integer',
                            'description' => 'Solo para entidad article: el imagen_id de una foto que te devolvió otra herramienta (la búsqueda por código de barras). Si lo mandás, no hace falta con_foto_de_la_conversacion. Con reemplaza_a NO lo mandes: se hereda.',
                        ],
                        /*
                         * Misión asistente-arreglos-segunda-prueba (19/10/2026), N6: la descripción
                         * pasa a ir SIEMPRE en el alta de un artículo (la lámpara Philips de la prueba
                         * quedó sin ella). Cambia solo el texto: la propiedad no se mueve de lugar.
                         */
                        'descripcion' => [
                            'type'        => 'string',
                            'description' => 'Solo para entidad article: la descripción del producto para la ficha y la tienda online, en español. Va SIEMPRE en el alta de un artículo: si no te la trajo hecha la búsqueda por código de barras, escribila vos en una o dos oraciones con lo que dijo la persona y lo que se ve en la foto, sin inventar medidas ni datos técnicos que no estén ahí. Con reemplaza_a NO la mandes salvo que la persona pida cambiarla: se hereda entera de la tarjeta anterior (si la mandás, reemplaza a la heredada).',
                        ],
                        /*
                         * Misión alta-por-agente-margen-y-stock (29/9/2026, demo3 artículo 17320),
                         * AL FINAL de las propiedades por la regla del prefijo del caché. Opcional:
                         * un cliente MCP viejo que no la manda sigue andando igual.
                         */
                        'margenes_por_lista' => self::esquema_de_margenes_por_lista(
                            'Solo para entidad article en un negocio que trabaja con listas de precio (que_puedo_cargar de article te lo dice): el margen de ganancia de cada lista, como lo dijo la persona. "lista" es el nombre de la lista (o "todas"); "margen", el porcentaje (30 es 30 %). Si la persona dijo un margen sin decir para qué lista, NO lo mandes: preguntale cuál. Con reemplaza_a, lo que mandes se SUMA a los márgenes de la tarjeta anterior (si repetís una lista, gana lo nuevo): mandá solo lo que cambia o se agrega; si no cambia nada, no lo mandes (se hereda); [] los saca todos.'
                        ),
                        'stock_inicial'      => [
                            'type'        => 'number',
                            'description' => 'Solo para entidad article: cuántas unidades de stock entran al crearlo, como lo dijo la persona (las unidades del Listado, no bultos). Queda en un renglón de la tarjeta y se carga al confirmar. Con reemplaza_a NO lo mandes si no cambia: se hereda; 0 lo saca.',
                        ],
                        'deposito'           => [
                            'type'        => 'string',
                            'description' => 'Solo con stock_inicial, y solo si el negocio tiene depósitos o sucursales: en cuál entra el stock inicial. Si la persona no lo dijo, no lo mandes: uso el suyo o el único, y si hay que elegir la respuesta trae "faltan".',
                        ],
                    ],
                    'required'   => ['entidad', 'datos'],
                ],
            ],
            [
                'name'         => 'proponer_edicion',
                'description'  => 'Arma la tarjeta para CAMBIAR campos de un registro existente de una entidad de que_puedo_cargar, para que la persona la confirme (con la confianza en "directo" se cambia en el acto y te devuelve el resultado). Primero se ubica el registro por su nombre (o por el id si otra herramienta lo devolvió; las ventas y los gastos, por su número): si hay varios que encajan, la respuesta trae "faltan" con las opciones y preguntás cuál. Mandá en `cambios` SOLO lo que cambia; la tarjeta muestra cada campo como "antes → después". El margen de un artículo en un negocio con listas de precio va por lista, en margenes_por_lista, no en `cambios`; la tarjeta muestra el precio de cada lista hoy → el que queda, y si la respuesta trae "aviso" (una lista con precio fijo que pasa a calcularse, o un precio que baja), decíselo a la persona ANTES de que confirme: el sistema no guarda margen y precio fijo a la vez en la misma lista, así que para conservar un precio fijo no se le cambia el margen a esa lista. Si nada cambia, la respuesta lo dice. NUNCA se aplica sola, ni con la confianza en "resuelto". Para tareas está proponer_cambios_en_tarea; para el resto de lo que se edita desde ABM, Clientes, Proveedores, Artículos y Gastos, esta. Si la respuesta trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual. Si cambia el CUIT de un cliente o proveedor y la persona no dijo la razón social, la tarjeta avisa que la razón social y la condición de IVA quedan como estaban: preguntale la razón social de ese CUIT (no la inventes ni la consultes vos) o sugerile completarla con el botón de AFIP de la pantalla de Clientes. Lo cosmético que pide la persona (todo en mayúsculas, minúsculas, una abreviatura) se respeta tal cual: no inventes restricciones de ARCA para negarte. 🔴 En un artículo que se vende por caja (presentación, en una vinoteca) el costo es POR UNIDAD (por botella): si la persona da el costo de la caja (o venían hablando de la caja), dividilo por la presentación; si es ambiguo, preguntá en una línea. La tarjeta trae el precio que queda la caja y el aviso si el número parece el de la caja: contáselo. El margen sale de la herramienta, no lo calcules dividiendo precios. "Que quede en $X" o "fijate qué margen le ponés para que salga $X" es precio_final_objetivo: X con cambios vacío; la respuesta trae el margen, el precio que queda y si es exacto: decí ESE precio, no el pedido; no menciones el IVA si lleva_iva es false.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'entidad'     => [
                            'type'        => 'string',
                            'description' => 'La entidad, como la devuelve que_puedo_cargar.',
                        ],
                        'registro'    => [
                            'type'        => ['string', 'integer'],
                            'description' => 'El nombre del registro tal como lo dijo la persona, o su id si otra herramienta lo devolvió. Para ventas y gastos, su número.',
                        ],
                        'cambios'     => [
                            'type'                 => 'object',
                            'description'          => 'Solo los campos que cambian: las claves son los campos de que_puedo_cargar y los valores, los nuevos.',
                            'additionalProperties' => true,
                        ],
                        'reemplaza_a' => self::esquema_de_reemplazo(),
                        // Misión alta-por-agente-margen-y-stock (29/9/2026): al final, por el prefijo del caché.
                        'margenes_por_lista' => self::esquema_de_margenes_por_lista(
                            'Solo para entidad article en un negocio con listas de precio: el margen NUEVO de cada lista que cambia ("cambiale el margen de la general a 35" es [{"lista": "general", "margen": 35}]). Si solo cambia el margen, mandá cambios vacío ({}). En un negocio con listas el margen NO va en percentage_gain (ni un precio manual en price): no mueven ningún precio de lista. Con reemplaza_a de una edición del mismo artículo, lo que mandes se SUMA a los márgenes de la tarjeta anterior (gana lo nuevo); [] los saca.'
                        ),
                        // K9 (asistente-diario-20261214): al final, por el prefijo del caché.
                        'precio_final_objetivo' => [
                            'type'        => 'number',
                            'description' => 'El PRECIO DE VENTA FINAL que pide la persona ("que quede en 9000", "dejalo a 9000"): el sistema calcula el margen. NO mandes percentage_gain ni lo calcules vos. Solo artículo en un negocio sin listas por artículo.',
                        ],
                    ],
                    'required'   => ['entidad', 'registro', 'cambios'],
                ],
            ],
            [
                'name'         => 'proponer_baja',
                'description'  => 'Arma la tarjeta para BORRAR un registro de una entidad de que_puedo_cargar (o anular una venta, o borrar un gasto o una tarea), para que la persona la confirme: NO borra nada. Se ubica igual que en proponer_edicion. La tarjeta dice qué se borra y qué pasa con lo que dependía de eso; contáselo a la persona. NUNCA se borra sola, ni con la confianza en "resuelto". Si la respuesta trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual. Para borrar VARIOS artículos (todos, los de un filtro o una lista) NO uses esta: va proponer_borrado_masivo_de_articulos, UNA tarjeta para todos.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'entidad'     => [
                            'type'        => 'string',
                            'description' => 'La entidad, como la devuelve que_puedo_cargar.',
                        ],
                        'registro'    => [
                            'type'        => ['string', 'integer'],
                            'description' => 'El nombre del registro, o su id si otra herramienta lo devolvió. Para ventas y gastos, su número.',
                        ],
                        'reemplaza_a' => self::esquema_de_reemplazo(),
                    ],
                    'required'   => ['entidad', 'registro'],
                ],
            ],
            [
                'name'         => 'proponer_venta',
                'description'  => 'Arma la tarjeta de una VENTA por el mismo camino que la pantalla de Vender, para que la persona la confirme: NO vende nada. Cada artículo va por su nombre o código (o por su id si otra herramienta lo devolvió) con su cantidad; una promo de vinoteca va como renglón con promo (o promo_id), igual que en Vender, y descuenta su stock; el precio sale de la lista de precios del cliente (o de la que pidan), salvo que la persona dicte otro. Sin cliente es una venta al contado; con cobro contado hay que decir el método de pago (y la caja si hace falta); a cuenta corriente necesita un cliente con cuenta. La tarjeta muestra los renglones, el cliente, el cobro, el descuento y el total, y avisa si descuenta stock. 🔴 El total que le decís a la persona es el `total` de la respuesta (el de la tarjeta, con la cuenta de Vender): nunca tu propia cuenta; si no es lo que esperabas, decí por qué (descuento o recargo del método de pago, la lista, el descuento de cada artículo o el de la venta). NUNCA se vende sola, ni con la confianza en "resuelto". Si la respuesta trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'items'                => [
                            'type'        => 'array',
                            'description' => 'Los renglones de la venta, uno por artículo.',
                            'minItems'    => 1,
                            'maxItems'    => 50,
                            'items'       => [
                                'type'       => 'object',
                                'properties' => [
                                    'articulo'        => [
                                        'type'        => 'string',
                                        'description' => 'Nombre o código del artículo, como lo dijo la persona. Si mandás articulo_id no hace falta.',
                                    ],
                                    'articulo_id'     => [
                                        'type'        => 'integer',
                                        'description' => 'Id del artículo, solo si otra herramienta lo devolvió.',
                                    ],
                                    'cantidad'        => [
                                        'type'        => 'number',
                                        'description' => 'Cuántas unidades DE VENTA del artículo, como figura en el Listado. Mayor a 0. Si el precio del artículo es el de la caja o presentación (la tarjeta lo muestra como "(caja de N)"), "una caja" es 1: nunca la multipliques por las botellas o unidades que trae adentro.',
                                    ],
                                    'precio_unitario' => [
                                        'type'        => 'number',
                                        'description' => 'Solo si la persona dictó un precio distinto al de la lista. Mayor a 0.',
                                    ],
                                    // Misión asistente-mejoras-4-dias (P3), al final: la promo de vinoteca como renglón.
                                    'promo'           => [
                                        'type'        => 'string',
                                        'description' => 'Si el renglón es una PROMO de vinoteca (botón Promos; el dueño les dice combos, mix o promos): su nombre, en vez de articulo. 1 de cantidad = 1 promo (nunca las botellas que trae). Si mandás un nombre en articulo que no es ningún artículo y sí una promo, se toma como promo.',
                                    ],
                                    'promo_id'        => [
                                        'type'        => 'integer',
                                        'description' => 'Id de la promo de vinoteca, solo si otra herramienta o un "faltan" lo devolvió.',
                                    ],
                                    // Misión asistente-diario-20261116 (M6-descuento), al final: el descuento de ESTE renglón.
                                    'descuento_porcentaje' => [
                                        'type'        => 'number',
                                        'description' => 'Descuento de ESTE artículo, en porcentaje (0 a 100), como la columna de descuento del remito de Vender: "a este hacele 15 %". El total de la tarjeta ya lo descuenta. Es distinto del descuento_porcentaje de la venta entera.',
                                    ],
                                ],
                                'required'   => ['cantidad'],
                            ],
                        ],
                        'cliente'              => [
                            'type'        => ['string', 'integer'],
                            'description' => 'Nombre del cliente (o su id si otra herramienta lo devolvió). Sin cliente es una venta al contado.',
                        ],
                        'cobro'                => [
                            'type'        => 'string',
                            'enum'        => ['contado', 'cuenta_corriente'],
                            'description' => 'Cómo se cobra. Sin cliente solo puede ser contado. Mandalo (con el método y la caja) solo si la persona lo dijo en ESTE pedido: nunca lo copies de otra venta ni de otra charla; si no lo dijo, la herramienta te lo pide.',
                        ],
                        'metodo_de_pago'       => [
                            'type'        => 'string',
                            'description' => 'Nombre del método de pago, como en la pantalla de Vender (Efectivo, Transferencia...). Obligatorio con cobro contado.',
                        ],
                        'caja'                 => [
                            'type'        => 'string',
                            'description' => 'Nombre de la caja a la que entra la plata. Si no lo mandás se usa la caja por defecto del método.',
                        ],
                        'lista_de_precios'     => [
                            'type'        => 'string',
                            'description' => 'Nombre de la lista de precios, solo si la persona pidió una distinta a la del cliente.',
                        ],
                        'tipo_de_venta'        => [
                            'type'        => 'string',
                            'description' => 'Nombre del tipo de venta, solo si el negocio tiene varios cargados (con varios y sin decirlo, la respuesta trae "faltan" con los nombres para que preguntes cuál).',
                        ],
                        'descuento_porcentaje' => [
                            'type'        => 'number',
                            'description' => 'Descuento sobre el total, en porcentaje (mayor a 0 y menor a 100), con el decimal que dijo la persona. Si hay un descuento cargado con ese porcentaje se usa ese; si no, se aplica como «Descuento acordado» (necesita el permiso de aplicar descuentos). No lo uses junto con total_final.',
                        ],
                        'total_final'          => [
                            'type'        => 'number',
                            'description' => 'El TOTAL de la venta que acordó la persona con el cliente ("dejalo en 639.000", "hacele 500 mil redondo"): el sistema calcula el descuento que lleva el total a ese número y lo aplica como «Descuento acordado», sin tocar los precios. Tiene que ser mayor a 0 y menor al total de la venta; necesita el permiso de aplicar descuentos. Uno u otro: no lo mandes junto con descuento_porcentaje.',
                        ],
                        'observaciones'        => [
                            'type' => 'string',
                        ],
                        'sucursal'             => [
                            'type'        => 'string',
                            'description' => 'Nombre de la sucursal. Solo hace falta si el negocio tiene más de una. Si la persona ya la dijo en esta conversación, mandala; si no la dijo, no la mandes: la herramienta usa la de la persona o la de la última venta o presupuesto de la charla, y recién si no hay ninguna te la pide.',
                        ],
                        'fecha_entrega'        => [
                            'type'        => 'string',
                            'description' => 'AAAA-MM-DD, solo si la persona dijo una fecha de entrega.',
                        ],
                        'reemplaza_a'          => self::esquema_de_reemplazo(),
                        /*
                         * Misión agente-mejoras-diario (análisis del 31/10/2026, #1), AL FINAL de las
                         * propiedades: con cliente, si ya hay una venta registrada desde ayer al mismo
                         * cliente con los mismos artículos, cantidades y total, la herramienta contesta
                         * error `venta_repetida` y no arma la tarjeta (PropuestaVentaIaHelper::venta_repetida).
                         */
                        'es_otra_venta'        => [
                            'type'        => 'boolean',
                            'description' => 'Solo si la respuesta anterior trajo el error venta_repetida y la persona confirmó que es OTRA venta, distinta de la ya registrada. Nunca lo mandes de entrada.',
                        ],
                    ],
                    'required'   => ['items'],
                ],
            ],
            /*
             * Misión asistente-ventas-y-fotos (21/9/2026), al FINAL de lo que había: el orden del
             * array es el prefijo del caché de prompt de Anthropic y lo nuevo nunca se intercala.
             */
            [
                'name'         => 'proponer_foto_articulo',
                'description'  => 'Arma la tarjeta para ponerle una foto a uno o a VARIOS ARTÍCULOS QUE YA EXISTEN. 🔴 Una misma foto puede ir a muchos artículos: si la persona pide la misma foto para varios ("que todos tengan la misma", "a los 10 clavos", "la misma para los otros 8"), mandalos en UNA sola llamada, con articulo_ids (hasta 30) o con articulo + todos_los_que_coinciden: true; nunca le digas que una foto va a un solo artículo ni le pidas que te la reenvíe. Para volver a usar una foto que ya le pusiste a otro artículo en esta conversación, mandá su imagen_id (el de la línea "[Foto adjunta] [imagen_id N]" del historial). Si la persona pide la foto de un producto encontrado en internet, mandá el imagen_id de ese hallazgo: NO uses la foto de la etiqueta con el código de barras. Sin imagen_id se toma la última foto que la persona mandó y todavía no se usó. Para usar la foto que YA TIENE otro artículo ("usá la foto del clavo de 1 1/2 para todos"), mandá de_articulo_id (o de_articulo): se copia su foto principal a los demás y no le pidas ninguna foto a la persona; con solo_sin_foto: true va solo a los que todavía no tienen ninguna. Para un artículo NUEVO no va esta: proponer_alta de article con imagen_id del hallazgo (o con_foto_de_la_conversacion si pidió usar su propia foto) lo crea con la foto en una sola tarjeta. El artículo va por su nombre o su código, como lo dijo la persona (o por su id si otra herramienta te lo devolvió); si el nombre encaja con varios, la respuesta trae "faltan" con los candidatos para que preguntes cuál (salvo que la persona haya pedido la foto para todos: ahí volvé a llamar con todos_los_que_coinciden). La foto se suma a las imágenes de cada artículo y se publica en la tienda online del negocio. 🔴 NUNCA se asigna sola, ni con la confianza en "resuelto": siempre queda una tarjeta para que la persona confirme, porque una foto en el artículo equivocado se publica. Al confirmar, el resultado trae hechos y no_hechos: contá a cuáles se les puso y a cuáles NO, por nombre. Si la respuesta trae "faltan", preguntá eso; si trae codigo foto_por_llegar, decile a la persona la frase que trae, con la lista (nunca digas que no te llegó la foto); si trae "error", contá ese motivo tal cual.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'articulo'    => [
                            'type'        => 'string',
                            'description' => 'Nombre o código del artículo, como lo dijo la persona. Si mandás articulo_id no hace falta.',
                        ],
                        'articulo_id' => [
                            'type'        => 'integer',
                            'description' => 'Id del artículo, solo si otra herramienta lo devolvió.',
                        ],
                        'imagen_id' => [
                            'type' => 'integer',
                            'description' => 'Id exacto de la foto: la del hallazgo de búsqueda, o una que la persona ya mandó en esta conversación (el imagen_id del historial), aunque ya se la hayas puesto a otro artículo. Si falta, se usa la última foto enviada por la persona y todavía sin usar; no lo omitas para una foto de internet.',
                        ],
                        'reemplaza_a' => self::esquema_de_reemplazo(),
                        /*
                         * Misión agente-mejoras-uso-real (29/10/2026, E1 punto 1), AL FINAL de las
                         * propiedades por la regla del prefijo del caché: UNA foto para N artículos
                         * (Ferre Total, CONV 15: «que todos los clavos punta París tengan la misma»).
                         */
                        'articulo_ids' => [
                            'type'        => 'array',
                            'items'       => ['type' => 'integer'],
                            'description' => 'Si la misma foto va a VARIOS artículos: sus ids (hasta 30), de una herramienta o de las opciones de un "faltan". Va en UNA sola llamada: nunca una llamada por artículo.',
                        ],
                        'todos_los_que_coinciden' => [
                            'type'        => 'boolean',
                            'description' => 'true solo si la persona pidió la foto para TODOS los artículos que encajan con articulo ("a todos los clavos punta París"): la tarjeta los lleva a todos (hasta 30) en vez de preguntarte cuál.',
                        ],
                        /*
                         * Misión agente-mejoras-diario-30-10 (B3, 31/10/2026), AL FINAL de las propiedades por
                         * la regla del prefijo del caché: la foto que YA TIENE otro artículo («tomá la imagen
                         * del clavo de 1 1/2" y usala para todos», análisis diario del 30/10, #5), y solo para
                         * los que todavía no tienen foto.
                         */
                        'de_articulo_id' => [
                            'type'        => 'integer',
                            'description' => 'Si la persona pidió usar la foto que YA TIENE otro artículo ("usá la foto del clavo de 1 1/2 para todos"): el id de ese artículo. Se copia su foto principal a los artículos de destino (él queda afuera de la lista) y no hace falta ninguna foto del chat: no se la pidas a la persona.',
                        ],
                        'de_articulo'    => [
                            'type'        => 'string',
                            'description' => 'Lo mismo que de_articulo_id, por el nombre o el código del artículo de donde sale la foto, como lo dijo la persona. Si mandás de_articulo_id no hace falta.',
                        ],
                        'solo_sin_foto'  => [
                            'type'        => 'boolean',
                            'description' => 'true si la persona pidió la foto solo para los que todavía NO tienen ninguna ("a los que no tienen foto"): la tarjeta deja afuera a los que ya tienen alguna.',
                        ],
                        /*
                         * Misión asistente-mejoras-4-dias (16/11/2026, P6: V8), AL FINAL de las propiedades por la
                         * regla del prefijo del caché: «reemplazá la foto por esta».
                         */
                        'reemplazar_fotos' => [
                            'type'        => 'boolean',
                            'description' => 'true si la persona pidió REEMPLAZAR la foto ("cambiale la foto por esta", "sacá la que tiene y poné esta"): la nueva queda como principal y las que el artículo tiene hoy se sacan al confirmar (también de la tienda). La tarjeta dice cuántas se sacan y siempre espera el sí.',
                        ],
                    ],
                    'required'   => [],
                ],
            ],
            /*
             * Misión asistente-capacidades-y-hilos (22/9/2026), al FINAL de lo que había: el orden
             * del array es el prefijo del caché de prompt de Anthropic y lo nuevo nunca se
             * intercala. Son las cuatro capacidades que el agente contestó que no podía hacer el
             * 22/9 en demo3 (mensajes #24, #42, #56 y #44) y que la pantalla sí hace.
             */
            [
                'name'         => 'proponer_movimiento_de_stock',
                'description'  => 'Arma la tarjeta para MOVER stock de un artículo de un depósito (o sucursal) a otro, por el mismo camino que el modal "Movimiento de depósitos" del Listado. La cantidad va SIEMPRE en positivo y el sistema la resta del origen y la suma al destino: no mandes números negativos ni la llames dos veces. El artículo va por su nombre o código (o por su id si otra herramienta lo devolvió) y los depósitos por su nombre, como los devuelve consultar_stock_por_deposito. 🔴 Sirve para MOVER, no para cargar: si el artículo todavía no tiene stock en el depósito de origen, la respuesta te lo dice y ahí va proponer_stock_en_deposito. Si la respuesta trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'articulo'      => [
                            'type'        => 'string',
                            'description' => 'Nombre o código del artículo, como lo dijo la persona. Si mandás articulo_id no hace falta.',
                        ],
                        'articulo_id'   => [
                            'type'        => 'integer',
                            'description' => 'Id del artículo, solo si otra herramienta lo devolvió.',
                        ],
                        'cantidad'      => [
                            'type'        => 'number',
                            'description' => 'Cuántas unidades se mueven. Siempre mayor a 0.',
                        ],
                        'desde'         => [
                            'type'        => 'string',
                            'description' => 'Nombre del depósito o sucursal de donde SALE el stock.',
                        ],
                        'hacia'         => [
                            'type'        => 'string',
                            'description' => 'Nombre del depósito o sucursal al que ENTRA el stock.',
                        ],
                        'observaciones' => [
                            'type' => 'string',
                        ],
                        'reemplaza_a'   => self::esquema_de_reemplazo(),
                    ],
                    'required'   => ['cantidad', 'desde', 'hacia'],
                ],
            ],
            [
                'name'         => 'proponer_stock_en_deposito',
                'description'  => 'Arma la tarjeta para dejar el stock de un artículo en UN depósito puntual, por el mismo camino que la edición de stock por sucursal del Listado. 🔴 El `modo` es obligatorio de entender bien: "sumar" le agrega esa cantidad a lo que ya hay, "restar" se la saca, y "fijar" lo deja exactamente en ese número. "Sumale 10 en el depósito" es modo sumar con cantidad 10, NO fijar 10. Es la única forma de ABRIRLE un depósito a un artículo que todavía no tiene stock ahí. Si el negocio no tiene depósitos o tiene una sola sucursal, no mandes deposito ni preguntes a cuál va: la tarjeta deja el stock TOTAL del artículo con el mismo modo. Nunca inventes el nombre de un depósito: van solo los que devuelve consultar_stock_por_deposito. 🔴 «Dejá todo en X», «que quede sólo en X», «todo a X», «pasá el stock de A a B dejando A en cero» → los_demas_en_cero true (todos los demás depósitos del artículo quedan en 0 en la MISMA tarjeta), o modo "juntar" si no dice cuánto (el depósito queda con la suma de todos). Si hacés una sola parte, decí qué depósitos quedaron como estaban (la respuesta trae otros_depositos). 🔴 Un stock que queda en NEGATIVO no es imposible: es lo que la persona puede querer cuando debe mercadería que no llegó. Si el resultado da menos de cero, la respuesta te dice cuánto quedaría: preguntale a la persona si lo quiere en negativo; sólo si lo dice con sus palabras llamá de nuevo con permitir_negativo true (la tarjeta lleva el aviso y espera su sí). Nunca lo mandes por tu cuenta ni porque lo dijiste vos, y nunca digas que el sistema no lo permite. Si la respuesta trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual: un error NO es una carga hecha.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'articulo'    => [
                            'type'        => 'string',
                            'description' => 'Nombre o código del artículo, como lo dijo la persona. Si mandás articulo_id no hace falta.',
                        ],
                        'articulo_id' => [
                            'type'        => 'integer',
                            'description' => 'Id del artículo, solo si otra herramienta lo devolvió.',
                        ],
                        'los_demas_en_cero' => [
                            'type'        => 'boolean',
                            'description' => 'true para dejar todos los demás depósitos del artículo en 0 en la misma tarjeta («dejá todo en Corralón»). Con un solo depósito se ignora.',
                        ],
                        'deposito'    => [
                            'type'        => 'string',
                            'description' => 'Nombre del depósito o sucursal, como los devuelve consultar_stock_por_deposito. Si el negocio no tiene depósitos o tiene una sola sucursal, no lo mandes: la tarjeta deja el stock total del artículo.',
                        ],
                        'cantidad'    => [
                            'type'        => 'number',
                            'description' => 'Cuántas unidades DEL LISTADO. Con modo sumar o restar es cuánto se mueve; con modo fijar es en cuánto queda. Si el artículo se vende por caja (consultar_stock_de_articulos trae precio_es_por «caja de N»), una caja es 1: «4 cajas» es 4, nunca 4 × las botellas.',
                        ],
                        'modo'        => [
                            'type'        => 'string',
                            'enum'        => ['sumar', 'restar', 'fijar', 'juntar'],
                            'description' => 'Qué hacer con la cantidad. Si no lo mandás se toma "fijar". "juntar" no lleva cantidad: el depósito queda con la suma de todos los depósitos del artículo y los demás en 0.',
                        ],
                        'permitir_negativo' => [
                            'type'        => 'boolean',
                            'description' => 'true SOLO si la persona pidió con sus palabras dejar el stock en negativo («que queden en negativo 13», o un «sí» a tu pregunta de dejarlo en negativo). Sin eso el servidor pregunta y no arma nada. Un solo depósito o el stock total; no vale para «dejá todo en X».',
                        ],
                        'reemplaza_a' => self::esquema_de_reemplazo(),
                    ],
                    /*
                     * Misión alta-por-agente-margen-y-stock (29/9/2026): `deposito` dejó de ser
                     * obligatorio. En un negocio sin depósitos no hay ninguno que mandar (en demo3 esa
                     * era la única herramienta de stock y cortaba con un error que el modelo leyó
                     * como "ya está"). Con depósitos y sin mandarlo, la respuesta trae "faltan". Un
                     * cliente MCP viejo que lo manda sigue andando igual.
                     */
                    'required'   => ['modo'],
                ],
            ],
            [
                'name'         => 'proponer_presupuesto',
                'description'  => 'Arma la tarjeta de un PRESUPUESTO por el mismo camino que el "guardar como presupuesto" de la pantalla de Vender: NO vende nada y NO descuenta stock. Cada artículo va por su nombre o código (o por su id si otra herramienta lo devolvió) con su cantidad; el precio sale de la lista de precios del cliente (o de la que pidan), salvo que la persona dicte otro. 🔴 El cliente es obligatorio: un presupuesto es para alguien, y de ahí sale la lista de precios. Un presupuesto no toca stock, ni caja, ni cuenta corriente: eso pasa recién cuando la persona lo confirma desde la pantalla de Presupuestos, y eso NO lo hacés vos. Después de crearlo podés pasar el link del PDF con consultar_link_de_pdf. 🔴 Un presupuesto ya creado NO se corrige con esta herramienta: llamarla de nuevo crea uno NUEVO con otro número y el anterior sigue existiendo; si la respuesta trae presupuesto_anterior, decíselo así a la persona (nunca "corregí el N° X") y ofrecé borrar el anterior con proponer_borrado_por_pantalla (ruta api/budget/{budget}, parametros {"numero": N}). Para cambiar la bonificación, las cantidades o las observaciones de un presupuesto sin confirmar, usá proponer_cambios_en_presupuesto en vez de crear otro. Si la respuesta trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual. Si un renglón ya lo eligió la persona por nombre o ya está en "ya_resueltos" de una respuesta anterior (también te lo muestra el historial), mandalo con su articulo_id: nunca lo vuelvas a mandar por nombre. Para REHACER o renovar un presupuesto (vencido o viejo) mandá presupuesto_origen con su número: sus renglones se copian por id y con los precios de hoy; en items mandá sólo lo que se agrega o cambia, y nunca pidas el nombre de un artículo que ya estaba en ese presupuesto (con presupuesto_origen, cliente e items pueden faltar).',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'items'                => [
                            'type'        => 'array',
                            'description' => 'Los renglones del presupuesto, uno por artículo.',
                            'minItems'    => 1,
                            'maxItems'    => 50,
                            'items'       => [
                                'type'       => 'object',
                                'properties' => [
                                    'articulo'        => [
                                        'type'        => 'string',
                                        'description' => 'Nombre o código del artículo, como lo dijo la persona. Si mandás articulo_id no hace falta.',
                                    ],
                                    'articulo_id'     => [
                                        'type'        => 'integer',
                                        'description' => 'Id del artículo, solo si otra herramienta lo devolvió.',
                                    ],
                                    'cantidad'        => [
                                        'type'        => 'number',
                                        'description' => 'Cuántas unidades DE VENTA del artículo, como figura en el Listado. Mayor a 0. Si el precio del artículo es el de la caja o presentación (la tarjeta lo muestra como "(caja de N)"), "una caja" es 1: nunca la multipliques por las botellas o unidades que trae adentro.',
                                    ],
                                    'precio_unitario' => [
                                        'type'        => 'number',
                                        'description' => 'Solo si la persona dictó un precio distinto al de la lista. Mayor a 0.',
                                    ],
                                ],
                                'required'   => ['cantidad'],
                            ],
                        ],
                        'cliente'              => [
                            'type'        => ['string', 'integer'],
                            'description' => 'Nombre del cliente (o su id si otra herramienta lo devolvió). Es obligatorio.',
                        ],
                        'lista_de_precios'     => [
                            'type'        => 'string',
                            'description' => 'Nombre de la lista de precios, solo si la persona pidió una distinta a la del cliente.',
                        ],
                        'descuento_porcentaje' => [
                            'type'        => 'number',
                            'description' => 'Descuento sobre el total, en porcentaje (0 a 100).',
                        ],
                        'observaciones'        => [
                            'type' => 'string',
                        ],
                        'sucursal'             => [
                            'type'        => 'string',
                            'description' => 'Nombre de la sucursal. Solo hace falta si el negocio tiene más de una. Si la persona ya la dijo en esta conversación, mandala; si no la dijo, no la mandes: la herramienta usa la de la persona o la de la última venta o presupuesto de la charla, y recién si no hay ninguna te la pide.',
                        ],
                        /*
                         * Misión asistente-diario-20261119 (rama B, A6; Ferre Total conv 62): una lista larga con
                         * «poné lo que interpretes» no se podía armar porque el primer renglón sin artículo cortaba
                         * todo. Ver PropuestaPresupuestoIaHelper::interpretar_items().
                         */
                        'con_lo_que_encuentres' => [
                            'type'        => 'boolean',
                            'description' => 'true SOLO cuando la persona te autorizó a armarlo con lo que encuentres ("poné lo que interpretes", "armalo con lo que haya", "buscalo por nombre y después lo reviso"), típico de una lista larga. Cada renglón ambiguo va con su mejor coincidencia y los que no existen quedan afuera: la respuesta trae interpretados y no_encontrados, y los contás. No vuelvas a pedir códigos. Sin esa autorización, no lo mandes.',
                        ],
                        'reemplaza_a'          => self::esquema_de_reemplazo(),
                        /*
                         * K8 de asistente-diario-20261211: rehacer un presupuesto vencido o viejo. AL FINAL de las propiedades por la regla del
                         * prefijo del caché. Ver PropuestaPresupuestoIaHelper::origen_del_presupuesto().
                         */
                        'presupuesto_origen'   => [
                            'type'        => 'integer',
                            'description' => 'El número (N°) de un presupuesto que se rehace o renueva (vencido o viejo): sus renglones se copian por id y con los precios de hoy, y el cliente es el suyo si no mandás cliente. En items mandá SOLO lo que se agrega o cambia (un artículo que ya estaba con otra cantidad la reemplaza). Nunca pidas el nombre de un artículo que ya estaba en ese presupuesto.',
                        ],
                        /*
                         * U4 de asistente-diario-20261215 (San Cayetano, conv 110): la foto de una lista. AL FINAL por el prefijo del caché. Ver
                         * PropuestaPresupuestoIaHelper::leer_los_renglones().
                         */
                        'marca'                => [
                            'type'        => 'string',
                            'description' => 'Una marca que la persona dijo para TODOS los renglones sin articulo_id ("todo de Awaduct"): se busca cada renglón con esa marca. Si ningún artículo tiene esa marca la respuesta trae marca_sin_articulos y los renglones quedan para confirmar.',
                        ],
                    ],
                    'required'   => ['items', 'cliente'],
                ],
            ],
            [
                'name'         => 'proponer_permiso_de_empleado',
                'description'  => 'Arma la tarjeta para DARLE o SACARLE un permiso a un empleado, por el mismo camino que la pantalla de Empleados. El empleado va por su nombre y el permiso por su nombre como lo muestra la pantalla ("Ver el listado de ventas") o por su código ("sale.index"). 🔴 SIEMPRE deja tarjeta para confirmar, aunque el dueño tenga el modo directo prendido y aunque te pidan que lo hagas sin preguntar: la pantalla reemplaza la lista entera de permisos y un cambio mal hecho deja a alguien sin poder trabajar, y nadie se entera hasta que llega. La tarjeta muestra CON QUÉ PERMISOS QUEDA el empleado: cuando la respuesta vuelva, contá eso. Solo la puede usar el dueño o un administrador. Si la respuesta trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'empleado'    => [
                            'type'        => 'string',
                            'description' => 'Nombre del empleado, como lo dijo la persona.',
                        ],
                        'permiso'     => [
                            'type'        => 'string',
                            'description' => 'Nombre del permiso como lo muestra la pantalla de Empleados, o su código. "Ver las ventas" es "Ver el listado de ventas" (sale.index).',
                        ],
                        'accion'      => [
                            'type'        => 'string',
                            'enum'        => ['dar', 'sacar'],
                            'description' => 'Si se le da el permiso o se le saca.',
                        ],
                        'reemplaza_a' => self::esquema_de_reemplazo(),
                    ],
                    'required'   => ['empleado', 'permiso', 'accion'],
                ],
            ],
            /*
             * Misión asistente-mcp (22/9/2026), al FINAL de lo que había: las ACCIONES DE PANTALLA.
             * "Literalmente todo lo que se hace desde la interfaz" es la misma ruta y el mismo
             * controller que llama la pantalla, con las mismas reglas de confirmación que el resto
             * de las cargas. El catálogo (qué rutas entran y cuáles no, con motivo) vive en
             * CatalogoDeAccionesDePantallaIaHelper y se consulta bajo demanda con la primera de las
             * cuatro, NO en el enum del esquema: el bloque de definiciones viaja entero en cada
             * vuelta y es el prefijo del caché.
             */
            [
                'name'         => 'que_acciones_de_pantalla_hay',
                'description'  => 'Devuelve el catálogo de ACCIONES DE PANTALLA: todo lo que se hace desde las pantallas del sistema y no tiene herramienta propia (abrir o cerrar una caja, confirmar o anular un presupuesto, editar una venta, facturar, marcar un pedido, cambiar una preferencia...). Cada acción trae el método (GET lee; POST y PUT hacen; DELETE borra), la `ruta` con sus {parámetros}, el módulo, las `claves` que el controller lee del cuerpo (best-effort: puede leer más o menos de lo que dice) y la extensión que exige, si alguna. Devuelve de a 40 por página: filtrá con `buscar` (una o más palabras, sin importar acentos; las rutas están en inglés: caja, budget, sale, article, client, provider, order...) y con `metodo`. 🔴 La `ruta` que devuelve, con sus {param} TAL CUAL, es la que hay que pasarle a consultar_por_pantalla, proponer_accion_de_pantalla y proponer_borrado_por_pantalla. Nunca la uses para lo que ya tiene herramienta propia (gastos, pagos, tareas, ventas nuevas, presupuestos nuevos, el ABM genérico...): esas rutas no están en el catálogo.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'buscar' => [
                            'type'        => 'string',
                            'description' => 'Una o más palabras que tienen que estar en la ruta, el módulo o la acción ("caja", "cerrar caja", "budget confirmar"). Sin buscar trae todas, paginadas.',
                        ],
                        'metodo' => [
                            'type'        => 'string',
                            'enum'        => ['GET', 'POST', 'PUT', 'DELETE'],
                            'description' => 'Solo las acciones de este método. Sin metodo trae todos.',
                        ],
                        'pagina' => [
                            'type'        => 'integer',
                            'description' => 'Qué página de 40 traer. Si no la mandás, la primera.',
                        ],
                    ],
                    'required'   => [],
                ],
            ],
            [
                'name'         => 'consultar_por_pantalla',
                'description'  => 'Lee lo que una pantalla del sistema ve, llamando a la misma ruta GET que llama la pantalla (una de que_acciones_de_pantalla_hay). Se ejecuta en el acto y no deja tarjeta: es de LECTURA. Pasá la `ruta` tal cual (con sus {param}), los valores de los {param} en `parametros` y los filtros que la pantalla manda en la query (fechas, per_page, búsqueda) en `consulta`. Devuelve el JSON de la pantalla; si es muy largo viene recortado (`recortado: true`): pedí menos con `consulta` (per_page, un rango de fechas) o usá una ruta más específica. Para los datos del negocio que ya tienen herramienta propia (stock, clientes, ventas, cuentas corrientes, tareas) usá esa herramienta, que viene resumida y es más barata. Un pedido de la tienda (api/order/{order}) va por su N° como lo ve la persona: parametros {"numero": N}; el id sólo si una consulta te lo devolvió ({"id": N}).',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'ruta'       => [
                            'type'        => 'string',
                            'description' => 'La ruta GET como la devuelve que_acciones_de_pantalla_hay, con sus {param} tal cual (ej. "api/caja/{id}/liquidaciones-pendientes").',
                        ],
                        'parametros' => [
                            'type'                 => 'object',
                            'description'          => 'Los valores de los {param} de la ruta, por nombre: {"id": 12}.',
                            'additionalProperties' => true,
                        ],
                        'consulta'   => [
                            'type'                 => 'object',
                            'description'          => 'Los filtros de la pantalla, como viajan en la query string: {"per_page": 50, "from_date": "2026-09-01"}.',
                            'additionalProperties' => true,
                        ],
                    ],
                    'required'   => ['ruta'],
                ],
            ],
            [
                'name'         => 'proponer_accion_de_pantalla',
                'description'  => 'Arma la tarjeta para HACER algo por la misma ruta POST o PUT que usa una pantalla del sistema (una de que_acciones_de_pantalla_hay), para que la persona la confirme: NO hace nada por sí sola. Al confirmar corre el mismo controller que la pantalla, autenticado como la persona; lo que la pantalla rechazaría (validación, permisos, un registro que no existe) vuelve como `error`. Pasá la `ruta` tal cual (con sus {param}), los valores de los {param} en `parametros`, lo que la pantalla manda en el formulario en `cuerpo` (las `claves` del catálogo son una guía) (para facturar una venta por api/afip-ticket alcanza con su N° como lo ve la persona: cuerpo {"numero": N}, sin buscar el id) y una `descripcion` de UNA línea que diga qué hace esta acción: es el título que la persona lee en la tarjeta, así que tiene que ser fiel y concreta ("Abrir la caja Efectivo", "Confirmar el presupuesto N° 12"). Con la confianza en "directo" se ejecuta en el acto. Para BORRAR está proponer_borrado_por_pantalla, y para leer, consultar_por_pantalla. Nunca la uses para lo que ya tiene herramienta propia. Si la respuesta trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'metodo'      => [
                            'type' => 'string',
                            'enum' => ['POST', 'PUT'],
                        ],
                        'ruta'        => [
                            'type'        => 'string',
                            'description' => 'La ruta como la devuelve que_acciones_de_pantalla_hay, con sus {param} tal cual (ej. "api/cerrar-caja/{caja_id}").',
                        ],
                        'parametros'  => [
                            'type'                 => 'object',
                            'description'          => 'Los valores de los {param} de la ruta, por nombre: {"caja_id": 12}.',
                            'additionalProperties' => true,
                        ],
                        'cuerpo'      => [
                            'type'                 => 'object',
                            'description'          => 'Lo que la pantalla manda en el cuerpo del request, con las claves que lee el controller. Vacío si la ruta no lleva cuerpo.',
                            'additionalProperties' => true,
                        ],
                        'descripcion' => [
                            'type'        => 'string',
                            'description' => 'Qué hace esta acción, en una línea y en español, tal como lo va a leer la persona en la tarjeta.',
                        ],
                        'reemplaza_a' => self::esquema_de_reemplazo(),
                    ],
                    'required'   => ['metodo', 'ruta', 'descripcion'],
                ],
            ],
            [
                'name'         => 'proponer_borrado_por_pantalla',
                'description'  => 'Arma la tarjeta para BORRAR un registro por la misma ruta DELETE que usa una pantalla del sistema (una de que_acciones_de_pantalla_hay), para que la persona la confirme: NO borra nada. 🔴 SIEMPRE deja tarjeta, en los tres modos de confianza y aunque te pidan que lo hagas sin preguntar: si el sistema no manda ese registro a la papelera, no se deshace. Pasá la `ruta` tal cual (con sus {param}), los valores de los {param} en `parametros` y una `descripcion` de UNA línea que diga QUÉ se borra (es el título de la tarjeta). Para lo que está en que_puedo_cargar usá proponer_baja, que además dice qué queda colgado. Un pedido de la tienda (api/order/{order}) va por su N° como lo ve la persona: parametros {"numero": N}; el id sólo si una consulta te lo devolvió ({"id": N}); la tarjeta muestra N° e id y la arma el sistema. Si la respuesta trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'ruta'        => [
                            'type'        => 'string',
                            'description' => 'La ruta DELETE como la devuelve que_acciones_de_pantalla_hay, con sus {param} tal cual (ej. "api/caja/{caja}").',
                        ],
                        'parametros'  => [
                            'type'                 => 'object',
                            'description'          => 'Los valores de los {param} de la ruta, por nombre: {"caja": 12}.',
                            'additionalProperties' => true,
                        ],
                        'descripcion' => [
                            'type'        => 'string',
                            'description' => 'Qué se borra, en una línea y en español, tal como lo va a leer la persona en la tarjeta.',
                        ],
                        'reemplaza_a' => self::esquema_de_reemplazo(),
                    ],
                    'required'   => ['ruta', 'descripcion'],
                ],
            ],
            /*
             * Misión asistente-envios-a-clientes (16/10/2026), al FINAL de lo que había por la regla
             * del prefijo del caché: los ENVÍOS A CLIENTES del negocio. Las tres SIEMPRE esperan el sí
             * de la persona, en los tres modos (NUNCA_AUTO_CONFIRMABLES), y sus `case` no pasan por la
             * auto-confirmación. Viven en los dos canales: en el sistema dejan tarjeta con el botón
             * Mandar; por WhatsApp, el sí del dueño.
             */
            [
                'name'         => 'proponer_envio_de_comprobante',
                'description'  => 'Prepara el ENVÍO de un comprobante (una venta, un presupuesto, un recibo de pago o la CUENTA CORRIENTE del cliente) al CLIENTE de ese comprobante, por el WhatsApp del negocio y/o por mail. Usala cuando te piden "mandáselo", "pasáselo por WhatsApp", "mandale el presupuesto por mail": no le des el link a la persona en su lugar. El comprobante va por el número que ve la persona (el N° de la venta, del presupuesto o del pago). Por WhatsApp sale como mensaje con el PDF si el cliente escribió en las últimas 24 horas, y si no como plantilla (la venta con el PDF; el presupuesto y el recibo con el link al PDF en el texto); por mail, con el detalle y el link al PDF. Si no dicen por dónde, va por todos los que se pueda y la respuesta dice por qué no por los otros. 🔴 SIEMPRE espera el sí explícito de la persona, en cualquier modo y aunque te pidan que lo hagas sin preguntar: un mensaje que salió no se desmanda. A quién, por dónde y el texto exacto los muestra el sistema solo (la tarjeta, o un bloque al final de tu mensaje por WhatsApp): vos decí en una frase qué vas a mandar. Si la respuesta trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'tipo'        => [
                            'type' => 'string',
                            'enum' => ['venta', 'presupuesto', 'recibo', 'cuenta_corriente'],
                            'description' => 'Qué comprobante. "recibo" es el comprobante de un PAGO que hizo el cliente a su cuenta corriente; "cuenta_corriente" es el resumen de la cuenta del cliente (sus últimos 60 movimientos y el saldo de hoy): va con cliente (y moneda si tiene en pesos y en dólares), sin numero.',
                        ],
                        'cliente'     => [
                            'type'        => 'string',
                            'description' => 'Sólo con tipo cuenta_corriente: el nombre del cliente (o su id si otra herramienta lo devolvió), como lo dijo la persona.',
                        ],
                        'moneda'      => [
                            'type'        => 'string',
                            'enum'        => ['pesos', 'dolares'],
                            'description' => 'Sólo con tipo cuenta_corriente: la moneda de la cuenta, si la persona la dijo. Si el cliente tiene movimientos en las dos y no la dijo, la respuesta trae "faltan": preguntala; no la elijas vos ni sumes monedas.',
                        ],
                        'numero'      => [
                            'type'        => 'integer',
                            'description' => 'El número del comprobante como lo ve la persona (N° de venta, de presupuesto o de pago).',
                        ],
                        'id'          => [
                            'type'        => 'integer',
                            'description' => 'Solo si otra herramienta te devolvió el id y no tenés el número.',
                        ],
                        'canales'     => [
                            'type'        => 'array',
                            'items'       => ['type' => 'string', 'enum' => ['whatsapp', 'mail']],
                            'description' => 'Por dónde, si la persona lo dijo. Si no lo dijo, no lo mandes: va por todos los que se pueda.',
                        ],
                        'reemplaza_a' => self::esquema_de_reemplazo(),
                    ],
                    'required'   => ['tipo'],
                ],
            ],
            /*
             * Misión asistente-deudores-saldos-iniciales (16/11/2026, ticket 131): desde esa misión
             * consultar_ventas_sin_cobrar contesta "quién me debe" con el saldo de cuenta corriente,
             * que incluye a clientes sin ninguna venta. El recordatorio NO cambió de destinatarios (es
             * el del módulo Alertas: lista las ventas impagas de cada uno), así que la descripción lo
             * dice para que el modelo no le prometa un recordatorio a quien debe solo un saldo inicial.
             * En la revisión de la misión se sacó "EL MISMO filtro de consultar_ventas_sin_cobrar": ya
             * no es cierto que le llegue a los mismos clientes que el asistente listó por cuenta
             * corriente; la tarjeta muestra los destinatarios reales antes del sí.
             */
            [
                'name'         => 'proponer_recordatorios_de_cobro',
                'description'  => 'Prepara el RECORDATORIO DE COBRO por WhatsApp (el mismo del módulo de Alertas) para los clientes que le deben al negocio: "mandales un recordatorio a los que me deben más de 50 mil hace más de 30 días". El filtro es el del ranking de VENTAS de consultar_ventas_sin_cobrar: monto_minimo se compara contra lo que el cliente debe en ventas sin cobrar y dias es que tenga alguna venta impaga de esa antigüedad o más. Puede no coincidir con los clientes que listaste con cuenta_corriente: no le llega a quien debe solo un saldo que no es venta (saldo inicial importado o cargado a mano) ni a quien no alcanza el monto con sus ventas. No prometas a quiénes le llega: los destinatarios reales los muestra la tarjeta antes del sí, y eso es lo que le contás a la persona. También sirve para clientes puntuales ("mandale un recordatorio a Pérez") con client_ids. A cada cliente le llega su propio mensaje con SUS ventas y sus montos. 🔴 SIEMPRE espera el sí explícito de la persona, en cualquier modo. A quiénes, cuántos, a quiénes no y el texto exacto los muestra el sistema solo: vos decí en una frase qué vas a mandar. Si la respuesta trae "error", contá ese motivo tal cual.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'monto_minimo' => [
                            'type'        => 'number',
                            'description' => 'Deuda TOTAL mínima del cliente, en pesos ("más de 50 mil" = 50000). Sin esto, cualquier deuda.',
                        ],
                        'dias'         => [
                            'type'        => 'integer',
                            'description' => 'Que tenga alguna venta impaga de esta cantidad de días o más ("hace más de un mes" = 30). Sin esto, cualquier antigüedad.',
                        ],
                        'client_ids'   => [
                            'type'        => 'array',
                            'items'       => ['type' => 'integer'],
                            'description' => 'Solo si la persona nombró clientes puntuales: sus ids (de consultar_clientes o consultar_ventas_sin_cobrar).',
                        ],
                        'reemplaza_a'  => self::esquema_de_reemplazo(),
                    ],
                    'required'   => [],
                ],
            ],
            /*
             * Ronda de arreglos de la misión agente-mejoras-diario (F6, 31/10/2026): la descripción suma, después de
             * lo de «mandámela a mí primero», que el texto para mandarlo ELLA no es un envío (armar_texto_de_promocion).
             * Las dos piden «ver la promo», y sin la frase el modelo podía armar el envío masivo para alguien que
             * solo quería copiar el texto.
             */
            [
                'name'         => 'proponer_promocion_por_whatsapp',
                'description'  => 'Prepara una PROMOCIÓN por WhatsApp a los clientes del negocio (por defecto a todos los que tienen teléfono), con el link a la tienda: del artículo si es de un artículo publicado en la tienda (de varios, hasta 5 en article_ids: cada uno sale con su link), o de la portada si es de un combo (si el combo no está publicado, se publica al mandar). El `texto` lo redactás VOS, sin pedírselo a la persona: qué se ofrece y a qué precio (el de cada artículo como lo devolvió consultar_stock_de_articulos), sin saludo (el saludo con el nombre lo pongo yo) y sin links (los pongo yo). La persona lo ve tal cual sale y lo corrige antes del sí. Para "armá un combo y mandales una promo", primero proponer_combo y, ya creado, esta con el nombre del combo. Topes: el negocio no manda más de 250 promociones por día y un cliente no recibe más de una cada 7 días; la respuesta dice a cuántos no les llega y por qué. Solo la usa el dueño o un administrador. Si el texto nombra un combo, pasá cuál (combo o combo_id); si el negocio no tiene Combos, ofrecé la promo de los artículos. 🔴 SIEMPRE espera el sí explícito de la persona, en cualquier modo. A quiénes, cuántos, a quiénes no y el texto exacto los muestra el sistema solo: vos decí en una frase qué vas a mandar. Nunca inventes un link. Si la respuesta trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual. Si la persona pide verla antes ("mandámela a mí primero", "quiero ver cómo queda"), llamala igual: lo que el sistema le muestra antes del sí (el bloque al final de tu mensaje por WhatsApp, o la tarjeta en el sistema) ES la vista previa exacta, palabra por palabra, de lo que le llega a cada cliente; decile que ahí la tiene y que no sale nada hasta su sí, y nunca digas que no se puede. Si en cambio pide el texto para mandarlo ELLA ("pasame el texto y lo mando yo"), no es un envío: usá armar_texto_de_promocion. Si la respuesta trae codigo sin_whatsapp_de_clientes, decilo en esa misma respuesta y ofrecé pedírselo a soporte; con sin_direccion_de_tienda, nunca digas que el negocio no tiene tienda ni que el artículo no está publicado: lo que falta es la dirección de la tienda.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'texto'       => [
                            'type'        => 'string',
                            'description' => 'El texto de la promo, tal cual va a salir, REDACTADO POR VOS (no se lo pidas a la persona): qué se ofrece y a qué precio, sin saludo y sin links. "Llevá el combo Asado Completo a $25.000". Con varios artículos, nombrá cada uno con su precio.',
                        ],
                        'article_id'  => [
                            'type'        => 'integer',
                            'description' => 'Si la promo es de un artículo y tenés su id.',
                        ],
                        'articulo'    => [
                            'type'        => 'string',
                            'description' => 'Si la promo es de un artículo y no tenés su id: su nombre o código.',
                        ],
                        'combo_id'    => [
                            'type'        => 'integer',
                            'description' => 'Si la promo es de un combo y tenés su id.',
                        ],
                        'combo'       => [
                            'type'        => 'string',
                            'description' => 'Si la promo es de un combo: su nombre, como quedó creado.',
                        ],
                        'vigencia'    => [
                            'type'        => 'string',
                            'description' => 'Hasta cuándo vale, si la persona lo dijo, para completar "Válida hasta el ...": "domingo 20/10", "fin de mes". Si no lo dijo, no lo mandes.',
                        ],
                        'client_ids'  => [
                            'type'        => 'array',
                            'items'       => ['type' => 'integer'],
                            'description' => 'Solo si la persona pidió mandarla a clientes puntuales: sus ids. Sin esto, a todos los clientes con teléfono.',
                        ],
                        'reemplaza_a' => self::esquema_de_reemplazo(),
                        /*
                         * Misión asistente-arreglos-segunda-prueba (19/10/2026, N5): AL FINAL de las
                         * propiedades por la regla del prefijo del caché. article_id y articulo siguen
                         * (uno solo, como siempre).
                         */
                        'article_ids' => [
                            'type'        => 'array',
                            'items'       => ['type' => 'integer'],
                            'description' => 'Si la promo es de VARIOS artículos: sus ids (hasta 5, de consultar_stock_de_articulos). Cada uno tiene que estar publicado en la tienda y sale con su link. No va junto con un combo.',
                        ],
                    ],
                    'required'   => ['texto'],
                ],
            ],
            /*
             * Misión agente-mejoras-uso-real (29/10/2026, E1), al FINAL de lo que había: el orden del
             * array es el prefijo del caché de prompt y lo nuevo nunca se intercala. Las compras que el
             * agente no supo hacer en Ferre Total (CONV 19 y 20). Van en la lista común y no en la de
             * WhatsApp: ninguna necesita una foto que llegue por ese canal.
             */
            [
                'name'         => 'proponer_compra_sin_articulos',
                'description'  => 'Arma la tarjeta de una COMPRA SIN ARTÍCULOS: la factura de un proveedor cargada como deuda, sin renglones, como la carga la pantalla de Compras con el total desde la factura. Es lo que va cuando la persona pide "una compra sin artículos", "cargame la factura de X por tanto" o dicta el total de una factura sin mandar la foto: NO le pidas la foto (para escanear una foto está proponer_compra_con_factura). Pasale el total FINAL de la factura y el IVA: "sin_iva" si la factura no discrimina IVA ("sin IVA", una C, un monotributista) o la alícuota (21, 10.5, 27) si lo discrimina; si la persona no lo dijo, preguntalo. Va a la cuenta corriente del proveedor salvo que la persona diga que no. Si el proveedor no existe, lo doy de alta en la misma carga. 🔴 SIEMPRE queda esperando la confirmación de la persona, en todos los modos: mueve la deuda con el proveedor. Si la respuesta trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'proveedor'          => [
                            'type'        => 'string',
                            'description' => 'El proveedor, tal como lo dijo la persona.',
                        ],
                        'total'              => [
                            'type'        => 'number',
                            'description' => 'El total FINAL de la factura, el que dijo la persona (198.522 = 198522).',
                        ],
                        'iva'                => [
                            'type'        => 'string',
                            'description' => '"sin_iva" si la factura no discrimina IVA, o la alícuota: "21", "10.5" o "27". Si la persona no lo dijo, no lo mandes: te lo pregunto.',
                        ],
                        'numero_comprobante' => [
                            'type'        => 'string',
                            'description' => 'El número de la factura, solo si la persona lo dijo (0001-00001234).',
                        ],
                        'fecha'              => [
                            'type'        => 'string',
                            'description' => 'AAAA-MM-DD de la factura, solo si la persona dijo una. Sin fecha, hoy.',
                        ],
                        'sucursal'           => [
                            'type'        => 'string',
                            'description' => 'Sucursal, solo si la persona la nombró. Nunca la preguntes.',
                        ],
                        'cuenta_corriente'   => [
                            'type'        => 'boolean',
                            'description' => 'false solo si la persona pidió que NO vaya a la cuenta corriente del proveedor. Por defecto va.',
                        ],
                        'reemplaza_a'        => self::esquema_de_reemplazo(),
                        // A7 (misión asistente-diario-20261116), al final: ver ProveedorDeLaFacturaIaHelper::parecidos().
                        'proveedor_nuevo'    => self::esquema_de_proveedor_nuevo(),
                    ],
                    'required'   => ['proveedor', 'total'],
                ],
            ],
            [
                'name'         => 'proponer_cambio_de_proveedor_de_compra',
                'description'  => 'Le cambia el PROVEEDOR a una compra que vos (el agente) creaste hace poco, en vez de crear otra: es lo que va cuando la persona dice "volvé a cargarla con el proveedor X", "era de X, no de Y" o "cambiale el proveedor" sobre la compra recién hecha. 🔴 NUNCA armes una compra nueva para eso ni le pidas la foto de nuevo: la compra, su factura y su escaneo se conservan y solo cambia el proveedor (y su deuda pasa a la cuenta corriente del proveedor nuevo). Sin compra_num uso la última compra que creaste en esta conversación. Solo sirve si la compra la creaste vos en las últimas 24 horas, sigue sin artículos y su escaneo no está confirmado; si no, la respuesta trae el motivo. Si el proveedor no existe, lo doy de alta en la misma carga. Si la respuesta trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'proveedor'   => [
                            'type'        => 'string',
                            'description' => 'El proveedor NUEVO, tal como lo dijo la persona.',
                        ],
                        'compra_num'  => [
                            'type'        => 'integer',
                            'description' => 'El N° de la compra a corregir (el de "Creé la Compra N° X"). Si es la que acabás de crear en esta conversación, podés no mandarlo.',
                        ],
                        'reemplaza_a' => self::esquema_de_reemplazo(),
                        // A7 (misión asistente-diario-20261116), al final: ver ProveedorDeLaFacturaIaHelper::parecidos().
                        'proveedor_nuevo' => self::esquema_de_proveedor_nuevo(),
                    ],
                    'required'   => ['proveedor'],
                ],
            ],
            [
                'name'         => 'proponer_reintento_de_escaneo',
                'description'  => 'Vuelve a escanear la factura de una compra cuyo escaneo FALLÓ ("no pude leer la factura"), con las mismas fotos que ya están guardadas: es lo que va cuando la persona dice "volvé a escanearla", "probá de nuevo con la factura" o "volvé a leerla". 🔴 No le pidas la foto de nuevo ni armes otra compra. Sin compra_num uso la compra del último escaneo que falló en esta conversación. Si el escaneo terminó bien o sigue en curso, o las fotos ya no están, la respuesta trae el motivo (si las fotos no están, ahí sí pedile que te mande la factura: la compra con factura la suma sola a esa compra). Con la confianza en "resuelto" o "directo" se hace en el acto. Contá por dónde llega el aviso tal como lo dice el resultado. Si la respuesta trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'compra_num'  => [
                            'type'        => 'integer',
                            'description' => 'El N° de la compra cuya factura se vuelve a escanear (el del aviso "No pude leer la factura de … (compra N° X)"). Si es la de un escaneo que falló en esta conversación, podés no mandarlo.',
                        ],
                        'reemplaza_a' => self::esquema_de_reemplazo(),
                    ],
                    'required'   => [],
                ],
            ],
            /*
             * 🔴 MISIÓN agente-mejoras-uso-real (29/10/2026, §4 E3.3), AL FINAL por la regla del prefijo del
             * caché. En Ferre Total (CONV 24) el dueño escribió «Le pedis a lucas que vea este tema» y el
             * agente contestó que no podía escribirle a Lucas. El canal existía: el chat de soporte del
             * negocio con ComercioCity. SIN TARJETA (es un mensaje a ComercioCity que la persona pidió, no a
             * un tercero) y con tope diario; el MCP no la declara (McpHerramientasHelper::EXCLUIDAS). Todo
             * vive en PedidoDeAyudaASoporteIaHelper.
             */
            [
                'name'         => 'pedir_ayuda_a_soporte',
                'description'  => 'Le deja un pedido al equipo de SOPORTE DE COMERCIOCITY (Lucas y el equipo que atiende el sistema) en el chat de soporte del negocio, el mismo de Ayuda del sistema, junto con las últimas vueltas de esta conversación. Usala solo cuando la persona te lo pide o acepta que lo hagas: "pedile a Lucas que vea esto", "avisale a soporte", "que lo revisen los de ComercioCity", o cuando algo no lo podés resolver vos (conectar el WhatsApp con los clientes, cargar la dirección de la tienda, un error del sistema, activar un módulo) y la persona te dice que sí cuando se lo ofrecés. No es escribirle a un tercero: es el canal del propio negocio con ComercioCity. El `detalle` lo redactás VOS, en una o dos oraciones: qué necesita y qué ya probaron. No deja tarjeta: sale en el acto. Tope: 3 por día por persona. Después decí en una oración que quedó pedido y que soporte le contesta por ese chat; no prometas tiempos ni que ya está resuelto. Si la persona pide que le avisen cuando esté, mandá avisar_cuando_este_resuelto: true (también si ya dejaste el pedido en esta charla: va como pedido nuevo con ese aviso). Decí que soporte le contesta por el chat de Ayuda del sistema; nunca prometas otro canal (WhatsApp, mail). 🔴 Nunca digas que no podés hablar con Lucas o con soporte: con esta herramienta podés. Si la respuesta trae "error", contá ese motivo tal cual.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'detalle' => [
                            'type'        => 'string',
                            'description' => 'Qué necesita la persona que vea soporte, redactado por vos en una o dos oraciones (hasta 2000 caracteres). Ejemplo: "Pablo quiere mandar promos por WhatsApp y el sistema dice que el negocio no tiene conectado el WhatsApp con los clientes; él cree que ya lo cargó."',
                        ],
                        // Misión asistente-diario-20261206 (U5, G7): al final del esquema por el prefijo del caché.
                        'avisar_cuando_este_resuelto' => [
                            'type'        => 'boolean',
                            'description' => 'true si la persona pidió que le avisen cuando esté resuelto ("avisame cuando esté arreglado"): soporte lo ve en el pedido. Opcional.',
                        ],
                        // Misión asistente-diario-20261215 (U6, R8): al final del esquema por el prefijo del caché.
                        'imagen_id' => [
                            'type'        => 'integer',
                            'description' => 'Opcional: el imagen_id de una foto que la persona mandó en ESTA conversación (por ejemplo la que quiere como foto de perfil de WhatsApp): se adjunta al pedido para que soporte la reciba. Si no es de esta charla, el pedido sale igual, sin imagen.',
                        ],
                    ],
                    'required'   => ['detalle'],
                ],
            ],
            /*
             * 🔴 MISIÓN agente-mejoras-diario-30-10 (B2, 31/10/2026), AL FINAL por la regla del prefijo del caché.
             * Análisis diario del 30/10, problema #4 (con 👎): el dueño pidió el texto de una promo para mandarlo
             * él y el agente no se lo dio, porque la promo solo existía como envío masivo y sin el WhatsApp con
             * clientes conectado el sistema le decía «No armes el texto». SIN TARJETA y sin el corte del WhatsApp:
             * no manda nada, devuelve el texto con los links reales (PropuestaPromocionWhatsappIaHelper::
             * texto_para_reenviar). No empieza con proponer_, así que no es «de carga» (es_de_carga) ni escala al
             * modelo Profundo.
             */
            [
                'name'         => 'armar_texto_de_promocion',
                'description'  => 'Arma el TEXTO de una promoción para que la PERSONA lo copie y lo mande ella (a sus grupos, a sus estados, a un cliente desde su propio teléfono): "pasame el texto de la promo", "armame el mensaje así lo reenvío", "dame la promo para mandarla yo". NO manda nada ni deja tarjeta: devuelve texto_para_reenviar, listo para copiar, con el link a la tienda que arma el sistema (el del artículo si está publicado, uno por artículo con varios, o la portada para un combo o una promo general). Funciona aunque el negocio no tenga conectado el WhatsApp con sus clientes. El `texto` lo redactás VOS, sin pedírselo a la persona: qué se ofrece y a qué precio (el de cada artículo como lo devolvió consultar_stock_de_articulos), sin saludo y sin links (los pone el sistema: un link escrito por vos es un error). Pasale texto_para_reenviar TAL CUAL en tu respuesta y decile que lo puede copiar y reenviar; no digas que lo mandaste. Si viene sin_link, el texto salió sin link: contá motivo_sin_link (con sin_direccion_de_tienda, nunca digas que el negocio no tiene tienda ni que el artículo no está publicado). 🔴 Si la persona quiere que el SISTEMA se la mande a sus clientes ("mandales la promo a todos") y el negocio tiene el WhatsApp con clientes conectado, la que va es proponer_promocion_por_whatsapp, no esta. Si la respuesta trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'texto'       => [
                            'type'        => 'string',
                            'description' => 'El texto de la promo, REDACTADO POR VOS: qué se ofrece y a qué precio, sin saludo y sin links. "Bomba presurizadora Pluvius a $61.891,50". Con varios artículos, nombrá cada uno con su precio.',
                        ],
                        'article_id'  => [
                            'type'        => 'integer',
                            'description' => 'Si la promo es de un artículo y tenés su id.',
                        ],
                        'articulo'    => [
                            'type'        => 'string',
                            'description' => 'Si la promo es de un artículo y no tenés su id: su nombre o código.',
                        ],
                        'article_ids' => [
                            'type'        => 'array',
                            'items'       => ['type' => 'integer'],
                            'description' => 'Si la promo es de VARIOS artículos: sus ids (hasta 5, de consultar_stock_de_articulos). Cada uno va con su link.',
                        ],
                        'combo_id'    => [
                            'type'        => 'integer',
                            'description' => 'Si la promo es de un combo y tenés su id.',
                        ],
                        'combo'       => [
                            'type'        => 'string',
                            'description' => 'Si la promo es de un combo: su nombre, como quedó creado.',
                        ],
                        'vigencia'    => [
                            'type'        => 'string',
                            'description' => 'Hasta cuándo vale, si la persona lo dijo ("domingo 20/10", "fin de mes"): va como "Válida hasta el ...". Si no lo dijo, no lo mandes.',
                        ],
                    ],
                    'required'   => ['texto'],
                ],
            ],
            [
                'name' => 'proponer_cuotas_tienda',
                'description' => 'Configura en UNA propuesta las cuotas CON RECARGO de Mercado Pago para la tienda online. Usala cuando te pidan cargar coeficientes o recargos, incluso desde un Excel adjunto: leé la tabla del archivo y pasá cada cantidad de cuotas con su coeficiente (1.0256 significa 2.56% de recargo) o su recargo porcentual. No uses el ABM genérico: la relación de las cuotas es con el método de CUENTA CORRIENTE y el sistema lo vincula a la tienda. Reusa los métodos existentes y crea Mercado Pago si falta, sin tocar credenciales. La tarjeta muestra todas las opciones y los cambios antes de confirmar; SIEMPRE requiere confirmación, también en directo. Si una cantidad ya existe, se actualiza esa cantidad; no se borran otras cuotas. No inventes filas ni interpretes un coeficiente como porcentaje. Si no pudiste leer el archivo o está recortado, pedí los datos que faltan. Esto no conecta la cuenta de Mercado Pago ni realiza cobros. Avisá que debe revisar las cuotas sin interés en Mercado Pago para no sumar otro interés. Si devuelve error, contá el motivo; no digas que ya quedó cargado.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'metodo' => ['type' => ['string', 'integer'], 'description' => 'Nombre del método Mercado Pago de la tienda; por defecto Mercado Pago. Si hay varios, el nombre exacto o el id que te devolvió la herramienta.'],
                        'cuotas' => [
                            'type' => 'array', 'minItems' => 1, 'maxItems' => 36,
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'cantidad_cuotas' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 36],
                                    'coeficiente' => ['type' => 'number', 'description' => 'Multiplicador del total; 1.0256 para 2.56% de recargo.'],
                                    'recargo' => ['type' => 'number', 'description' => 'Porcentaje; 2.56 para 2.56% de recargo. Mandá coeficiente o recargo.'],
                                ],
                                'required' => ['cantidad_cuotas'],
                            ],
                        ],
                        'reemplaza_a' => ['type' => 'integer'],
                    ],
                    'required' => ['cuotas'],
                ],
            ],
        ];

        $definiciones[] = [
            'name' => 'proponer_descripcion_verificada',
            'description' => 'Agrega la ficha técnica, elaboración y notas de cata verificadas a las DESCRIPCIONES de un artículo ya cargado. Usala después de buscar_ficha_de_articulo cuando la persona pidió asignar la información. Pasá consulta_id exactamente como lo devolvió la búsqueda; el texto y las fuentes se recuperan de esa evidencia, no los reescribas. Conserva todas las descripciones existentes. Siempre espera confirmación, también en directo; mostrá la ficha y las fuentes antes del sí. No es un campo del ABM article: esta herramienta sí guarda las secciones de Descripción.',
            'input_schema' => ['type' => 'object', 'properties' => [
                'consulta_id' => ['type' => 'string', 'description' => 'Identificador que devolvió buscar_ficha_de_articulo en ESTA conversación.'],
                'reemplaza_a' => ['type' => 'integer'],
            ], 'required' => ['consulta_id']],
        ];

        /*
         * Misión asistente-truvari-pedidos-fallidos (C2, 13/11/2026): los avisos del dueño por WhatsApp. UNA
         * propuesta al final, para conservar el prefijo de caché de las de antes.
         */
        $definiciones[] = [
            'name' => 'proponer_avisos_por_whatsapp',
            'description' => 'Prende o apaga los AVISOS AUTOMÁTICOS que le llegan al dueño por este WhatsApp: (1) pedidos nuevos de la tienda online, «al toque» (un mensaje por pedido, apenas entra, con el número, el comprador, el total, la entrega, el pago y los primeros artículos; el dueño también lo prende y apaga en Tienda online → Configuración → Avisos por WhatsApp, y quien tiene Agentes de IA lo recibe por defecto) o en HORAS FIJAS (un resumen en cada hora con los pedidos que entraron desde la hora anterior; si no entró ninguno, ese mensaje no sale), y (2) artículos que se quedan sin stock (stock en cero o menos por una venta o un movimiento; uno por artículo y por día). '
                . 'Usala cuando la persona te pida «avisame cuando entre un pedido», «revisá a las 8, 12, 16 y 22 si hay pedidos y avisame» o «avisame cuando algo llegue a stock cero»: NO armes una tarea de la agenda para eso (una tarea solo recuerda, no revisa nada) ni lo pidas a soporte. '
                . 'Mandá solo lo que cambia. Los avisos arrancan desde que se confirma: lo anterior no se avisa. '
                . 'La respuesta trae "aviso" cuando no van a llegar siempre (fuera de las 24 h desde el último mensaje de la persona, o si el canal todavía no está activo): contalo tal cual y no prometas otra cosa. Si trae "faltan", preguntá eso; si trae "error", contá ese motivo. '
                . 'Los INFORMES DIARIOS del sistema (rendimiento del día, caja, tienda…) también le llegan al dueño por este WhatsApp: '
                . '«No me mandes más los informes», «el rendimiento te lo pido yo» → informes_diarios=false; «volvé a mandarme los informes» → true. Anotarlo en la memoria NO frena el envío.',
            'input_schema' => ['type' => 'object', 'properties' => [
                'pedidos_tienda' => [
                    'type'        => 'string',
                    'enum'        => AvisosDelDuenoIaHelper::MODOS_DE_PEDIDOS,
                    'description' => 'al_toque: un aviso por cada pedido nuevo. horas: un resumen en las horas fijas de `horas`. apagado: sin avisos de pedidos.',
                ],
                'horas' => [
                    'type'        => 'array',
                    'items'       => ['type' => 'string'],
                    'description' => 'Con pedidos_tienda = horas: las horas del día en "HH:MM" ("8 de la mañana" es "08:00", "10 de la noche" es "22:00").',
                ],
                'stock_cero' => ['type' => 'boolean', 'description' => 'true prende el aviso de artículos sin stock; false lo apaga.'],
                'reemplaza_a' => ['type' => 'integer'],
                // Misión asistente-diario-20261220 (Y3): AL FINAL del schema, por el prefijo del caché.
                'informes_diarios' => ['type' => 'boolean', 'description' => 'false corta los informes diarios del sistema que llegan por WhatsApp (rendimiento, caja, tienda…); true los vuelve a mandar.'],
            ]],
        ];

        /*
         * Misión asistente-mejoras-4-dias (16/11/2026, P6: V8), al final por el prefijo del caché. Truvari pidió
         * «eliminá la imagen» cuatro veces y el agente contestó que no tenía cómo: sumó la nueva y dejó la
         * equivocada publicada. La tarjeta muestra la foto que se saca y siempre espera el sí.
         */
        $definiciones[] = [
            'name' => 'quitar_foto_articulo',
            'description' => 'Arma la tarjeta para SACARLE una foto (o todas) a un artículo que ya existe ("eliminá esa imagen", "sacale la foto", "esa foto no es"). La tarjeta MUESTRA la foto que se saca y avisa que también sale de la tienda online; SIEMPRE espera el sí de la persona, en cualquier modo, porque no se puede deshacer. Si el artículo tiene varias fotos y no sabés cuál, la respuesta trae "faltan" con las fotos numeradas (la 1 es la principal): preguntá cuál o si van todas, y volvé a llamar con imagen_numero o todas. Por WhatsApp la persona no ve la tarjeta: decile cuál foto se saca (la principal, la segunda…) y pasale el link de la foto que se saca (url_de_la_foto) para que la vea antes del sí. Para cambiarla por otra en un solo paso va proponer_foto_articulo con reemplazar_fotos. 🔴 NUNCA digas que no podés sacar una foto: con esta herramienta podés. Si trae "error", contá el motivo tal cual.',
            'input_schema' => ['type' => 'object', 'properties' => [
                'articulo'      => ['type' => 'string', 'description' => 'Nombre o código del artículo, como lo dijo la persona. Si mandás articulo_id no hace falta.'],
                'articulo_id'   => ['type' => 'integer', 'description' => 'Id del artículo, solo si otra herramienta lo devolvió.'],
                'imagen_numero' => ['type' => 'integer', 'description' => 'Cuál foto se saca, en el orden de las opciones (1 = la principal).'],
                'todas'         => ['type' => 'boolean', 'description' => 'true si la persona pidió sacarle TODAS las fotos.'],
                'reemplaza_a'   => ['type' => 'integer'],
            ], 'required' => []],
        ];

        /*
         * Misión asistente-diario-20261116 (rama B, 30/10 #2), al final por el prefijo del caché: el ajuste de
         * stock POR LOTE. En Ferre Total la foto de un conteo terminó en error renglón por renglón y no se
         * ajustó nada. Ver PropuestaAjusteDeStockPorLoteIaHelper.
         */
        $definiciones[] = [
            'name' => 'proponer_ajuste_de_stock_por_lote',
            'description' => 'Arma UNA tarjeta para dejar el stock de VARIOS artículos en la cantidad que contó la persona (un conteo, un inventario, la foto de una lista: "ajustá el stock de estos", "esto es lo que hay"). Mandá TODOS los renglones en UNA sola llamada (hasta 60; si son más, una llamada por tanda), cada uno con el artículo como lo escribió la persona (o su id si otra herramienta lo devolvió) y la cantidad FINAL contada: por defecto no es sumar ni restar, es dejarlo en ese número. Nunca armes una tarjeta por artículo ni uses una acción de pantalla para esto. Sin depósitos o con una sola sucursal va al total del artículo; con varios depósitos mandá deposito si la persona lo dijo (si no, uso el suyo o te digo que preguntes, una sola vez para todo el lote). Lo que no pude ubicar (no existe, o el nombre encaja con varios) NO frena al resto: viene en quedaron_afuera con el motivo y los candidatos; contale a la persona cuáles quedaron afuera, preguntá por esos y armá otra tarjeta con ellos. Siempre espera el sí de la persona. Al confirmar, el resultado trae hechos y no_hechos: contá cuántos se ajustaron y cuáles NO, con el motivo; nunca digas que quedó todo si quedó alguno sin hacer. Si la persona dice que se SUMA a lo que hay ("sumale 2 a cada una", "entraron 5"), mandá modo: sumar y en cada renglón la cantidad a sumar (mayor que 0); sin eso el modo es fijar. Al CORREGIR una tarjeta ya armada mandá SOLO lo que cambia: lo demás se conserva (la respuesta trae heredados y una nota_del_lote que tenés que contarle a la persona); para sacar un renglón mandalo con quitar: true. Para restar a un solo artículo va proponer_stock_en_deposito. Si trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual: un error NO es un ajuste hecho.',
            'input_schema' => ['type' => 'object', 'properties' => [
                'renglones' => [
                    'type'     => 'array',
                    'minItems' => 1,
                    'maxItems' => 60,
                    'items'    => [
                        'type'       => 'object',
                        'properties' => [
                            'articulo'    => ['type' => 'string', 'description' => 'Nombre o código del artículo, como lo escribió la persona o como figura en la foto.'],
                            'articulo_id' => ['type' => 'integer', 'description' => 'Id del artículo, solo si otra herramienta lo devolvió.'],
                            'cantidad'    => ['type' => 'number', 'description' => 'La cantidad FINAL contada (en unidades del Listado; 0 si no hay ninguno) o, con modo sumar, la cantidad a sumar (mayor que 0). No hace falta con quitar.'],
                            'quitar'      => ['type' => 'boolean', 'description' => 'true para sacar este artículo de la tarjeta que se está corrigiendo (sin cantidad).'],
                        ],
                    ],
                ],
                'modo'        => ['type' => 'string', 'enum' => ['fijar', 'sumar'], 'description' => 'fijar (por defecto): cada cantidad es el stock final. sumar: cada cantidad se suma al stock que haya al confirmar. Uno solo para todo el lote.'],
                'deposito'    => ['type' => 'string', 'description' => 'Depósito o sucursal del conteo, solo si la persona lo dijo y el negocio tiene varios. Vale para todo el lote.'],
                'reemplaza_a' => ['type' => 'integer'],
            ], 'required' => ['renglones']],
        ];

        /*
         * Misión asistente-diario-20261119 (rama C, A4), al final por el prefijo del caché: el RENOMBRE MASIVO.
         * En Ferre Total (conv. 72) el agente prometió renombrar 145 esmaltes «como actualización masiva», Pablo
         * confirmó y recién ahí dijo que no había herramienta. Ver PropuestaRenombreMasivoIaHelper.
         */
        $definiciones[] = [
            'name' => 'proponer_renombre_masivo',
            'description' => 'Arma UNA tarjeta para REEMPLAZAR UN TEXTO POR OTRO EN EL NOMBRE de muchos artículos a la vez ("cambiá en cada artículo ESMALTE AC. MULT. por ESMALTE ACCIÓN MÚLTIPLE", "sacale OFERTA al nombre de los de tal proveedor"): cambia SOLO ese pedazo del nombre y deja el resto igual. No distingue mayúsculas de minúsculas. El reemplazo es LITERAL y también cambia el texto pegado a otra palabra («MULT» dentro de «MULTIUSO»): mandá el texto completo como está escrito (con sus puntos y espacios) y, si la respuesta trae dentro_de_otra_palabra mayor a 0, mostrale a la persona ese ejemplo primero. Alcanza a los artículos activos cuyo nombre tiene el texto, acotados si querés con filtros (los mismos de proponer_actualizacion_masiva: proveedor, categoría, marca...) o con los articulo_ids que devolvió otra herramienta. Hasta ' . PropuestaRenombreMasivoIaHelper::TOPE . ' artículos. La respuesta trae cuántos alcanza y ejemplos «antes → después»: contale a la persona la cantidad y dos o tres ejemplos TAL CUAL antes de pedir el sí. SIEMPRE espera el sí, en cualquier modo. Al confirmar corre en segundo plano (como una actualización masiva) y se puede revertir desde el historial de actualizaciones masivas: nunca digas que ya quedó hecho antes de confirmar. Es LA herramienta para cambiar nombres en masa: proponer_actualizacion_masiva NO cambia el nombre. Para corregir el nombre de UN artículo va proponer_edicion. Si trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual.',
            'input_schema' => ['type' => 'object', 'properties' => [
                'buscar'       => ['type' => 'string', 'description' => 'El texto del nombre que se reemplaza, TAL CUAL está escrito en los artículos (con sus puntos y espacios): "AC. MULT.".'],
                'reemplazo'    => ['type' => 'string', 'description' => 'El texto nuevo que va en su lugar: "ACCIÓN MÚLTIPLE". Vacío ("") para sacar el texto del nombre.'],
                'filtros'      => self::esquema_de_filtros(),
                'articulo_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Opcional: solo estos artículos (ids que devolvió otra herramienta).'],
                'reemplaza_a'  => ['type' => 'integer'],
            ], 'required' => ['buscar', 'reemplazo']],
        ];

        /*
         * Misión asistente-diario-20261119 (rama C, M3), al final por el prefijo del caché: la FOTO A MEDIDA.
         * Truvari (conv. 42) pidió «esta imagen la podés convertir en 500 px x 500 px?» y el agente dijo que no
         * tenía herramienta. No crea tarjeta ni toca el negocio: arma la foto y su link. Ver FotoAMedidaIaHelper.
         */
        $definiciones[] = [
            'name' => 'ajustar_foto_a_medida',
            'description' => 'Deja una FOTO de la conversación en un tamaño EXACTO en píxeles ("pasala a 500 x 500", "la necesito de 800 por 600") y devuelve un LINK para bajarla. Por defecto (modo encuadrar) la foto queda ENTERA y sin deformar, centrada sobre fondo blanco: lo que sobra queda blanco. Con modo recortar llena todo y recorta lo que sobra al centro: usalo solo si la persona lo pide. Sin imagen_id toma la última foto que mandó la persona. Pasale el link TAL CUAL. La respuesta trae también un imagen_id NUEVO (el de la foto ya ajustada): si la persona quiere ponerla en un artículo que ya existe, usá proponer_foto_articulo con ese imagen_id. No cambia nada del negocio ni regenera la foto con IA: es la misma foto, en otro tamaño. 🔴 Nunca digas que no podés cambiar el tamaño de una foto: con esta herramienta podés. Si trae "error", contá ese motivo tal cual.',
            'input_schema' => ['type' => 'object', 'properties' => [
                'ancho'     => ['type' => 'integer', 'description' => 'Ancho en píxeles (' . FotoAMedidaIaHelper::LADO_MINIMO . ' a ' . FotoAMedidaIaHelper::LADO_MAXIMO . ').'],
                'alto'      => ['type' => 'integer', 'description' => 'Alto en píxeles (' . FotoAMedidaIaHelper::LADO_MINIMO . ' a ' . FotoAMedidaIaHelper::LADO_MAXIMO . ').'],
                'modo'      => ['type' => 'string', 'enum' => FotoAMedidaIaHelper::MODOS, 'description' => 'encuadrar (default): entera con fondo blanco. recortar: llena todo y recorta al centro, solo si la persona lo pidió.'],
                'formato'   => ['type' => 'string', 'enum' => FotoAMedidaIaHelper::FORMATOS, 'description' => 'jpg (default) o png, solo si la persona lo pidió.'],
                'imagen_id' => ['type' => 'integer', 'description' => 'Opcional: el id de la foto, si no es la última que mandó la persona (por ejemplo una de una tanda, o la que devolvió otra herramienta).'],
            ], 'required' => ['ancho', 'alto']],
        ];

        /*
         * Misión asistente-diario-20261121 (M1), al final por el prefijo del caché: DESTACAR un artículo en la
         * tienda. Truvari pidió «destacá este artículo en la tienda» y el agente contestó que no podía: la
         * estrella del Listado es una ruta GET con efectos que las acciones de pantalla bloquean a propósito.
         * Ver PropuestaDestacadoArticuloIaHelper.
         */
        $definiciones[] = [
            'name' => 'proponer_destacado_articulo',
            'description' => 'Arma la tarjeta para DESTACAR un artículo en la tienda online (la estrella del Listado) o para QUITARLE el destacado, para que la persona la confirme: NO cambia nada hasta que confirma. Usala cuando pidan "destacá este artículo", "ponelo en destacados", "sacalo de los destacados". Pasá el artículo por su nombre o código en articulo (o por articulo_id si otra herramienta te lo devolvió) y destacado = true para destacarlo o false para quitarlo. Si el artículo ya está en ese estado, la respuesta trae ya_estaba y NO hay tarjeta: decíselo a la persona. Si el nombre es ambiguo trae "faltan" con los candidatos: preguntá cuál. Si la tarjeta avisa que el artículo no está publicado en la tienda, contáselo: queda destacado pero no se ve hasta que se publique. Es de UN solo artículo.',
            'input_schema' => ['type' => 'object', 'properties' => [
                'articulo'    => ['type' => 'string', 'description' => 'Nombre o código del artículo, tal como lo dijo la persona.'],
                'articulo_id' => ['type' => 'integer', 'description' => 'El id del artículo, solo si otra herramienta o un "faltan" lo devolvió.'],
                'destacado'   => ['type' => 'boolean', 'description' => 'true para destacarlo en la tienda; false para quitarle el destacado.'],
                'reemplaza_a' => ['type' => 'integer'],
            ], 'required' => ['destacado']],
        ];

        /*
         * Misión asistente-diario-20261204 (U4, problema D2), AL FINAL de la lista por la regla del prefijo del caché.
         * Truvari pidió «sacale la bonificación al presupuesto» y no había cómo editar uno (proponer_presupuesto sólo
         * crea): el modelo armó el PUT a mano por accion_pantalla y se rompió. EdicionDePresupuestoIaHelper arma el
         * PUT desde el presupuesto completo y cambia sólo lo pedido.
         */
        $definiciones[] = [
            'name'         => 'proponer_cambios_en_presupuesto',
            'description'  => 'Arma la tarjeta para CAMBIAR un PRESUPUESTO que ya existe (todavía sin confirmar): sacar o poner la bonificación a todos los renglones o a algunos, cambiar la cantidad de un renglón, sacar un renglón, AGREGAR artículos o cambiar las observaciones. Va por el número del presupuesto y por el NOMBRE del renglón (o una parte): no mandes ids ni armes ningún cuerpo, el sistema lo arma desde el presupuesto guardado y cambia SOLO lo que pedís. La tarjeta muestra qué cambia en cada renglón y el TOTAL nuevo, que calcula el sistema: decile a la persona ese total, no lo calcules vos. Un presupuesto confirmado no se edita (primero hay que anularlo desde Presupuestos). El cliente, los precios, los servicios, las promociones y los combos NO se cambian por acá: eso es desde la pantalla del presupuesto. 🔴 Para AGREGAR artículos a un presupuesto que ya existe usá agregar (no armes uno nuevo ni borres el anterior): cada artículo va por su nombre o articulo_id con su cantidad, y el precio sale de la lista del presupuesto. 🔴 Para un presupuesto NUEVO usá proponer_presupuesto, y no uses accion_pantalla para editar un presupuesto. Si la respuesta trae "faltan" (renglón o artículo ambiguo), preguntá cuál; si trae "error", contá ese motivo tal cual.',
            'input_schema' => [
                'type'       => 'object',
                'properties' => [
                    'numero'             => [
                        'type'        => 'integer',
                        'description' => 'El número del presupuesto (el N° que ve la persona).',
                    ],
                    'bonificacion_todos' => [
                        'type'        => 'number',
                        'description' => 'Opcional: la bonificación (0 a 100 %) que pasan a tener TODOS los renglones. 0 saca la bonificación.',
                    ],
                    'renglones'          => [
                        'type'        => 'array',
                        'description' => 'Opcional: los renglones que cambian, cada uno por su nombre.',
                        'maxItems'    => 50,
                        'items'       => [
                            'type'       => 'object',
                            'properties' => [
                                'renglon'      => [
                                    'type'        => 'string',
                                    'description' => 'El nombre del renglón del presupuesto, o una parte (alcanza si es única).',
                                ],
                                'cantidad'     => [
                                    'type'        => 'number',
                                    'description' => 'La cantidad nueva (mayor a 0), en unidades de venta del renglón.',
                                ],
                                'bonificacion' => [
                                    'type'        => 'number',
                                    'description' => 'La bonificación nueva de ESE renglón (0 a 100 %); gana sobre bonificacion_todos.',
                                ],
                                'quitar'       => [
                                    'type'        => 'boolean',
                                    'description' => 'true para sacar el renglón del presupuesto.',
                                ],
                            ],
                            'required'   => ['renglon'],
                        ],
                    ],
                    'observaciones'      => [
                        'type'        => 'string',
                        'description' => 'Opcional: las observaciones nuevas del presupuesto (reemplazan a las que tiene).',
                    ],
                    'reemplaza_a'        => self::esquema_de_reemplazo(),
                    // Misión asistente-diario-20261205 (U9, F8): al final, por el prefijo del caché.
                    'agregar'            => [
                        'type'        => 'array',
                        'description' => 'Opcional: artículos NUEVOS que se suman al presupuesto (los que todavía no son un renglón), cada uno por su nombre o articulo_id con su cantidad. El precio sale de la lista de precios del presupuesto. Para cambiar la cantidad de un renglón que ya está usá renglones.',
                        'maxItems'    => 30,
                        'items'       => [
                            'type'       => 'object',
                            'properties' => [
                                'articulo'     => [
                                    'type'        => 'string',
                                    'description' => 'El nombre (o una parte) o el código del artículo a agregar.',
                                ],
                                'articulo_id'  => [
                                    'type'        => 'integer',
                                    'description' => 'El id del artículo si otra herramienta lo devolvió: gana sobre el nombre.',
                                ],
                                'cantidad'     => [
                                    'type'        => 'number',
                                    'description' => 'Cuántas unidades se agregan (mayor a 0; 1 si no la dicen).',
                                ],
                                'bonificacion' => [
                                    'type'        => 'number',
                                    'description' => 'La bonificación (0 a 100 %) de ESE renglón nuevo; gana sobre bonificacion_todos.',
                                ],
                            ],
                        ],
                    ],
                ],
                'required'   => ['numero'],
            ],
        ];

        /*
         * Misión asistente-diario-20261213 (M4, M5 y M6), AL FINAL de la lista por la regla del prefijo del caché y en este orden:
         * mostrar la foto que el asistente encontró o armó, recortar una foto y ponerle el logo como marca de agua. Las tres
         * dejan un imagen_id nuevo, un link y el adjunto para verla por el canal; ninguna toca el negocio (la confirmación de
         * dejarla en un artículo es proponer_foto_articulo). Ver EdicionDeFotoIaHelper.
         */
        $definiciones[] = [
            'name'         => 'mostrar_foto_de_la_conversacion',
            'description'  => 'Le MANDA a la persona, adjunta a tu respuesta, una foto que ya está en la conversación (la foto que encontraste en internet, la que ajustaste, recortaste o a la que le pusiste el logo, o la última que mandó ella) y te devuelve sus medidas en píxeles (ancho, alto) y su peso. Usala cuando pida ver la foto, "mostrame la que encontraste", "cuánto mide", "mandame cómo quedó". Sin imagen_id toma la de la tarjeta de foto pendiente, si no la última que armaste vos y si no la última que mandó la persona. 🔴 Por WhatsApp NO hay tarjetas ni pantallas del sistema: nunca mandes a ver la tarjeta, mandá la foto con esta herramienta y decí sus medidas. Si trae "error", contá ese motivo tal cual.',
            'input_schema' => ['type' => 'object', 'properties' => [
                'imagen_id' => ['type' => 'integer', 'description' => 'Opcional: el id de la foto, si no es la que corresponde por defecto (el que devolvió otra herramienta).'],
            ], 'required' => []],
        ];

        $definiciones[] = [
            'name'         => 'recortar_foto',
            'description'  => 'RECORTA una foto de la conversación y devuelve la foto nueva (imagen_id nuevo, medidas, link y adjunto para verla). Dos formas: (1) por bordes: arriba, abajo, izquierda y/o derecha, en % de la foto (0 a ' . EdicionDeFotoIaHelper::RECORTE_MAXIMO_POR_BORDE . ' por borde; arriba+abajo e izquierda+derecha tienen que dar menos de ' . EdicionDeFotoIaHelper::RECORTE_SUMA_MAXIMA_POR_EJE . '); (2) igualar_a_articulo_id (+ quitar_de): recorta a la PROPORCIÓN de la foto principal de ese artículo ("que quede del mismo tamaño que la principal"), sacando lo que sobra de arriba, abajo, izquierda, derecha o parejo. Nunca agranda ni deforma, y la original no se toca. Sin imagen_id toma la última foto que mandó la persona. Para dejarla en un artículo usá después proponer_foto_articulo con el imagen_id nuevo (esa tarjeta es la confirmación). 🔴 Nunca digas que no podés recortar una foto: con esta herramienta podés. Si la foto principal no se puede leer, trae un error que pide cuánto recortar: preguntáselo. Si trae "error", contá ese motivo tal cual.',
            'input_schema' => ['type' => 'object', 'properties' => [
                'imagen_id'             => ['type' => 'integer', 'description' => 'Opcional: el id de la foto, si no es la última que mandó la persona.'],
                'arriba'                => ['type' => 'number', 'description' => 'Porcentaje de la foto que se saca de ARRIBA (0 a ' . EdicionDeFotoIaHelper::RECORTE_MAXIMO_POR_BORDE . ').'],
                'abajo'                 => ['type' => 'number', 'description' => 'Porcentaje que se saca de ABAJO (0 a ' . EdicionDeFotoIaHelper::RECORTE_MAXIMO_POR_BORDE . ').'],
                'izquierda'             => ['type' => 'number', 'description' => 'Porcentaje que se saca de la IZQUIERDA (0 a ' . EdicionDeFotoIaHelper::RECORTE_MAXIMO_POR_BORDE . ').'],
                'derecha'               => ['type' => 'number', 'description' => 'Porcentaje que se saca de la DERECHA (0 a ' . EdicionDeFotoIaHelper::RECORTE_MAXIMO_POR_BORDE . ').'],
                'igualar_a_articulo_id' => ['type' => 'integer', 'description' => 'Opcional: el id de un artículo; la foto se recorta a la proporción de su foto principal. No lo mezcles con los porcentajes.'],
                'quitar_de'             => ['type' => 'string', 'enum' => ['arriba', 'abajo', 'izquierda', 'derecha', 'parejo'], 'description' => 'Con igualar_a_articulo_id: de qué lado sale lo que sobra. Si no lo dicen, parejo.'],
            ], 'required' => []],
        ];

        $definiciones[] = [
            'name'         => 'poner_marca_de_agua',
            'description'  => 'Le SUPERPONE el LOGO que mandó la persona (con transparencia) a una foto y devuelve la foto nueva (imagen_id nuevo, medidas, link y adjunto para que vea cómo queda). La base es un imagen_id (foto de la conversación) o un articulo_id (su foto principal). El logo es logo_imagen_id o, si no lo mandás, la última foto que mandó la persona. posicion: abajo_derecha (default), abajo_izquierda, arriba_derecha, arriba_izquierda o centro; opacidad ' . EdicionDeFotoIaHelper::OPACIDAD_MINIMA . ' a ' . EdicionDeFotoIaHelper::OPACIDAD_MAXIMA . ' (default ' . EdicionDeFotoIaHelper::OPACIDAD_POR_DEFECTO . '); tamano ' . EdicionDeFotoIaHelper::TAMANO_MINIMO . ' a ' . EdicionDeFotoIaHelper::TAMANO_MAXIMO . ' % del ancho de la foto (default ' . EdicionDeFotoIaHelper::TAMANO_POR_DEFECTO . '). La foto no cambia de tamaño. Para que quede en el artículo usá después proponer_foto_articulo con el imagen_id nuevo (esa tarjeta es la confirmación: nunca digas que ya quedó puesta antes). Si el logo es un JPG con fondo, se ve un recuadro: pedile el logo en PNG sin fondo. 🔴 Nunca digas que no podés poner un logo o una marca de agua: con esta herramienta podés. Si trae "error", contá ese motivo tal cual.',
            'input_schema' => ['type' => 'object', 'properties' => [
                'imagen_id'      => ['type' => 'integer', 'description' => 'La foto de la conversación que lleva la marca (si no mandás articulo_id).'],
                'articulo_id'    => ['type' => 'integer', 'description' => 'El id del artículo cuya foto principal lleva la marca (si no mandás imagen_id).'],
                'articulo'       => ['type' => 'string', 'description' => 'Opcional: el nombre del artículo, si no tenés su id.'],
                'logo_imagen_id' => ['type' => 'integer', 'description' => 'El id del logo (una foto de la conversación). Si no lo mandás, la última foto que mandó la persona.'],
                'posicion'       => ['type' => 'string', 'enum' => array_keys(EdicionDeFotoIaHelper::POSICIONES), 'description' => 'Dónde va el logo. Si no lo dicen, abajo_derecha.'],
                'opacidad'       => ['type' => 'integer', 'description' => 'Opacidad del logo en % (' . EdicionDeFotoIaHelper::OPACIDAD_MINIMA . ' a ' . EdicionDeFotoIaHelper::OPACIDAD_MAXIMA . ').'],
                'tamano'         => ['type' => 'integer', 'description' => 'Ancho del logo en % del ancho de la foto (' . EdicionDeFotoIaHelper::TAMANO_MINIMO . ' a ' . EdicionDeFotoIaHelper::TAMANO_MAXIMO . ').'],
            ], 'required' => []],
        ];

        /*
         * Misión asistente-diario-20261216 (tanda T1, S1), AL FINAL de las comunes por la regla del prefijo del caché: el stock de TODO el inventario desde una
         * planilla adjunta. El servidor lee la planilla entera (hasta 20.000 filas): el modelo no manda renglones. Ver PropuestaAjusteDeStockPorPlanillaIaHelper.
         */
        $definiciones[] = [
            'name'         => 'proponer_ajuste_de_stock_por_planilla',
            'description'  => 'Arma UNA tarjeta para dejar el stock de TODO un inventario con una PLANILLA (xlsx, xls o csv) que la persona ADJUNTÓ en esta charla: una columna con el código del artículo y otra con la cantidad ("cargá el stock con este Excel", "este es el conteo", "sumale estas cantidades"). El servidor lee la planilla ENTERA (hasta 20.000 filas con datos), ubica cada artículo por su código (de barras, de proveedor o sku; «316 270» encuentra «316-270») y arma una sola tarjeta con cuántos artículos ajusta, cuántos suben, bajan o ya están bien y las unidades antes y después. Vos NO mandás renglones y NO copies filas de la planilla: usá esto en vez de proponer_ajuste_de_stock_por_lote cuando la lista viene en un archivo. El modo es OBLIGATORIO y lo decide la persona: fijar si la cantidad es lo que hay (el stock queda en ese número) o sumar si se suma a lo que hay; si no lo dijo, no lo mandes y la herramienta te dice que se lo preguntes. Lo que no se pudo ubicar o validar (código que no existe, que está en más de un artículo, sin cantidad, negativa, artículo con variantes, repetido con cantidades distintas) NO frena al resto: queda afuera con su motivo en quedaron_afuera, y el Excel con todo el detalle viene en quedaron_afuera.excel: pasale ese link TAL CUAL. Si la planilla tiene varias hojas o no se reconocen las columnas, la respuesta trae faltan con las opciones (encabezados, la letra de cada columna y tres filas de muestra): preguntáselo a la persona y volvé a llamar con hoja y con columna_codigo y columna_cantidad JUNTAS: las dos por letra («B» y «D») o ninguna; nunca una sola letra ni una letra mezclada con un encabezado. Con varios depósitos mandá deposito si la persona lo dijo. Siempre espera el sí de la persona, UNA sola vez para todo: al confirmar corre en segundo plano y le aviso en la charla cuando termina; no digas que ya quedó hecho antes. Si no hay ninguna planilla en la charla, la respuesta dice que se manda desde el chat del sistema o la app: por WhatsApp los Excel no llegan; decíselo tal cual y no prometas leerlo. Si trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual: un error NO es un ajuste hecho.',
            'input_schema' => ['type' => 'object', 'properties' => [
                'modo'             => ['type' => 'string', 'enum' => ['fijar', 'sumar'], 'description' => 'fijar: la cantidad de la planilla es el stock final. sumar: se suma al stock que haya al confirmar. Lo dice la persona; sin eso no lo mandes.'],
                'archivo'          => ['type' => 'string', 'description' => 'Opcional: el nombre de la planilla (o su número, 1 = la más nueva), si hay más de una en la charla. Por defecto, la más nueva.'],
                'hoja'             => ['type' => 'string', 'description' => 'Opcional: el nombre de la hoja (o su número). Obligatoria sólo si la planilla tiene varias hojas con datos.'],
                'columna_codigo'   => ['type' => 'string', 'description' => 'Opcional: la LETRA de la columna con el código («B»). Se manda junto con columna_cantidad, las dos por letra; si no mandás ninguna, se reconocen por el encabezado.'],
                'columna_cantidad' => ['type' => 'string', 'description' => 'Opcional: la LETRA de la columna con la cantidad («D»). Se manda junto con columna_codigo, las dos por letra; si no mandás ninguna, se reconocen por el encabezado.'],
                'tipo_codigo'      => ['type' => 'string', 'enum' => ['codigo_de_barras', 'codigo_de_proveedor', 'sku'], 'description' => 'Opcional: buscar el código sólo en esa columna. Sin esto se busca en las tres (y en los códigos de proveedor de cada artículo).'],
                'deposito'         => ['type' => 'string', 'description' => 'Depósito o sucursal del conteo, sólo si la persona lo dijo y el negocio tiene varios.'],
                'proveedor'        => ['type' => 'string', 'description' => 'Opcional: limitar la búsqueda a los artículos de ese proveedor (útil cuando varios proveedores repiten un código).'],
                'reemplaza_a'      => ['type' => 'integer'],
            ], 'required' => []],
        ];

        /*
         * Misión asistente-diario-20261217 (tanda B, B1), AL FINAL de las comunes por la regla del prefijo del caché: el pedido a un proveedor con todos sus
         * artículos, en una sola llamada. Ver PropuestaCompraConArticulosIaHelper.
         */
        $definiciones[] = [
            'name'         => 'proponer_compra_con_articulos',
            'description'  => 'Arma UNA tarjeta con el PEDIDO a un proveedor y TODOS sus artículos con sus cantidades ("pedile a X 18 de latex, 6 de sellador…", un pedido dictado por audio). Mandá TODOS los renglones en UNA sola llamada y NO los busques antes de a uno: el sistema los encuentra (también entre los artículos de ese proveedor). Queda como pedido «En proceso» en Compras: no suma stock ni deuda ni cambia costos hasta que se lo recibe. Para cargar la factura de una compra ya hecha están proponer_compra_sin_articulos y proponer_compra_con_factura, no esta. Si algo no se pudo resolver (proveedor, renglón ambiguo o no encontrado, cantidad que falta) la respuesta trae "faltan" con TODO junto, la lectura de los renglones y los ya resueltos: preguntá eso de una vez y volvé a llamar con los renglones resueltos por articulo_id. 🔴 SIEMPRE espera el sí de la persona, en todos los modos. Si trae "error", contá ese motivo tal cual.',
            'input_schema' => ['type' => 'object', 'properties' => [
                'proveedor'   => ['type' => 'string', 'description' => 'El proveedor, tal como lo dijo la persona. No se da de alta uno nuevo desde un pedido.'],
                'items'       => [
                    'type'        => 'array',
                    'description' => 'Todos los renglones del pedido (1 a 50), en esta única llamada.',
                    'items'       => ['type' => 'object', 'properties' => [
                        'articulo'    => ['type' => 'string', 'description' => 'El artículo como lo dijo la persona. Si ya tenés su articulo_id (de una respuesta anterior), mandá ese.'],
                        'articulo_id' => ['type' => 'integer', 'description' => 'El id del artículo, si ya lo conocés.'],
                        'cantidad'    => ['type' => 'number', 'description' => 'Cuántas unidades pidió. Obligatoria: si no la dijo, no la inventes ni pongas 1.'],
                        'costo'       => ['type' => 'number', 'description' => 'Opcional: el costo unitario SIN IVA, sólo si la persona lo dictó. Sin esto va el costo del sistema.'],
                        'moneda'      => ['type' => 'string', 'description' => 'Opcional: la moneda del costo dictado ("pesos" o "dolares"), sólo si la persona la dijo: se respeta en ese renglón (la tarjeta avisa si difiere de la del artículo). Si no la dijo, no la mandes.'],
                    ], 'required' => ['cantidad']],
                ],
                'sucursal'    => ['type' => 'string', 'description' => 'Sucursal, solo si la persona la nombró. Nunca la preguntes.'],
                'reemplaza_a' => ['type' => 'integer'],
            ], 'required' => ['proveedor', 'items']],
        ];

        /*
         * Misión asistente-diario-20261217 (tanda B, B5), detrás de B1 y AL FINAL de las comunes: vincular artículos como equivalentes (Autopartes). Ver
         * PropuestaEquivalenciaIaHelper.
         */
        $definiciones[] = [
            'name'         => 'proponer_equivalencia',
            'description'  => 'Arma la tarjeta para VINCULAR artículos como EQUIVALENTES (Autopartes): "sumá estas fichas como equivalentes del MH214". La base es el artículo al que se le suman (articulo o articulo_id) y equivalentes son los que se suman (nombre, código o id de cada uno, hasta 20). Sólo vincula artículos que la persona nombró o eligió: si un texto encaja con más de uno (dos fichas con el mismo código) la respuesta trae "faltan" con TODOS, con su id, y preguntás cuál; nunca elijas uno ni los vincules todos. La tarjeta dice el código que van a compartir y los demás artículos que ya lo tienen, que TAMBIÉN quedan equivalentes: contáselo. Una mención en la descripción NO es un equivalente. Necesita la extensión Autopartes y el permiso de editar artículos. 🔴 SIEMPRE espera el sí de la persona, en todos los modos. Si trae "error", contá ese motivo tal cual.',
            'input_schema' => ['type' => 'object', 'properties' => [
                'articulo'     => ['type' => 'string', 'description' => 'La base: el código o el nombre del artículo al que se le suman los equivalentes (el que ya está en la equivalencia). Siempre se lee como código o nombre; para un id usá articulo_id.'],
                'articulo_id'  => ['type' => 'integer', 'description' => 'El id de la base, si ya lo conocés.'],
                'equivalentes' => [
                    'type'        => 'array',
                    'description' => 'Los artículos que se suman (1 a 20): un TEXTO es siempre el nombre o el código tal como lo dijo la persona (aunque sean sólo dígitos); un id va como NÚMERO (sin comillas) y sólo si lo sacaste de una respuesta anterior.',
                    'items'       => ['type' => ['string', 'integer']],
                ],
                'reemplaza_a'  => ['type' => 'integer'],
            ], 'required' => ['equivalentes']],
        ];

        /* Misión asistente-diario-20261218 (X1), al final de las comunes: los proveedores borrados y su restauración. Ver ProveedoresBorradosIaHelper. */
        $definiciones[] = [
            'name'         => 'consultar_proveedores_borrados',
            'description'  => 'Proveedores BORRADOS del negocio (no aparecen en consultar_proveedores): cuándo se borró cada uno, quién lo borró si quedó registrado y si ya hay otro activo con el mismo nombre. Usala cuando digan que se borró, eliminó o desapareció un proveedor, o pidan recuperarlo o saber cuándo pasó. Para restaurar uno, proponer_restaurar_proveedor.',
            'input_schema' => ['type' => 'object', 'properties' => [
                'busqueda' => ['type' => 'string', 'description' => 'Nombre o parte del nombre del proveedor. Cadena vacía trae los últimos borrados.'],
            ], 'required' => ['busqueda']],
        ];
        $definiciones[] = [
            'name'         => 'proponer_restaurar_proveedor',
            'description'  => 'Arma la tarjeta para RESTAURAR un proveedor borrado (vuelve con su cuenta corriente). Pedí antes el id con consultar_proveedores_borrados. Si ya hay otro activo con el mismo nombre, la tarjeta lo avisa: contáselo. 🔴 SIEMPRE espera el sí de la persona. Si trae "error", contá ese motivo tal cual.',
            'input_schema' => ['type' => 'object', 'properties' => [
                'proveedor_id' => ['type' => 'integer', 'description' => 'El id del proveedor borrado (de consultar_proveedores_borrados).'],
                'reemplaza_a'  => ['type' => 'integer'],
            ], 'required' => ['proveedor_id']],
        ];

        /*
         * Misión agente-borrado-masivo (19/12/2026), al final de las comunes por el prefijo del caché: el BORRADO MASIVO de
         * artículos. Cali Deco Home pidió «eliminá todos los productos» en modo directo y el agente le pidió confirmar de a
         * uno (una proponer_baja por artículo). Ver PropuestaBorradoMasivoArticulosIaHelper.
         */
        $definiciones[] = [
            'name'         => 'proponer_borrado_masivo_de_articulos',
            'description'  => 'Arma UNA sola tarjeta para BORRAR MUCHOS ARTÍCULOS a la vez ("borrá todos los productos", "eliminá los de tal categoría o proveedor", "sacá estos artículos"): una confirmación de la persona para todos, nunca una por artículo. Decí el alcance: todos = true para todo el catálogo activo, o filtros (los mismos de proponer_actualizacion_masiva: proveedor, categoría, marca...) o articulo_ids de otra herramienta; con todos = true no mandes filtros ni ids, y sin ninguno de los tres te pregunta qué artículos. Alcanza a los artículos ACTIVOS del negocio (no los inactivos) hasta ' . PropuestaBorradoMasivoArticulosIaHelper::TOPE . '. La respuesta trae cuántos alcanza y una muestra de nombres: contale a la persona la cantidad, dos o tres nombres TAL CUAL y que van a la Papelera (se pueden restaurar desde el menú Papelera → Artículos). 🔴 SIEMPRE espera el sí de la persona, también en modo directo: nunca digas que ya se borraron antes de confirmar. Si trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual.',
            'input_schema' => ['type' => 'object', 'properties' => [
                'todos'        => ['type' => 'boolean', 'description' => 'true SOLO si la persona pidió borrar TODOS los artículos. Sin filtros ni ids.'],
                'filtros'      => self::esquema_de_filtros(),
                'articulo_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Opcional: solo estos artículos (ids que devolvió otra herramienta o los de una tarjeta de baja pendiente).'],
                'reemplaza_a'  => ['type' => 'integer'],
            ], 'required' => []],
        ];

        if ($con_whatsapp) {

            foreach (self::definiciones_de_whatsapp() as $definicion) {

                $definiciones[] = $definicion;
            }
        }

        return $definiciones;
    }

    /**
     * Las herramientas que solo existen en el canal de WhatsApp (misión asistente-por-whatsapp).
     *
     * - confirmar_carga_pendiente / cancelar_carga_pendiente: el equivalente de los botones
     *   Confirmar y Cancelar, porque en WhatsApp no hay tarjeta que tocar.
     * - proponer_compra_con_factura: va acá y no en la lista común porque SU MATERIA PRIMA ES
     *   EXCLUSIVA DE ESTE CANAL. Las filas de `ai_message_imagenes` las escribe únicamente
     *   AdminSync\AsistenteController: el panel del chat no tiene forma de adjuntar una foto, así
     *   que declarada en el sistema la herramienta solo podría contestar "no tengo ninguna foto".
     *   Y para la foto que el dueño ya tiene en la mano estando frente a la pantalla, el camino es
     *   el escaneo de facturas, que además se la muestra.
     *
     * @return array<int, array<string, mixed>>
     */
    protected static function definiciones_de_whatsapp(): array
    {
        return [
            [
                'name'         => 'proponer_compra_con_factura',
                'description'  => 'Da de alta la compra de un proveedor y le carga la foto de la factura que la persona te mandó, para que el sistema la escanee. 🔴 El proveedor es EL QUE DIJO LA PERSONA, nunca el emisor que leés en la factura: si la factura dice otra razón social, no lo cuestiones ni lo preguntes. Recién si la persona no nombró ningún proveedor, usá el emisor de la factura. Llamala en la misma vuelta, sin preguntar nada antes: no transcribas montos, fechas ni renglones de la factura (los lee el escaneo) y no preguntes la sucursal (si no la dijo, uso la suya). Las fotos las saco solas de las que te mandó y todavía no se usaron: no me las pases. Si el proveedor no existe, lo doy de alta yo en la misma carga (no uses proponer_alta antes); si no lo nombró la persona, queda una tarjeta para que lo confirme. Con la confianza en "resuelto" se hace en el acto y la respuesta te trae el resultado; en "cauteloso" queda una sola confirmación que cubre todo. Si la persona te dice a qué compra YA CARGADA va la factura ("adjuntala a la compra 12", "es de la compra 12"), pasá su número en compra_num: la factura va a esa compra aunque ya tenga artículos u otra factura escaneada (la respuesta te lo avisa) y con el proveedor de esa compra. Sin compra_num, la sumo sola SOLO a una compra del proveedor de hoy que esté vacía y sin ninguna factura (ni escaneada ni cargada a mano); si hay una así de otro día de la última semana, la respuesta trae "faltan" con esa compra en opciones.compra_vacia: preguntale en una línea si la sumás a esa compra o armás una nueva, sin pedirle la foto de nuevo, y con lo que conteste volvé a llamar con compra_num o con compra_nueva: true. En cualquier otro caso armo una compra nueva. Los artículos no se cargan acá: el escaneo corre en segundo plano y los revisa la persona desde Compras. Cuando termina, el aviso llega como dice el `resultado` (por WhatsApp con el link para revisarla, o en la pantalla del sistema): contalo con esas palabras y no prometas el otro camino. Si después te pregunta qué trajo la factura, usá consultar_escaneo_de_factura. Una compra que el historial marca como borrada ("esa compra ya no existe") NO cuenta como cargada: no te niegues por duplicada y armá la tarjeta de nuevo. Si la respuesta trae "faltan", preguntá eso; si trae "error", contá ese motivo tal cual.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'proveedor'   => [
                            'type'        => 'string',
                            'description' => 'El proveedor que nombró la persona, tal como lo dijo. Sólo si no nombró ninguno, el emisor que leés en la factura (su nombre o razón social).',
                        ],
                        'sucursal'    => [
                            'type'        => 'string',
                            'description' => 'Sucursal a la que entra la mercadería, sólo si la persona la nombró. Nunca la preguntes.',
                        ],
                        'reemplaza_a' => self::esquema_de_reemplazo(),
                        /*
                         * Correcciones del 24/9/2026, al FINAL de las propiedades por la regla del
                         * prefijo del caché: el CUIT reconoce al proveedor antes que el nombre, salvo
                         * que la persona haya nombrado a otro (ProveedorDeLaFacturaIaHelper::resolver).
                         */
                        'cuit'        => [
                            'type'        => 'string',
                            'description' => 'Opcional: el CUIT del proveedor, si la persona lo dijo o si no nombró ningún proveedor y lo leés en la factura. Sólo los dígitos.',
                        ],
                        /*
                         * Misión asistente-aviso-escaneo-factura (16/10/2026), también al FINAL por
                         * la regla del prefijo del caché: la compra ya cargada que nombró el dueño
                         * (PropuestaCompraConFacturaIaHelper::proponer_sobre_compra_indicada).
                         */
                        'compra_num'  => [
                            'type'        => 'integer',
                            'description' => 'Opcional: el N° de una compra YA CARGADA a la que la persona pidió adjuntar la factura ("adjuntala a la compra 12"), o el de opciones.compra_vacia si te contestó que va a esa. Sólo si lo dijo; nunca lo inventes ni lo deduzcas.',
                        ],
                        /*
                         * Misión asistente-arreglos-segunda-prueba (19/10/2026), también AL FINAL por
                         * la regla del prefijo del caché, después de compra_num: la respuesta del dueño
                         * a la pregunta por la compra vacía de otro día ("armá una nueva"), para que la
                         * segunda llamada no vuelva a preguntar
                         * (PropuestaCompraConFacturaIaHelper::pidio_compra_nueva).
                         */
                        'compra_nueva' => [
                            'type'        => 'boolean',
                            'description' => 'Opcional: true solo si la persona pidió una compra NUEVA para esta factura (por ejemplo, cuando le preguntaste si la sumabas a la compra vacía de opciones.compra_vacia y te dijo que no, que es otra). Con true no te vuelvo a preguntar y no la sumo a ninguna compra existente. Nunca junto con compra_num: mandá uno solo. Si no lo dijo, no lo mandes.',
                        ],
                        // A7 (misión asistente-diario-20261116), al final: ver ProveedorDeLaFacturaIaHelper::parecidos().
                        'proveedor_nuevo' => self::esquema_de_proveedor_nuevo(),
                    ],
                    'required'   => ['proveedor'],
                ],
            ],
            [
                'name'         => 'confirmar_carga_pendiente',
                'description'  => 'Registra de verdad una carga que propusiste en un mensaje ANTERIOR y que la persona ya te dijo que sí. Es el equivalente del botón Confirmar de la pantalla. 🔴 No la podés llamar en el mismo mensaje en el que proponés: tiene que haber una respuesta de la persona en el medio, y si lo intentás te la rechaza. Si la respuesta trae "error", contá ese motivo tal cual y no digas que quedó cargado.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'tarjeta_id' => [
                            'type'        => 'integer',
                            'description' => 'El tarjeta_id que te devolvió la herramienta proponer_ correspondiente.',
                        ],
                    ],
                    'required'   => ['tarjeta_id'],
                ],
            ],
            [
                'name'         => 'cancelar_carga_pendiente',
                'description'  => 'Da de baja una carga que propusiste en un mensaje ANTERIOR y que la persona te dijo que no. Es el equivalente del botón Cancelar de la pantalla. No registra nada ni deshace nada ya registrado.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'tarjeta_id' => [
                            'type'        => 'integer',
                            'description' => 'El tarjeta_id que te devolvió la herramienta proponer_ correspondiente.',
                        ],
                    ],
                    'required'   => ['tarjeta_id'],
                ],
            ],
        ];
    }

    /**
     * Nombres de las herramientas de carga.
     *
     * Sin argumento devuelve las que ve el chat de la pantalla; con `true`, también las del canal
     * de WhatsApp. maneja() usa la lista completa: una herramienta que se despacha tiene que estar
     * ahí aunque no se declare en todos los canales.
     *
     * @param  bool  $con_whatsapp
     * @return array<int, string>
     */
    public static function nombres($con_whatsapp = false): array
    {
        return array_column(self::definiciones($con_whatsapp), 'name');
    }

    /**
     * true si la herramienta es de este archivo.
     *
     * @param  string  $tool_name
     * @return bool
     */
    public static function maneja($tool_name): bool
    {
        return in_array((string) $tool_name, self::nombres(true), true);
    }

    /**
     * Ejecuta una herramienta de carga y arma su contenido para el tool_result.
     *
     * Las propuestas necesitan el mensaje del assistant que se está generando (la tarjeta cuelga de
     * él): sin mensaje vuelven con is_error, porque no hay dónde crear la tarjeta.
     *
     * @param  string  $tool_name
     * @param  array  $input
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage|null  $assistant_message
     * @return array  ['content' => string, 'is_error' => bool]
     */
    public static function ejecutar($tool_name, array $input, AiConversation $conversation, $assistant_message): array
    {
        $respuesta = self::despachar($tool_name, $input, $conversation, $assistant_message);

        // U6 (misión asistente-diario-20261205, F5): un presupuesto que salió con «faltan» deja guardados, en el mensaje del
        // asistente, los renglones que sí se resolvieron: el turno siguiente los ve en el historial y los manda por id.
        if (in_array((string) $tool_name, ['proponer_presupuesto', 'proponer_compra_con_articulos'], true) && $assistant_message instanceof AiMessage) {
            self::guardar_renglones_resueltos($respuesta, $conversation, $assistant_message);
        }

        if ($assistant_message instanceof AiMessage && $assistant_message->confirma_por_texto()) {

            return self::con_la_nota_del_canal($respuesta);
        }

        return $respuesta;
    }

    /**
     * Guarda los renglones ya resueltos de un `proponer_presupuesto` que salió con `faltan` (U6, F5).
     *
     * @param  array  $respuesta  ['content' => json, 'is_error' => bool] de la herramienta.
     * @param  AiConversation  $conversation
     * @param  AiMessage  $assistant_message
     * @return void
     */
    protected static function guardar_renglones_resueltos(array $respuesta, AiConversation $conversation, AiMessage $assistant_message)
    {
        if (!empty($respuesta['is_error']) || !isset($respuesta['content']) || !is_string($respuesta['content'])) {

            return;
        }

        $datos = json_decode($respuesta['content'], true);

        // U4 de asistente-diario-20261215: también la lectura de una lista (los renglones sin resolver), aunque no se haya resuelto ninguno.
        $hay_resueltos = is_array($datos) && !empty($datos['ya_resueltos']) && is_array($datos['ya_resueltos']);
        $hay_lectura = is_array($datos) && !empty($datos['lectura']) && is_array($datos['lectura']);

        if ($hay_resueltos || $hay_lectura) {

            RenglonesResueltosIaHelper::guardar(
                (int) $conversation->user_id,
                $conversation,
                $assistant_message,
                $hay_resueltos ? $datos['ya_resueltos'] : [],
                $hay_lectura ? $datos['lectura'] : []
            );
        }
    }

    /**
     * En un canal SIN botones (WhatsApp, MCP), la nota de una propuesta que quedó esperando no habla de
     * tarjeta (misión asistente-altas-y-conversacion, 16/10/2026).
     *
     * 🔴 EL CASO REAL. En demo3, por WhatsApp y en "directo", la actualización masiva —que deja tarjeta
     * siempre— se contestó con "Dejé la tarjeta para confirmar… Confirmala y corre en segundo plano".
     * En WhatsApp no hay ninguna tarjeta: el dueño tiene que contestar "sí". El prompt de WhatsApp ya lo
     * decía, pero la nota fresca del tool_result (AccionesIaHelper::NOTA_PROPUESTA, "La tarjeta queda
     * para que la persona la confirme") le ganaba. Se cambia la nota y nada más: el resto de la
     * respuesta, igual.
     *
     * @param  array  $respuesta  ['content' => json, 'is_error' => bool]
     * @return array
     */
    protected static function con_la_nota_del_canal(array $respuesta): array
    {
        if (!empty($respuesta['is_error']) || !isset($respuesta['content']) || !is_string($respuesta['content'])) {

            return $respuesta;
        }

        $datos = json_decode($respuesta['content'], true);

        $por_texto = [
            AccionesIaHelper::NOTA_PROPUESTA       => self::NOTA_PROPUESTA_POR_TEXTO,
            self::NOTA_AUTO_EJECUCION_FALLIDA      => self::NOTA_AUTO_EJECUCION_FALLIDA_POR_TEXTO,
        ];

        if (!is_array($datos) || !isset($datos['nota']) || !is_string($datos['nota']) || !isset($por_texto[$datos['nota']])) {

            return $respuesta;
        }

        $datos['nota'] = $por_texto[$datos['nota']];

        return self::resultado($datos);
    }

    /** La de NOTA_AUTO_EJECUCION_FALLIDA en un canal sin botones: queda esperando el sí, no "como tarjeta". */
    const NOTA_AUTO_EJECUCION_FALLIDA_POR_TEXTO = 'No se pudo hacer en el acto por una falla del sistema, así que '
        . 'quedó esperando el sí de la persona. Decile eso y preguntale si lo intentás de nuevo (con su sí, '
        . 'confirmar_carga_pendiente con este tarjeta_id). No digas "tarjeta", no digas que ya está cargado ni inventes otro motivo.';

    /** La nota de una propuesta que espera el sí de la persona en un canal sin botones. */
    const NOTA_PROPUESTA_POR_TEXTO = 'Todavía NO está hecho: quedó esperando el sí de la persona. Acá no hay '
        . 'tarjeta ni botón, así que no digas "tarjeta" ni "confirmala": decí en una línea qué vas a hacer, '
        . 'con los datos exactos, y preguntá si lo hacés. Con su sí, confirmar_carga_pendiente con este tarjeta_id.';

    /**
     * El despacho de cada herramienta de carga. Ver ejecutar().
     *
     * @param  string  $tool_name
     * @param  array  $input
     * @param  AiConversation  $conversation
     * @param  mixed  $assistant_message
     * @return array
     */
    protected static function despachar($tool_name, array $input, AiConversation $conversation, $assistant_message): array
    {
        $tool_name = (string) $tool_name;

        if (strpos($tool_name, 'proponer_') === 0 && !($assistant_message instanceof AiMessage)) {

            return [
                'content'  => 'Error al ejecutar '.$tool_name.': una propuesta necesita el mensaje que se está generando.',
                'is_error' => true,
            ];
        }

        /*
         * Misión asistente-por-whatsapp: las herramientas del canal solo existen en WhatsApp.
         * maneja() las reconoce siempre (si no, execute_tool_calls no las despacharía nunca), así
         * que el corte por canal va acá: en el sistema la confirmación es el botón —una IA que
         * pueda confirmar sola lo que propuso le saca la decisión a la persona— y las fotos no
         * existen. Ver el docblock de definiciones_de_whatsapp().
         *
         * Misión asistente-mcp (22/9/2026): el canal MCP tampoco tiene botones, así que confirmar_ y
         * cancelar_carga_pendiente también se despachan para él — la pregunta pasa a ser
         * confirma_por_texto() (WhatsApp o MCP). proponer_compra_con_factura sigue en esta lista y
         * pasa la guarda para MCP, pero el servidor MCP no la declara: sin fotos de WhatsApp solo
         * podría contestar "no tengo ninguna foto".
         */
        if (in_array($tool_name, array_column(self::definiciones_de_whatsapp(), 'name'), true)) {

            if (!($assistant_message instanceof AiMessage) || !$assistant_message->confirma_por_texto()) {

                return [
                    'content'  => 'Tool desconocida: '.$tool_name,
                    'is_error' => true,
                ];
            }
        }

        $contexto = ContextoDeCargaIa::de_la_conversacion($conversation);

        switch ($tool_name) {

            // C2 de asistente-truvari-pedidos-fallidos: como una tarea, en "directo" se hace en el acto.
            case 'proponer_avisos_por_whatsapp':
                return self::resultado(self::quizas_auto_confirmar(
                    $contexto,
                    $conversation,
                    $assistant_message,
                    PropuestaAvisosDelDuenoIaHelper::proponer($contexto, $assistant_message, $input)
                ));

            case 'proponer_descripcion_verificada':
                // Publica información de fuentes externas: el texto y las fuentes se revisan antes del sí.
                return self::resultado(\App\Http\Controllers\Helpers\asistente_ia\FichaWebArticuloIaHelper::proponer($contexto, $assistant_message, $input));

            case 'consultar_opciones_de_carga':
                return self::resultado(OpcionesDeCargaIaHelper::opciones_de_carga($contexto));

            case 'consultar_subcategorias_de_gasto':
                return self::resultado(OpcionesDeCargaIaHelper::subcategorias_de_gasto($contexto->owner_id, EntradaDeCargaIa::texto($input, 'busqueda')));

            case 'consultar_proveedores':
                return self::resultado(ConsultasDeCargaIaHelper::proveedores($contexto, EntradaDeCargaIa::texto($input, 'busqueda')));

            case 'consultar_cuentas_corrientes':
                return self::resultado(ConsultasDeCargaIaHelper::cuentas_corrientes($contexto, EntradaDeCargaIa::texto($input, 'tipo'), (int) EntradaDeCargaIa::valor($input, 'id')));

            case 'consultar_tareas':
                $dias = EntradaDeCargaIa::valor($input, 'dias');
                return self::resultado(ConsultasDeCargaIaHelper::tareas($contexto, EntradaDeCargaIa::texto($input, 'busqueda'), is_null($dias) ? 30 : (int) $dias));

            /*
             * Misión asistente-capacidades-y-hilos (22/9/2026): las ocho que mueven plata, agenda o
             * catálogo pasan por la puerta única. Quién se ejecuta solo lo decide el MODO del dueño
             * dentro de quizas_auto_confirmar(): con "cauteloso" y "resuelto" queda la tarjeta, como
             * hasta hoy; solo con "directo" se ejecutan en el acto.
             */
            case 'proponer_gasto':
                return self::resultado(self::quizas_auto_confirmar(
                    $contexto,
                    $conversation,
                    $assistant_message,
                    PropuestaGastoIaHelper::proponer($contexto, $assistant_message, $input)
                ));

            case 'proponer_pago':
                return self::resultado(self::quizas_auto_confirmar(
                    $contexto,
                    $conversation,
                    $assistant_message,
                    PropuestaPagoIaHelper::proponer($contexto, $assistant_message, $input)
                ));

            case 'proponer_tarea':
                return self::resultado(self::quizas_auto_confirmar(
                    $contexto,
                    $conversation,
                    $assistant_message,
                    PropuestaTareaIaHelper::proponer_tarea($contexto, $assistant_message, $input)
                ));

            case 'proponer_cambios_en_tarea':
                return self::resultado(self::quizas_auto_confirmar(
                    $contexto,
                    $conversation,
                    $assistant_message,
                    PropuestaTareaIaHelper::proponer_cambios($contexto, $assistant_message, $input)
                ));

            case 'proponer_marcar_tarea_hecha':
                return self::resultado(self::quizas_auto_confirmar(
                    $contexto,
                    $conversation,
                    $assistant_message,
                    PropuestaTareaIaHelper::proponer_marcar_hecha($contexto, $assistant_message, $input)
                ));

            case 'proponer_combo':
                return self::resultado(self::quizas_auto_confirmar(
                    $contexto,
                    $conversation,
                    $assistant_message,
                    PropuestaComboIaHelper::proponer($contexto, $assistant_message, $input)
                ));

            case 'proponer_oferta':
                return self::resultado(self::quizas_auto_confirmar(
                    $contexto,
                    $conversation,
                    $assistant_message,
                    PropuestaOfertaIaHelper::proponer($contexto, $assistant_message, $input)
                ));

            case 'proponer_compra_con_factura':
                return self::resultado(self::quizas_auto_confirmar(
                    $contexto,
                    $conversation,
                    $assistant_message,
                    PropuestaCompraConFacturaIaHelper::proponer($contexto, $assistant_message, $input)
                ));

            case 'proponer_foto_sucursal':
                return self::resultado(self::quizas_auto_confirmar(
                    $contexto,
                    $conversation,
                    $assistant_message,
                    PropuestaFotoSucursalIaHelper::proponer($contexto, $assistant_message, $input)
                ));

            /*
             * Misión asistente-masivas-imagenes-y-remito. Las de categorías y de diseño de PDF las
             * implementa el constructor B (contrato §6); acá solo se wirean por nombre y firma.
             */
            case 'consultar_categorias_sin_imagen':
                return self::resultado(PropuestaImagenesCategoriasIaHelper::consultar($contexto));

            case 'proponer_imagenes_para_categorias':
                return self::resultado(self::quizas_auto_confirmar(
                    $contexto,
                    $conversation,
                    $assistant_message,
                    PropuestaImagenesCategoriasIaHelper::proponer($contexto, $assistant_message, $input)
                ));

            case 'contar_articulos_por_filtro':
                return self::resultado(FiltroDeArticulosIaHelper::contar_para_la_ia($contexto->owner_id, $input));

            case 'proponer_imagenes_para_articulos':
                return self::resultado(self::quizas_auto_confirmar(
                    $contexto,
                    $conversation,
                    $assistant_message,
                    PropuestaImagenesArticulosIaHelper::proponer($contexto, $assistant_message, $input)
                ));

            // 🔴 SIN quizas_auto_confirmar(), a propósito: la masiva SIEMPRE deja tarjeta (ver AUTO_CONFIRMABLES).
            case 'proponer_actualizacion_masiva':
                return self::resultado(PropuestaActualizacionMasivaIaHelper::proponer($contexto, $assistant_message, $input));

            case 'consultar_disenos_de_pdf':
                return self::resultado(PropuestaDisenoPdfIaHelper::consultar($contexto, EntradaDeCargaIa::valor($input, 'tipo')));

            case 'proponer_cambio_en_diseno_pdf':
                return self::resultado(self::quizas_auto_confirmar(
                    $contexto,
                    $conversation,
                    $assistant_message,
                    PropuestaDisenoPdfIaHelper::proponer($contexto, $assistant_message, $input)
                ));

            // Misión cheques-endoso-y-bancos (21/9/2026).
            case 'consultar_bancos_de_cheques':
                return self::resultado(PropuestaBancosChequesIaHelper::consultar($contexto));

            // 🔴 SIN quizas_auto_confirmar(), a propósito: unificar bancos SIEMPRE deja tarjeta (ver AUTO_CONFIRMABLES).
            case 'proponer_cuotas_tienda':
                return self::resultado(PropuestaCuotasTiendaIaHelper::proponer($contexto, $assistant_message, $input));

            case 'proponer_unificar_bancos_de_cheques':
                return self::resultado(PropuestaBancosChequesIaHelper::proponer($contexto, $assistant_message, $input));


            /*
             * Misión asistente-omnisciente (21/9/2026), corrida a tres modos por la misión
             * asistente-capacidades-y-hilos (22/9/2026): el alta, la edición y la venta pasan por la
             * puerta única y solo se ejecutan solas con el dueño en "directo". 🔴 La BAJA no: va SIN
             * la auto-confirmación del agente, en ningún modo, porque 31 de las 40 entidades no
             * tienen SoftDeletes y un borrado no se deshace (ver NUNCA_AUTO_CONFIRMABLES).
             */
            case 'que_puedo_cargar':
                // Con el contexto, el de `article` dice además las listas y los depósitos de ESTE
                // negocio (misión alta-por-agente-margen-y-stock, 29/9/2026).
                return self::resultado(CatalogoDeEscrituraIaHelper::que_puedo_cargar(EntradaDeCargaIa::valor($input, 'entidad'), $contexto));

            case 'proponer_alta':
                /*
                 * Los extras del alta de un artículo (foto y descripción) se separan de `datos` acá:
                 * no son campos de la pantalla de artículos y validar_campos() los rechazaría. Misión
                 * asistente-fotos-barras-y-compras (24/9/2026), ver AltaDeArticuloConFotoIaHelper.
                 */
                list($datos_del_alta, $extras_del_alta) = AltaDeArticuloConFotoIaHelper::separar(
                    $input,
                    self::objeto_como_array(EntradaDeCargaIa::valor($input, 'datos'))
                );

                return self::resultado(self::quizas_auto_confirmar(
                    $contexto,
                    $conversation,
                    $assistant_message,
                    PropuestaGenericaIaHelper::proponer_alta(
                        $contexto,
                        $assistant_message,
                        EntradaDeCargaIa::valor($input, 'entidad'),
                        $datos_del_alta,
                        EntradaDeCargaIa::valor($input, 'reemplaza_a'),
                        $extras_del_alta
                    )
                ));

            case 'proponer_edicion':
                return self::resultado(self::quizas_auto_confirmar(
                    $contexto,
                    $conversation,
                    $assistant_message,
                    PropuestaGenericaIaHelper::proponer_edicion(
                        $contexto,
                        $assistant_message,
                        EntradaDeCargaIa::valor($input, 'entidad'),
                        EntradaDeCargaIa::valor($input, 'registro'),
                        self::objeto_como_array(EntradaDeCargaIa::valor($input, 'cambios')),
                        EntradaDeCargaIa::valor($input, 'reemplaza_a'),
                        EntradaDeCargaIa::valor($input, 'margenes_por_lista'),
                        EntradaDeCargaIa::valor($input, 'precio_final_objetivo')
                    )
                ));

            case 'proponer_baja':
                return self::resultado(PropuestaGenericaIaHelper::proponer_baja(
                    $contexto,
                    $assistant_message,
                    EntradaDeCargaIa::valor($input, 'entidad'),
                    EntradaDeCargaIa::valor($input, 'registro'),
                    EntradaDeCargaIa::valor($input, 'reemplaza_a')
                ));

            case 'proponer_venta':
                return self::resultado(self::quizas_auto_confirmar(
                    $contexto,
                    $conversation,
                    $assistant_message,
                    PropuestaVentaIaHelper::proponer($contexto, $assistant_message, $input, EntradaDeCargaIa::valor($input, 'reemplaza_a'))
                ));

            /*
             * Misión asistente-ventas-y-fotos (21/9/2026), revisada el 22/9 por la misión
             * asistente-capacidades-y-hilos: la foto de un artículo SIGUE sin auto-confirmarse en
             * "resuelto" (se publica en la tienda, dispara Tienda Nube y Mercado Libre y se replica
             * en los comercios vinculados: su tipo no está en AUTO_CONFIRMABLES), pero en "directo"
             * sí, porque ahí el dueño ya pidió a conciencia que las cargas se hagan solas. Las dos
             * cosas las decide el modo adentro de la puerta única.
             */
            case 'proponer_foto_articulo':
                return self::resultado(self::quizas_auto_confirmar(
                    $contexto,
                    $conversation,
                    $assistant_message,
                    PropuestaFotoArticuloIaHelper::proponer($contexto, $assistant_message, $input)
                ));

            // P6 (16/11/2026): sacar fotos. La propuesta trae requiere_confirmacion: nunca se ejecuta sola.
            case 'quitar_foto_articulo':
                return self::resultado(self::quizas_auto_confirmar(
                    $contexto,
                    $conversation,
                    $assistant_message,
                    PropuestaFotoArticuloIaHelper::proponer_quitar($contexto, $assistant_message, $input)
                ));

            /*
             * Misión asistente-capacidades-y-hilos (22/9/2026). Las dos de stock pasan por la
             * puerta única: con el dueño en "directo" se hacen en el acto, y en los otros dos modos
             * dejan tarjeta. Mover stock entre dos depósitos del mismo negocio no cambia el stock
             * total ni toca plata, y dejarlo en un número se deshace con otra carga igual de barata.
             */
            case 'proponer_movimiento_de_stock':
                return self::resultado(self::quizas_auto_confirmar(
                    $contexto,
                    $conversation,
                    $assistant_message,
                    PropuestaStockIaHelper::proponer_movimiento($contexto, $assistant_message, $input)
                ));

            case 'proponer_stock_en_deposito':
                return self::resultado(self::quizas_auto_confirmar(
                    $contexto,
                    $conversation,
                    $assistant_message,
                    PropuestaStockIaHelper::proponer_stock_en_deposito($contexto, $assistant_message, $input)
                ));

            /*
             * El presupuesto también pasa por la puerta: no toca stock, ni caja, ni cuenta
             * corriente (eso pasa recién al confirmarlo desde la pantalla de Presupuestos), así que
             * uno de más se borra. Ver PropuestaPresupuestoIaHelper.
             */
            case 'proponer_presupuesto':
                return self::resultado(self::quizas_auto_confirmar(
                    $contexto,
                    $conversation,
                    $assistant_message,
                    PropuestaPresupuestoIaHelper::proponer($contexto, $assistant_message, $input)
                ));

            /*
             * Cambios en un presupuesto que ya existe (U4 de asistente-diario-20261204, D2): mismo criterio que el alta. No toca
             * stock, ni caja, ni cuenta corriente, y la tarjeta trae el total nuevo; en «directo» se aplica en el acto.
             */
            case 'proponer_cambios_en_presupuesto':
                return self::resultado(self::quizas_auto_confirmar(
                    $contexto,
                    $conversation,
                    $assistant_message,
                    EdicionDePresupuestoIaHelper::proponer($contexto, $assistant_message, $input)
                ));

            // 🔴 SIN quizas_auto_confirmar(), a propósito: los permisos de un empleado SIEMPRE dejan
            // tarjeta, en todos los modos (ver NUNCA_AUTO_CONFIRMABLES).
            case 'proponer_permiso_de_empleado':
                return self::resultado(PropuestaPermisoEmpleadoIaHelper::proponer($contexto, $assistant_message, $input));

            /*
             * Misión asistente-mcp (22/9/2026): las acciones de pantalla. Las dos primeras son de
             * lectura y contestan en el acto; la de POST/PUT pasa por la puerta única, como el
             * resto de lo que hace la pantalla; la de DELETE no (ver más abajo).
             */
            case 'que_acciones_de_pantalla_hay':
                $pagina = EntradaDeCargaIa::valor($input, 'pagina');
                return self::resultado(CatalogoDeAccionesDePantallaIaHelper::lista(
                    EntradaDeCargaIa::texto($input, 'buscar'),
                    EntradaDeCargaIa::texto($input, 'metodo'),
                    is_null($pagina) ? 1 : (int) $pagina
                ));

            case 'consultar_por_pantalla':
                return self::resultado(PropuestaAccionDePantallaIaHelper::consultar(
                    $contexto,
                    EntradaDeCargaIa::texto($input, 'ruta'),
                    self::objeto_como_array(EntradaDeCargaIa::valor($input, 'parametros')),
                    self::objeto_como_array(EntradaDeCargaIa::valor($input, 'consulta'))
                ));

            case 'proponer_accion_de_pantalla':
                return self::resultado(self::quizas_auto_confirmar(
                    $contexto,
                    $conversation,
                    $assistant_message,
                    PropuestaAccionDePantallaIaHelper::proponer(
                        $contexto,
                        $assistant_message,
                        EntradaDeCargaIa::texto($input, 'metodo'),
                        EntradaDeCargaIa::texto($input, 'ruta'),
                        self::objeto_como_array(EntradaDeCargaIa::valor($input, 'parametros')),
                        self::objeto_como_array(EntradaDeCargaIa::valor($input, 'cuerpo')),
                        EntradaDeCargaIa::texto($input, 'descripcion'),
                        EntradaDeCargaIa::valor($input, 'reemplaza_a')
                    )
                ));

            // 🔴 SIN quizas_auto_confirmar(), a propósito: un borrado por pantalla SIEMPRE deja
            // tarjeta, en todos los modos (ver NUNCA_AUTO_CONFIRMABLES): no se conoce ni la tabla.
            case 'proponer_borrado_por_pantalla':
                return self::resultado(PropuestaAccionDePantallaIaHelper::proponer_borrado(
                    $contexto,
                    $assistant_message,
                    EntradaDeCargaIa::texto($input, 'ruta'),
                    self::objeto_como_array(EntradaDeCargaIa::valor($input, 'parametros')),
                    EntradaDeCargaIa::texto($input, 'descripcion'),
                    EntradaDeCargaIa::valor($input, 'reemplaza_a')
                ));

            /*
             * Misión asistente-envios-a-clientes (16/10/2026): los envíos a clientes.
             * 🔴 SIN pasar por la puerta de la auto-confirmación, a propósito: los tres SIEMPRE esperan
             * el sí de la persona, en todos los modos (ver NUNCA_AUTO_CONFIRMABLES): un mensaje que
             * salió no se desmanda. (Estos comentarios no nombran la función de la puerta: los tests
             * 36, 51 y 55 leen cada `case` como texto y buscan ese nombre.)
             */
            case 'proponer_envio_de_comprobante':
                return self::resultado(PropuestaEnvioComprobanteIaHelper::proponer($contexto, $assistant_message, $input));

            // 🔴 SIN la auto-confirmación, a propósito (ver NUNCA_AUTO_CONFIRMABLES).
            case 'proponer_recordatorios_de_cobro':
                return self::resultado(PropuestaRecordatoriosCobroIaHelper::proponer($contexto, $assistant_message, $input));

            // 🔴 SIN la auto-confirmación, a propósito (ver NUNCA_AUTO_CONFIRMABLES).
            case 'proponer_promocion_por_whatsapp':
                return self::resultado(PropuestaPromocionWhatsappIaHelper::proponer($contexto, $assistant_message, $input));

            /*
             * Misión agente-mejoras-uso-real (29/10/2026): la compra sin artículos. 🔴 SIN la puerta de
             * la auto-confirmación, a propósito: mueve la deuda con el proveedor por un número dictado,
             * y espera el sí de la persona en todos los modos (ver NUNCA_AUTO_CONFIRMABLES).
             */
            case 'proponer_compra_sin_articulos':
                return self::resultado(PropuestaCompraSinArticulosIaHelper::proponer($contexto, $assistant_message, $input));

            /*
             * El cambio de proveedor de una compra del agente pasa por la puerta única: con el dueño
             * en "directo" se hace en el acto (como un pago, mueve plata entre cuentas corrientes y el
             * dueño pidió que todo se haga solo); en "resuelto" y "cauteloso" deja tarjeta.
             */
            // 🔴 SIN la auto-confirmación, a propósito (ver NUNCA_AUTO_CONFIRMABLES): son cantidades dictadas por audio.
            case 'proponer_compra_con_articulos':
                return self::resultado(PropuestaCompraConArticulosIaHelper::proponer($contexto, $assistant_message, $input));

            // 🔴 SIN la auto-confirmación, a propósito (ver NUNCA_AUTO_CONFIRMABLES).
            case 'proponer_equivalencia':
                return self::resultado(PropuestaEquivalenciaIaHelper::proponer($contexto, $assistant_message, $input));

            // Misión asistente-diario-20261218 (X1): los proveedores borrados. 🔴 SIN la auto-confirmación (ver NUNCA_AUTO_CONFIRMABLES).
            case 'consultar_proveedores_borrados':
                return self::resultado(ProveedoresBorradosIaHelper::consultar($contexto, EntradaDeCargaIa::texto($input, 'busqueda')));

            case 'proponer_restaurar_proveedor':
                return self::resultado(ProveedoresBorradosIaHelper::proponer($contexto, $assistant_message, $input));

            /*
             * Misión agente-borrado-masivo (19/12/2026): el borrado masivo de artículos. 🔴 SIN la puerta de la
             * auto-confirmación, a propósito: siempre espera el sí (ver NUNCA_AUTO_CONFIRMABLES).
             */
            case 'proponer_borrado_masivo_de_articulos':
                return self::resultado(PropuestaBorradoMasivoArticulosIaHelper::proponer($contexto, $assistant_message, $input));

            case 'proponer_cambio_de_proveedor_de_compra':
                return self::resultado(self::quizas_auto_confirmar(
                    $contexto,
                    $conversation,
                    $assistant_message,
                    CambioDeProveedorDeCompraIaHelper::proponer($contexto, $assistant_message, $input)
                ));

            /*
             * El reescaneo de una factura que falló: inocuo como la compra con factura (vuelve a correr
             * una lectura sobre la misma compra), así que pasa por la puerta y en "resuelto" y
             * "directo" se hace en el acto.
             */
            case 'proponer_reintento_de_escaneo':
                return self::resultado(self::quizas_auto_confirmar(
                    $contexto,
                    $conversation,
                    $assistant_message,
                    ReintentoDeEscaneoIaHelper::proponer($contexto, $assistant_message, $input)
                ));

            /*
             * Misión agente-mejoras-uso-real (29/10/2026): el pedido al chat de soporte. Sin tarjeta y sin
             * pasar por quizas_auto_confirmar(): no es una carga del negocio, es un mensaje a ComercioCity
             * que la persona pidió (las guardas, el tope y el corte del MCP viven en el helper y en
             * McpHerramientasHelper::EXCLUIDAS).
             */
            case 'pedir_ayuda_a_soporte':
                return self::resultado(\App\Http\Controllers\Helpers\asistente_ia\PedidoDeAyudaASoporteIaHelper::pedir($contexto, $assistant_message, $input));

            /*
             * Misión agente-mejoras-diario-30-10 (B2, 31/10/2026): el texto de la promo para que la persona lo
             * mande ella. Sin tarjeta, sin pasar por quizas_auto_confirmar() y sin el corte del WhatsApp con
             * clientes: no manda nada (ver PropuestaPromocionWhatsappIaHelper::texto_para_reenviar).
             */
            case 'armar_texto_de_promocion':
                return self::resultado(PropuestaPromocionWhatsappIaHelper::texto_para_reenviar($contexto, $input));

            /*
             * Misión asistente-diario-20261116 (rama B, 30/10 #2): el ajuste de stock por lote. 🔴 SIN la puerta
             * de la auto-confirmación, a propósito: siempre espera el sí (ver NUNCA_AUTO_CONFIRMABLES).
             */
            case 'proponer_ajuste_de_stock_por_lote':
                return self::resultado(PropuestaAjusteDeStockPorLoteIaHelper::proponer($contexto, $assistant_message, $input));

            /*
             * Misión asistente-diario-20261216 (tanda T1, S1): el stock de todo el inventario desde una planilla adjunta. 🔴 SIN la puerta de la
             * auto-confirmación, a propósito: siempre espera el sí (ver NUNCA_AUTO_CONFIRMABLES).
             */
            case 'proponer_ajuste_de_stock_por_planilla':
                return self::resultado(PropuestaAjusteDeStockPorPlanillaIaHelper::proponer($contexto, $assistant_message, $input));

            /*
             * Misión asistente-diario-20261119 (rama C, A4): el renombre masivo. 🔴 SIN la puerta de la
             * auto-confirmación, a propósito: siempre espera el sí (ver NUNCA_AUTO_CONFIRMABLES).
             */
            case 'proponer_renombre_masivo':
                return self::resultado(PropuestaRenombreMasivoIaHelper::proponer($contexto, $assistant_message, $input));

            /*
             * Misión asistente-diario-20261121 (M1): destacar un artículo en la tienda. 🔴 SIN la puerta de la
             * auto-confirmación, a propósito: siempre espera el sí (ver NUNCA_AUTO_CONFIRMABLES).
             */
            case 'proponer_destacado_articulo':
                return self::resultado(PropuestaDestacadoArticuloIaHelper::proponer($contexto, $assistant_message, $input));

            /*
             * Misión asistente-diario-20261119 (rama C, M3): la foto a medida. Sin tarjeta: no toca el negocio,
             * arma la foto, su link y un imagen_id nuevo para proponer_foto_articulo.
             */
            case 'ajustar_foto_a_medida':
                return self::resultado(FotoAMedidaIaHelper::ajustar(
                    $contexto,
                    ($assistant_message instanceof AiMessage) ? $assistant_message : null,
                    $input
                ));

            /*
             * Misión asistente-diario-20261213 (M4, M5 y M6): mostrar una foto de la conversación, recortarla y ponerle el logo.
             * Sin tarjeta: arman una imagen nueva, su link y el adjunto (ver EdicionDeFotoIaHelper).
             */
            case 'mostrar_foto_de_la_conversacion':
                return self::resultado(EdicionDeFotoIaHelper::mostrar($contexto, ($assistant_message instanceof AiMessage) ? $assistant_message : null, $input));

            case 'recortar_foto':
                return self::resultado(EdicionDeFotoIaHelper::recortar($contexto, ($assistant_message instanceof AiMessage) ? $assistant_message : null, $input));

            case 'poner_marca_de_agua':
                return self::resultado(EdicionDeFotoIaHelper::poner_marca_de_agua($contexto, ($assistant_message instanceof AiMessage) ? $assistant_message : null, $input));

            case 'confirmar_carga_pendiente':
                return self::resultado(ConfirmacionPorTextoIaHelper::confirmar($conversation, $assistant_message, EntradaDeCargaIa::valor($input, 'tarjeta_id')));

            case 'cancelar_carga_pendiente':
                return self::resultado(ConfirmacionPorTextoIaHelper::cancelar($conversation, $assistant_message, EntradaDeCargaIa::valor($input, 'tarjeta_id')));
        }

        return [
            'content'  => 'Tool desconocida: '.$tool_name,
            'is_error' => true,
        ];
    }

    /**
     * `datos` y `cambios` de las genéricas llegan como objeto JSON (array asociativo); cualquier
     * otra cosa —un string, una lista, nada— se trata como "sin campos" y la propuesta contesta
     * con lo que falta.
     *
     * @param  mixed  $valor
     * @return array
     */
    protected static function objeto_como_array($valor): array
    {
        if ($valor instanceof \stdClass) {

            $valor = (array) $valor;
        }

        if (!is_array($valor)) {

            return [];
        }

        // Una lista ([["campo", "valor"]]) no es un objeto: se descarta entera.
        foreach (array_keys($valor) as $clave) {

            if (!is_string($clave)) {

                return [];
            }
        }

        return $valor;
    }

    /**
     * Contenido JSON del tool_result. El fallback `?: '[]'` es el mismo que el resto de las tools:
     * con UTF-8 inválido en la base json_encode devuelve false y un content false rompería el request
     * siguiente del loop.
     *
     * @param  mixed  $datos
     * @return array
     */
    protected static function resultado($datos): array
    {
        return [
            'content'  => json_encode($datos, JSON_UNESCAPED_UNICODE) ?: '[]',
            'is_error' => false,
        ];
    }

    /**
     * Los tipos que se auto-ejecutan con ESE modo de confianza, ya filtrados por los que no se
     * auto-ejecutan nunca (misión asistente-capacidades-y-hilos, 22/9/2026).
     *
     * Un modo que no se reconoce —"cauteloso", una columna vacía o un valor viejo— devuelve la lista
     * vacía: sin modo legible no se ejecuta nada solo, que es exactamente lo que hacía el `!==
     * 'resuelto'` de antes de esta misión.
     *
     * @param  string  $confianza
     * @return array<int, string>
     */
    public static function auto_confirmables_de($confianza): array
    {
        $confianza = (string) $confianza;

        if ($confianza === ConfianzaDelAgenteIaHelper::DIRECTO) {

            $lista = self::AUTO_CONFIRMABLES_DIRECTO;

        } elseif ($confianza === ConfianzaDelAgenteIaHelper::RESUELTO) {

            $lista = self::AUTO_CONFIRMABLES;

        } else {

            return [];
        }

        // 🔴 La segunda guarda de NUNCA_AUTO_CONFIRMABLES: ver el docblock de esa constante.
        return array_values(array_diff($lista, self::NUNCA_AUTO_CONFIRMABLES));
    }

    /**
     * true si la herramienta es una CARGA: una que propone una tarjeta o la que confirma una
     * pendiente (misión asistente-capacidades-y-hilos, 22/9/2026).
     *
     * La usa el loop de AsistenteIaService para saber que el turno "tocó" una carga y tiene que
     * seguir con el modelo Profundo. Va por el prefijo `proponer_` a propósito: una capacidad nueva
     * que respete el nombre de la casa queda cubierta sin tocar este método. Las consultas
     * (`consultar_*`, `contar_*`, `que_puedo_cargar`) y la cancelación NO son cargas: una consulta
     * de solo lectura nunca tiene por qué encarecerse.
     *
     * @param  string  $tool_name
     * @return bool
     */
    public static function es_de_carga($tool_name): bool
    {
        $tool_name = (string) $tool_name;

        if (strpos($tool_name, 'proponer_') === 0) {

            return true;
        }

        return $tool_name === 'confirmar_carga_pendiente';
    }

    /**
     * Si la propuesta recién creada es de un tipo que el MODO DE CONFIANZA del dueño auto-ejecuta,
     * la confirma en el acto y devuelve el resultado ejecutado; si no, devuelve la propuesta tal
     * cual (queda como una tarjeta más, para confirmar a mano). Misión
     * foto-sucursal-y-asistente-configurable, corrida a tres modos el 22/9/2026.
     *
     * 🔴 Es la única puerta a la auto-ejecución. Una respuesta negativa de proponer() (faltan datos,
     * sin permiso, sin foto) no tiene tarjeta_id y sale sin tocar nada. Y el catch es la red: si la
     * confirmación en el acto lanzara, la tarjeta ya quedó propuesta y la persona la puede confirmar
     * a mano — la carga nunca se pierde por auto-ejecutar.
     *
     * 🔴 Y EL CATCH LE AVISA AL MODELO QUE NO SE EJECUTÓ. Antes devolvía la propuesta muda, y en
     * "resuelto" eso era casi inofensivo. En "directo" no: el prompt le dijo al modelo que sus
     * cargas se hacen solas, así que una propuesta muda es justo lo que lo lleva a escribir "listo,
     * ya lo cargué" sobre algo que quedó sin hacer — el defecto más grave del 22/9 en demo3 (cuatro
     * anuncios de "quedó registrado" contra cero ventas, cero compras y cero proveedores). La nota
     * dice qué pasó de verdad y le prohíbe inventar el motivo.
     *
     * @param  ContextoDeCargaIa  $contexto
     * @param  \App\Models\AiConversation  $conversation
     * @param  \App\Models\AiMessage|null  $assistant_message
     * @param  mixed  $respuesta  Lo que devolvió la herramienta proponer_.
     * @return mixed
     */
    protected static function quizas_auto_confirmar(ContextoDeCargaIa $contexto, AiConversation $conversation, $assistant_message, $respuesta)
    {
        if (!is_array($respuesta) || empty($respuesta['ok']) || empty($respuesta['tarjeta_id'])) {

            return $respuesta;
        }

        $tipo = isset($respuesta['tipo']) ? (string) $respuesta['tipo'] : '';

        $owner = $contexto->owner;

        if (!in_array($tipo, self::auto_confirmables_de(ConfianzaDelAgenteIaHelper::guardada($owner)), true)
            // P4 (misión asistente-mejoras-4-dias): o la ejecuta el sí que la persona ya dio sin propuesta.
            && !\App\Http\Controllers\Helpers\asistente_ia\SiQueRearmaLaCargaIaHelper::ejecuta($conversation, $assistant_message, $tipo, ConfianzaDelAgenteIaHelper::guardada($owner))) {

            return $respuesta;
        }

        /*
         * Una propuesta de un tipo auto-confirmable puede pedir igual la confirmación de la persona
         * cuando ESTA tanda no es inocua: hoy, imágenes de categorías que van a REEMPLAZAR imágenes ya
         * cargadas (PropuestaImagenesCategoriasIaHelper marca `requiere_confirmacion`). El tipo dice
         * "en general se puede"; la propuesta dice "esta vez no". Se respeta la propuesta.
         */
        if (!empty($respuesta['requiere_confirmacion'])) {

            return $respuesta;
        }

        /*
         * 🔴 NI SI LA MISMA CARGA YA SE CONFIRMÓ HACE UN INSTANTE (misión
         * asistente-capacidades-y-hilos, 22/9/2026). `confirmada_parecida` es la defensa contra el
         * doble registro de AccionesIaHelper: hay una tarjeta CONFIRMADA con la misma clave,
         * resuelta después del mensaje que disparó esta respuesta. Con la confirmación a mano eso
         * era un aviso —la persona miraba y decidía—, pero en "directo" auto-ejecutar encima es,
         * lisa y llanamente, cargar el mismo gasto o la misma venta dos veces. Se deja la tarjeta
         * con su aviso y decide la persona, que es lo que esa guarda vino a garantizar.
         */
        if (!empty($respuesta['confirmada_parecida'])) {

            return $respuesta;
        }

        try {

            $confirmada = ConfirmacionPorTextoIaHelper::confirmar_del_agente($conversation, (int) $respuesta['tarjeta_id']);

            // P7 y K9 (asistente-diario-20261214): en el acto el modelo lee el resultado, no la propuesta: los importes de cada renglón
            // y lo que K9 dice del precio (margen, precio que queda, exacto, IVA y su nota) también.
            // Revisión 1 (ronda 2): el aviso del presupuesto anterior también sobrevive a la auto-confirmación.
            foreach (['renglones', 'nota_de_importes', 'precio_que_queda', 'margen_calculado', 'exacto', 'lleva_iva', 'nota_del_precio', 'presupuesto_anterior'] as $clave_de_importes) {

                if (is_array($confirmada) && !empty($confirmada['ok']) && array_key_exists($clave_de_importes, $respuesta)) {

                    $confirmada[$clave_de_importes] = $respuesta[$clave_de_importes];
                }
            }

            return $confirmada;

        } catch (\Throwable $e) {

            Log::warning('HerramientasDeCarga: no se pudo auto-confirmar una tarjeta', [
                'ai_conversation_id' => (int) $conversation->id,
                'tarjeta_id'         => (int) $respuesta['tarjeta_id'],
                'confianza'          => ConfianzaDelAgenteIaHelper::guardada($owner),
                'error'              => $e->getMessage(),
            ]);

            $respuesta['nota'] = self::NOTA_AUTO_EJECUCION_FALLIDA;

            return $respuesta;
        }
    }

    /**
     * Esquema de las filas de pago, compartido por las tres propuestas que mueven plata.
     *
     * @return array
     */
    protected static function esquema_de_pagos(): array
    {
        return [
            'type'        => 'array',
            'description' => 'Cómo se pagó. Una fila por cada cheque y una por cada otro método elegido, aun si varios cheques usan el mismo método. Los importes deben sumar el total; no inventes importes, números ni métodos.',
            'items'       => [
                'type'       => 'object',
                'properties' => [
                    'metodo_de_pago_id' => [
                        'type'        => 'integer',
                        'description' => 'Id de consultar_opciones_de_carga (solo los que se pueden usar).',
                    ],
                    'monto'             => [
                        'type'        => 'number',
                        'description' => 'Solo si hay más de una fila: los montos tienen que sumar el total.',
                    ],
                    'caja_id'           => [
                        'type'        => 'integer',
                        'description' => 'Caja a la que va (id de consultar_opciones_de_carga: cada caja trae en acepta los métodos que recibe). Si la persona nombró una caja, mandá su id. Si no la mandás se usa la caja por defecto y la tarjeta lo avisa; si no hay, la herramienta te pide preguntarla. 🔴 Con un cheque NO se manda: un cheque no entra a ninguna caja al cargarse.',
                    ],
                    /*
                     * Misión asistente-capacidades-y-hilos (22/9/2026): el cheque. Va adentro de la
                     * fila y no como una herramienta aparte porque ES una fila del mismo array de
                     * métodos de pago del mismo endpoint — el camino de ejecución ya lo soportaba
                     * (`ChequeHelper::crear_cheque()`), lo que faltaba era poder describirlo.
                     */
                    'cheque'            => [
                        'type'        => 'object',
                        'description' => 'Solo cuando el método de pago es un cheque. Sin esto, el cheque se guardaría sin número, sin banco y sin fecha, y nadie podría reconocerlo después en la pantalla de Cheques.',
                        'properties'  => [
                            'numero'        => [
                                'type'        => 'string',
                                'description' => 'Número del cheque, tal como está impreso en el cheque o en la foto, o como lo dijo la persona. Si no se lee, preguntalo: nunca lo inventes ni numeres los cheques correlativos (1, 2, 3...).',
                            ],
                            'banco'         => [
                                'type'        => 'string',
                                'description' => 'Banco del cheque, como lo dijo la persona ("Banco Nación").',
                            ],
                            'fecha_pago'    => [
                                'type'        => 'string',
                                'description' => 'AAAA-MM-DD. Es el VENCIMIENTO: la fecha a partir de la cual se puede cobrar.',
                            ],
                            'fecha_emision' => [
                                'type'        => 'string',
                                'description' => 'AAAA-MM-DD, solo si figura en el cheque o la dice la persona. Si no, no la mandes: queda sin informar. No puede ser posterior al vencimiento.',
                            ],
                            'es_echeq'      => [
                                'type'        => 'boolean',
                                'description' => 'true si es un e-cheq (electrónico).',
                            ],
                            'notes'         => [
                                'type' => 'string',
                            ],
                        ],
                        'required'    => ['numero', 'banco', 'fecha_pago'],
                    ],
                ],
                'required'   => ['metodo_de_pago_id'],
            ],
        ];
    }

    /**
     * Esquema de la repetición de una tarea.
     *
     * @return array
     */
    protected static function esquema_de_repeticion(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'cada'   => [
                    'type'        => 'integer',
                    'description' => 'Cada cuántas unidades se repite (1 = todas).',
                ],
                'unidad' => [
                    'type' => 'string',
                    'enum' => ['dia', 'semana', 'mes', 'año'],
                ],
                'hasta'  => [
                    'type'        => 'string',
                    'description' => 'AAAA-MM-DD de la última vez, si tiene fin.',
                ],
            ],
            'required'   => ['cada', 'unidad'],
        ];
    }

    /**
     * Esquema de `filtros`, compartido por contar_articulos_por_filtro, proponer_imagenes_para_articulos
     * y proponer_actualizacion_masiva (misión asistente-masivas-imagenes-y-remito). Los campos son
     * los de FiltroDeArticulosIaHelper::CAMPOS: el enum se arma desde ahí para que un campo nuevo no
     * quede declarado en un lado y no en el otro. La lista es una constante, así que el orden del
     * enum es estable entre llamadas (caché de prompt).
     *
     * @return array
     */
    public static function esquema_de_filtros(): array
    {
        return [
            'type'        => 'array',
            'description' => 'Los filtros que tienen que cumplir los artículos, TODOS a la vez. Por campo: proveedor, categoria, sub_categoria, marca → igual (valor = el NOMBRE), uno_de (valor = los NOMBRES separados por coma: "Surfish, Bando, Tica"; de 2 a 20), en_blanco, no_en_blanco. nombre, codigo_de_barras, codigo_de_proveedor, sku, plu, descripcion, titulo_seo → contiene, igual, en_blanco, no_en_blanco. costo, precio_final, precio_manual, margen_de_ganancia, stock, stock_minimo, precio_promocional, margen_de_ganancia_blanco, precio_final_blanco, costo_real, medida, unidades_individuales → igual, mayor, menor, en_blanco, no_en_blanco. precio_actualizado, stock_actualizado, fecha_de_alta, fecha_de_modificacion → desde, hasta (los dos inclusivos), igual, mayor, menor, en_blanco, no_en_blanco, con el valor como AAAA-MM-DD ("el precio no se actualizó desde junio" es precio_actualizado hasta 2026-06-01). en_tienda, destacado, en_oferta, precio_pausado, es_insumo, aplica_margen_del_proveedor, aplicar_iva, costo_en_dolares, disponible_tienda_nube, en_mercado_libre, omitir_en_lista_pdf → igual con valor si o no. imagen → en_blanco (sin imagen) o no_en_blanco (con imagen). Solo en contar_articulos_por_filtro, en el Excel y en proponer_actualizacion_masiva (no en la búsqueda de imágenes): margen_en_lista (el margen de cada LISTA DE PRECIO) → igual, mayor, menor con el porcentaje, y precio_fijo_en_lista → igual si o no, los dos con lista = el nombre de la lista o "cualquiera"; con listas de precio, margen_de_ganancia (el del artículo) no arma el precio y se rechaza. Solo si el negocio tiene el módulo Vinoteca: bodega y cepa → igual (valor = el NOMBRE), uno_de, en_blanco, no_en_blanco (los filtros van todos juntos: para varias bodegas, marcas, proveedores o rubros a la vez, uno_de con sus nombres). Lista vacía = sin filtro.',
            'items'       => [
                'type'       => 'object',
                'properties' => [
                    'campo'    => [
                        'type' => 'string',
                        'enum' => array_keys(FiltroDeArticulosIaHelper::CAMPOS),
                    ],
                    'operador' => [
                        'type' => 'string',
                        'enum' => ['igual', 'contiene', 'mayor', 'menor', 'desde', 'hasta', 'en_blanco', 'no_en_blanco', 'uno_de'],
                    ],
                    'valor'    => [
                        'type'        => ['string', 'number'],
                        'description' => 'El nombre, el texto, el número, la fecha AAAA-MM-DD o si/no. Con uno_de, los NOMBRES separados por coma ("Surfish, Bando, Tica"). No va con en_blanco ni no_en_blanco.',
                    ],
                    // Misión agente-mejoras-uso-real (E2): al final, por el prefijo del caché.
                    'lista'    => [
                        'type'        => 'string',
                        'description' => 'Solo con margen_en_lista o precio_fijo_en_lista: el nombre de la lista de precios como lo dijo la persona, o "cualquiera" (en alguna lista; la respuesta trae el conteo de cada una).',
                    ],
                ],
                'required'   => ['campo', 'operador'],
            ],
        ];
    }

    /**
     * Esquema de `orden` (misión asistente-masivas-imagenes-y-remito).
     *
     * @return array
     */
    protected static function esquema_de_orden(): array
    {
        return [
            'type'        => 'string',
            'enum'        => [FiltroDeArticulosIaHelper::ORDEN_PRIMEROS_CREADOS, FiltroDeArticulosIaHelper::ORDEN_ULTIMOS_CREADOS],
            'description' => 'primeros_creados (default): del más viejo al más nuevo por fecha de alta ("los primeros N del inventario"). ultimos_creados: del más nuevo al más viejo.',
        ];
    }

    /**
     * Esquema de `limite` (misión asistente-masivas-imagenes-y-remito).
     *
     * @return array
     */
    protected static function esquema_de_limite(): array
    {
        return [
            'type'        => 'integer',
            'description' => 'Cuántos artículos como máximo, en el orden pedido ("los primeros 100" = orden primeros_creados, limite 100). Sin límite van todos los que cumplen el filtro.',
        ];
    }

    /**
     * Esquema de `reemplaza_a`, común a todas las propuestas.
     *
     * @return array
     */
    protected static function esquema_de_reemplazo(): array
    {
        return [
            'type'        => 'integer',
            'description' => 'tarjeta_id de una tarjeta anterior que esta corrige, si la corrección cambia la subcategoría, la cuenta o la tarea.',
        ];
    }

    /**
     * Esquema de `proveedor_nuevo` (misión asistente-diario-20261116, rama B, A7), común a las tres cargas
     * que resuelven el proveedor por nombre: la compra con factura, la compra sin artículos y el cambio de
     * proveedor. Solo vale en un turno POSTERIOR al que ofreció los parecidos (ver
     * ProveedorDeLaFacturaIaHelper::nuevo_ya_confirmado()).
     *
     * @return array
     */
    protected static function esquema_de_proveedor_nuevo(): array
    {
        return [
            'type'        => 'boolean',
            'description' => 'Opcional: true SOLO si te contesté con proveedores parecidos (opciones.proveedores con parecido) y la persona te dijo que no es ninguno de esos, que es un proveedor nuevo. Nunca lo mandes de entrada: si hay parecidos sin preguntar, no doy de alta ninguno.',
        ];
    }

    /**
     * Esquema de `margenes_por_lista`, común al alta y a la edición de un artículo (misión
     * alta-por-agente-margen-y-stock, 29/9/2026). Lo resuelve MargenesPorListaIaHelper::resolver().
     *
     * @param  string  $descripcion
     * @return array
     */
    protected static function esquema_de_margenes_por_lista($descripcion): array
    {
        return [
            'type'        => 'array',
            'description' => (string) $descripcion,
            'items'       => [
                'type'       => 'object',
                'properties' => [
                    'lista'  => [
                        'type'        => 'string',
                        'description' => 'El nombre de la lista de precios como lo dijo la persona, o "todas".',
                    ],
                    'margen' => [
                        'type'        => 'number',
                        'description' => 'El margen de ganancia en porcentaje: 30 es 30 %.',
                    ],
                ],
                'required'   => ['lista', 'margen'],
            ],
        ];
    }
}
