<?php

namespace Tests\Feature\Vender;

use App\Http\Controllers\Helpers\Afip\AfipWSAAHelper;
use Tests\TestCase;

/**
 * Misión pago-terceros-cc, ronda 3 (revisión): el ticket de acceso (TA) de ARCA es POR SERVICIO. El helper
 * definía las rutas con constantes (`TA_file`, ...) con `if (!defined())`, así que dentro de un mismo
 * proceso el segundo servicio (la constancia, después del padrón A13) leía y escribía el TA del primero.
 *
 * Sin red: se arma un directorio temporal con cert/clave falsos y un TA.xml vigente distinto por servicio.
 * Con el TA vigente `checkWsaa()` no llama a ARCA. Cada instancia tiene que resolver el TA de SU carpeta.
 *
 * PHP 7.4 estricto: sin sintaxis de PHP 8.
 */
class Ticket_de_acceso_de_arca_por_servicio_Test extends TestCase
{
    /** @var string Directorio temporal de la prueba. */
    protected $base_dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base_dir = sys_get_temp_dir().'/ta_por_servicio_'.uniqid();
        mkdir($this->base_dir, 0700, true);
        file_put_contents($this->base_dir.'/cert.crt', 'cert falso');
        file_put_contents($this->base_dir.'/privada.key', 'clave falsa');

        config([
            'services.afip.cert_path' => $this->base_dir.'/cert.crt',
            'services.afip.key_path'  => $this->base_dir.'/privada.key',
            'services.afip.wsaa_path' => $this->base_dir.'/wsaa',
        ]);
    }

    protected function tearDown(): void
    {
        // Limpieza recursiva del directorio temporal.
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->base_dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->base_dir);

        parent::tearDown();
    }

    /**
     * Escribe un TA vigente (vence en 1 hora) para el servicio indicado y devuelve su ruta.
     *
     * @param  string  $ws_name
     * @return string
     */
    protected function escribir_ta_vigente($ws_name)
    {
        $dir = $this->base_dir.'/wsaa/'.$ws_name;
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?><loginTicketResponse version="1.0">'
            .'<header><expirationTime>'.date('c', time() + 3600).'</expirationTime></header>'
            .'<credentials><token>token-'.$ws_name.'</token><sign>sign-'.$ws_name.'</sign></credentials>'
            .'</loginTicketResponse>';

        file_put_contents($dir.'/TA.xml', $xml);

        return $dir.'/TA.xml';
    }

    /**
     * @group cliente_desde_arca
     * @test
     */
    public function cada_servicio_resuelve_el_ta_de_su_propia_carpeta()
    {
        $ta_padron = $this->escribir_ta_vigente('ws_sr_padron_a13');
        $ta_constancia = $this->escribir_ta_vigente('ws_sr_constancia_inscripcion');

        $helper_padron = new AfipWSAAHelper(false, 'ws_sr_padron_a13');
        $helper_constancia = new AfipWSAAHelper(false, 'ws_sr_constancia_inscripcion');

        // Con el TA vigente no se pide uno nuevo a ARCA (no hay red en este test).
        $helper_padron->checkWsaa();
        $helper_constancia->checkWsaa();

        $this->assertSame($ta_padron, $helper_padron->ta_file_path());
        $this->assertSame($ta_constancia, $helper_constancia->ta_file_path());

        // Los TA siguen intactos: el de cada servicio conserva su token.
        $this->assertStringContainsString('token-ws_sr_padron_a13', file_get_contents($helper_padron->ta_file_path()));
        $this->assertStringContainsString('token-ws_sr_constancia_inscripcion', file_get_contents($helper_constancia->ta_file_path()));
    }
}
