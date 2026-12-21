<?php

namespace Tests\Feature;

use App\Models\Auditoria;
use App\Models\Empresa;
use App\Models\PlataformaAjuste;
use App\Models\PseFirma;
use App\Models\SerieCorrelativo;
use App\Services\Pse\ErrorPse;
use App\Services\Pse\FirmadorPse;
use App\Services\Sunat\EnviadorSunat;
use Greenter\Model\Client\Client;
use Greenter\Model\Company\Address;
use Greenter\Model\Company\Company;
use Greenter\Model\Sale\FormaPagos\FormaPagoContado;
use Greenter\Model\Sale\Invoice;
use Greenter\Model\Sale\Legend;
use Greenter\Model\Sale\SaleDetail;
use Greenter\Zip\ZipFly;
use Illuminate\Http\Client\Request as PedidoHttp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreaEscenarioPos;
use Tests\TestCase;

/**
 * Firma de comprobantes con PSE (QPSE). Todas las respuestas del proveedor son simuladas: ningún test sale a la red.
 */
class FirmaPseTest extends TestCase
{
    use CreaEscenarioPos;

    private const XML_FIRMADO = '<?xml version="1.0"?><Invoice><ds:Signature xmlns:ds="http://www.w3.org/2000/09/xmldsig#"><ds:DigestValue>HASHPSE=</ds:DigestValue></ds:Signature></Invoice>';

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenarioBase();
        Cache::flush();
        config(['services.qpse.token' => 'token-de-la-cuenta-1234']);
        PlataformaAjuste::borrar('pse_qpse');
    }

    /** Deja a la empresa registrada en el PSE (pruebas) y firmando con él. */
    private function conPse(array $extra = []): Empresa
    {
        $this->empresa->update([
            'entorno_sunat' => 'beta', 'usuario_sol' => 'MODDATOS', 'clave_sol' => 'moddatos',
            'firma_modo' => 'pse', 'pse_proveedor' => 'qpse', 'pse_usuario' => 'USR1', 'pse_clave' => 'CLAVE1',
            'pse_external_id' => 'ext-1', 'pse_entorno' => 'demo', ...$extra,
        ]);

        return $this->empresa->fresh();
    }

    private function simularQpse(array $firma = [], int $estadoFirma = 200): void
    {
        Http::fake([
            '*/api/auth/cpe/token' => Http::response(['access_token' => 'tok-cpe', 'expires_in' => 600]),
            '*/api/cpe/generar' => Http::response($firma ?: [
                'success' => true, 'external_id' => 'doc-1', 'xml' => base64_encode(self::XML_FIRMADO), 'hash' => 'HASHPSE=',
            ], $estadoFirma),
            '*/api/empresa/crear' => Http::response(['success' => true, 'username' => 'USR9', 'password' => 'CLAVE9']),
            '*/api/empresa/produccion' => Http::response(['success' => true]),
            '*/api/empresas' => Http::response(['success' => true, 'data' => [[
                'external_id' => 'ext-9', 'ruc' => $this->empresa->ruc, 'name' => 'X', 'environment' => 'demo', 'username' => 'USR9', 'password' => 'CLAVE9',
            ]]]),
        ]);
    }

    private function pedidos(string $ruta): int
    {
        return Http::recorded(fn (PedidoHttp $p) => str_contains($p->url(), $ruta))->count();
    }

    private function boleta(): Invoice
    {
        $empresa = (new Company)->setRuc($this->empresa->ruc)->setRazonSocial('EMPRESA TEST')
            ->setAddress((new Address)->setUbigueo('150101')->setDepartamento('LIMA')->setProvincia('LIMA')->setDistrito('LIMA')->setDireccion('AV 1')->setCodLocal('0000'));
        $detalle = (new SaleDetail)->setCodProducto('P1')->setUnidad('NIU')->setCantidad(1)->setMtoValorUnitario(100)->setDescripcion('PRODUCTO')
            ->setMtoBaseIgv(100)->setPorcentajeIgv(18)->setIgv(18)->setTipAfeIgv('10')->setTotalImpuestos(18)->setMtoValorVenta(100)->setMtoPrecioUnitario(118);

        return (new Invoice)->setUblVersion('2.1')->setTipoOperacion('0101')->setTipoDoc('03')->setSerie('B001')->setCorrelativo('7')
            ->setFechaEmision(new \DateTime('2026-12-21 10:00:00'))->setFormaPago(new FormaPagoContado)->setTipoMoneda('PEN')->setCompany($empresa)
            ->setClient((new Client)->setTipoDoc('1')->setNumDoc('12345678')->setRznSocial('CLIENTE'))
            ->setMtoOperGravadas(100)->setMtoIGV(18)->setTotalImpuestos(18)->setValorVenta(100)->setSubTotal(118)->setMtoImpVenta(118)
            ->setDetails([$detalle])->setLegends([(new Legend)->setCode('1000')->setValue('SON CIENTO DIECIOCHO')]);
    }

    public function test_por_defecto_las_empresas_firman_con_su_certificado(): void
    {
        $this->assertSame('propio', DB::table('empresas')->where('id', $this->empresa->id)->value('firma_modo'));
        $this->assertFalse($this->empresa->fresh()->firmaConPse());
    }

    public function test_firma_con_el_pse_y_un_reintento_reutiliza_la_firma(): void
    {
        $empresa = $this->conPse();
        $this->simularQpse();
        $nombre = "{$empresa->ruc}-03-B001-7";

        $this->assertSame(self::XML_FIRMADO, app(FirmadorPse::class)->firmar($empresa, $nombre, '<Invoice/>'));
        $this->assertSame(self::XML_FIRMADO, app(FirmadorPse::class)->firmar($empresa, $nombre, '<Invoice/>'));

        // un solo token y una sola firma pedida; el pedido fue al servidor de pruebas con el XML en base64
        $this->assertSame(1, $this->pedidos('/api/auth/cpe/token'));
        $this->assertSame(1, $this->pedidos('/api/cpe/generar'));
        Http::assertSent(fn (PedidoHttp $p) => str_starts_with($p->url(), 'https://demo-cpe.qpse.pe/api/cpe/generar')
            && $p['xml_filename'] === $nombre && base64_decode($p['xml_content_base64']) === '<Invoice/>' && $p->hasHeader('Authorization', 'Bearer tok-cpe'));

        $guardada = PseFirma::where('empresa_id', $empresa->id)->sole();
        $this->assertSame(['qpse', 'demo', $nombre, 'doc-1'], [$guardada->proveedor, $guardada->entorno, $guardada->nombre, $guardada->external_id]);

        // si el documento cambia (otro contenido) sí se pide una firma nueva
        app(FirmadorPse::class)->firmar($empresa, $nombre, '<Invoice>otro</Invoice>');
        $this->assertSame(2, $this->pedidos('/api/cpe/generar'));
    }

    public function test_acepta_el_xml_firmado_comprimido_en_zip(): void
    {
        $empresa = $this->conPse();
        $zip = (new ZipFly)->compress('doc.xml', self::XML_FIRMADO);
        $this->simularQpse(['success' => true, 'external_id' => 'doc-2', 'xml' => base64_encode($zip)]);

        $this->assertSame(self::XML_FIRMADO, app(FirmadorPse::class)->firmar($empresa, "{$empresa->ruc}-01-F001-1", '<Invoice/>'));
    }

    public function test_si_el_token_ya_no_vale_pide_otro_y_repite(): void
    {
        $empresa = $this->conPse();
        Http::fake([
            '*/api/auth/cpe/token' => Http::response(['access_token' => 'tok-cpe', 'expires_in' => 600]),
            '*/api/cpe/generar' => Http::sequence()
                ->push(['message' => 'Empresa no autenticado'], 401)
                ->push(['success' => true, 'external_id' => 'doc-3', 'xml' => base64_encode(self::XML_FIRMADO)]),
        ]);

        $this->assertSame(self::XML_FIRMADO, app(FirmadorPse::class)->firmar($empresa, "{$empresa->ruc}-03-B001-8", '<Invoice/>'));
        $this->assertSame(2, $this->pedidos('/api/auth/cpe/token'));
    }

    public function test_el_entorno_del_pse_debe_acompanar_al_de_sunat(): void
    {
        // SUNAT producción con el PSE todavía en pruebas: no firma (saldría con el certificado de pruebas)
        $empresa = $this->conPse(['entorno_sunat' => 'produccion']);
        $this->simularQpse();

        try {
            app(FirmadorPse::class)->firmar($empresa, "{$empresa->ruc}-03-B001-9", '<Invoice/>');
            $this->fail('Debió rechazar la firma.');
        } catch (ErrorPse $e) {
            $this->assertStringContainsString('Pásala a producción en el PSE', $e->getMessage());
            $this->assertFalse($e->reintentable);
        }
        $this->assertSame(0, $this->pedidos('/api/cpe/generar'));

        // ya en producción en el PSE: firma contra el servidor de producción
        $empresa->update(['pse_entorno' => 'produccion']);
        app(FirmadorPse::class)->firmar($empresa->fresh(), "{$empresa->ruc}-03-B001-9", '<Invoice/>');
        Http::assertSent(fn (PedidoHttp $p) => str_starts_with($p->url(), 'https://cpe.qpse.pe/api/cpe/generar'));
    }

    public function test_si_el_pse_no_firma_el_comprobante_queda_pendiente_y_nada_va_a_sunat(): void
    {
        $empresa = $this->conPse();
        $this->simularQpse(['success' => false, 'message' => 'LLego al límite de firmas disponibles, por favor realice una recarga.'], 500);

        $respuesta = (new EnviadorSunat)->enviar($empresa, $this->boleta());

        $this->assertFalse($respuesta->aceptado);
        $this->assertSame('PSE', $respuesta->codigo);
        $this->assertTrue($respuesta->errorComunicacion);
        $this->assertStringContainsString('límite de firmas', $respuesta->mensaje);
        // solo se habló con el PSE: ningún pedido salió hacia SUNAT
        Http::assertSentCount(2);
        $this->assertSame(0, PseFirma::where('empresa_id', $empresa->id)->count());
    }

    public function test_el_superadmin_registra_la_empresa_en_el_pse_y_cambia_el_modo(): void
    {
        $this->admin->forceFill(['es_superadmin' => true])->save();
        $this->simularQpse();
        $base = "/admin/empresas/{$this->empresa->id}";

        // sin registrar no se puede pasar a PSE
        $this->actingAs($this->admin)->post("{$base}/firma", ['modo' => 'pse'])->assertSessionHas('error');

        $this->actingAs($this->admin)->post("{$base}/pse/registrar")->assertSessionHas('success');
        $empresa = $this->empresa->fresh();
        $this->assertSame(['qpse', 'USR9', 'CLAVE9', 'ext-9', 'demo'], [$empresa->pse_proveedor, $empresa->pse_usuario, $empresa->pse_clave, $empresa->pse_external_id, $empresa->pse_entorno]);
        $this->assertSame('propio', $empresa->firma_modo, 'registrar no cambia con qué firma');
        // la clave del PSE queda cifrada en la base
        $this->assertNotSame('CLAVE9', DB::table('empresas')->where('id', $empresa->id)->value('pse_clave'));
        Http::assertSent(fn (PedidoHttp $p) => str_contains($p->url(), '/api/empresa/crear') && $p['ruc'] === $empresa->ruc && $p->hasHeader('Authorization', 'Bearer token-de-la-cuenta-1234'));

        $this->actingAs($this->admin)->post("{$base}/firma", ['modo' => 'pse'])->assertSessionHas('success');
        $this->assertTrue($this->empresa->fresh()->firmaConPse());
        $this->assertSame(1, Auditoria::where('accion', 'plataforma.pse_modo')->where('entidad_id', $empresa->id)->count());

        // la ficha y la pantalla Firma PSE lo muestran
        $this->actingAs($this->admin)->get($base)->assertInertia(fn ($p) => $p->where('empresa.firma.modo', 'pse')->where('empresa.firma.registrada', true)->where('empresa.firma.alta.ruc', '20600337832'));
        $this->actingAs($this->admin)->get('/admin/firma-pse')->assertInertia(fn ($p) => $p->component('Admin/FirmaPse')->has('empresas', 1)->where('proveedores.0.configurado', true));

        // volver al certificado propio con la facturación activa y sin certificado: no se permite
        $this->empresa->update(['facturacion_electronica' => true]);
        $this->actingAs($this->admin)->post("{$base}/firma", ['modo' => 'propio'])->assertSessionHas('error');
        $this->assertTrue($this->empresa->fresh()->firmaConPse());
    }

    public function test_pasar_a_produccion_en_el_pse(): void
    {
        $this->admin->forceFill(['es_superadmin' => true])->save();
        $this->conPse(['firma_modo' => 'propio']);
        Http::fake([
            '*/api/empresa/produccion' => Http::response(['success' => true]),
            '*/api/empresas' => Http::sequence()
                ->push(['success' => true, 'data' => [['external_id' => 'ext-1', 'ruc' => $this->empresa->ruc, 'environment' => 'demo', 'username' => 'USR1', 'password' => 'CLAVE1']]])
                ->push(['success' => true, 'data' => [['external_id' => 'ext-1', 'ruc' => $this->empresa->ruc, 'environment' => 'production', 'username' => 'USR1', 'password' => 'CLAVE-PROD']]]),
        ]);

        $this->actingAs($this->admin)->post("/admin/empresas/{$this->empresa->id}/pse/produccion")->assertSessionHas('success');

        $empresa = $this->empresa->fresh();
        $this->assertSame(['produccion', 'CLAVE-PROD'], [$empresa->pse_entorno, $empresa->pse_clave]);
        Http::assertSent(fn (PedidoHttp $p) => str_contains($p->url(), '/api/empresa/produccion') && $p['external_id'] === 'ext-1' && $p['plan_type'] === '01');

        // en SUNAT Beta con el PSE ya en producción no se puede elegir PSE
        $this->actingAs($this->admin)->post("/admin/empresas/{$this->empresa->id}/firma", ['modo' => 'pse'])->assertSessionHas('error');
    }

    public function test_el_token_de_la_cuenta_se_guarda_cifrado_y_solo_si_funciona(): void
    {
        $this->admin->forceFill(['es_superadmin' => true])->save();
        config(['services.qpse.token' => null]);

        Http::fake(['*/api/empresas' => Http::sequence()
            ->push(['message' => 'Unauthenticated.'], 401)
            ->push(['success' => true, 'data' => []])]);
        $this->actingAs($this->admin)->put('/admin/firma-pse/qpse/token', ['token' => 'token-malo-0000'])->assertSessionHas('error');
        $this->assertNull(PlataformaAjuste::valor('pse_qpse'));

        $this->actingAs($this->admin)->put('/admin/firma-pse/qpse/token', ['token' => 'token-bueno-9876'])->assertSessionHas('success');
        $guardado = PlataformaAjuste::valor('pse_qpse');
        $this->assertSame('9876', $guardado['final']);
        $this->assertStringNotContainsString('token-bueno', json_encode($guardado));
        Http::assertSent(fn (PedidoHttp $p) => $p->hasHeader('Authorization', 'Bearer token-bueno-9876'));

        PlataformaAjuste::borrar('pse_qpse');
    }

    public function test_solo_el_superadmin_configura_la_firma(): void
    {
        $this->actingAs($this->admin)->get('/admin/firma-pse')->assertForbidden();
        $this->actingAs($this->admin)->post("/admin/empresas/{$this->empresa->id}/firma", ['modo' => 'pse'])->assertForbidden();
        $this->assertFalse($this->empresa->fresh()->firmaConPse());
    }

    public function test_con_pse_la_empresa_activa_la_facturacion_sin_certificado(): void
    {
        SerieCorrelativo::create(['empresa_id' => $this->empresa->id, 'sucursal_id' => $this->sucursal->id, 'tipo_comprobante_codigo' => '03', 'serie' => 'B001', 'correlativo_actual' => 0]);
        $this->empresa->update(['usuario_sol' => 'MODDATOS', 'clave_sol' => 'moddatos', 'entorno_sunat' => 'beta']);

        // con certificado propio (y sin tenerlo) no puede
        $this->actingAs($this->admin)->post('/empresa/facturacion')->assertSessionHas('error');

        $this->conPse();
        $this->admin->unsetRelation('empresa');
        $this->actingAs($this->admin)->get('/empresa/facturacion-electronica')
            ->assertInertia(fn ($p) => $p->where('empresa.firma_pse', true)->where('requisitosFacturacion.pse', true)->missing('requisitosFacturacion.certificado'));
        $this->actingAs($this->admin)->post('/empresa/facturacion')->assertSessionHas('success');
        $this->assertTrue((bool) $this->empresa->fresh()->facturacion_electronica);
    }
}
