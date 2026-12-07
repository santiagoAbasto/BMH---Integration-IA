<?php

declare(strict_types=1);

namespace Tests\Feature\Bmh;

use App\Models\Admin;
use App\Support\Georef;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Provincias y localidades desde la copia local de georef. Antes /pedidos (admin), el checkout, el registro y
 * los clientes las pedían a apis.datos.gob.ar en cada página y daban 500 cuando esa API se caía (521).
 */
final class GeorefLocalTest extends TestCase
{
    public function test_las_provincias_tienen_los_ids_de_georef_ordenadas_por_nombre(): void
    {
        $provincias = Georef::provincias();

        $this->assertCount(24, $provincias);
        $this->assertSame(['id' => '06', 'nombre' => 'Buenos Aires'], $provincias[0]);
        $this->assertSame('Ciudad Autónoma de Buenos Aires', Georef::nombreProvincia('02'));
        $this->assertSame('Tucumán', end($provincias)['nombre']);
        $this->assertSame('', Georef::nombreProvincia('Buenos Aires'));
    }

    public function test_las_localidades_son_las_de_la_provincia_y_conservan_la_que_ya_tenia_el_cliente(): void
    {
        $caba = array_column(Georef::localidades('02'), 'nombre');
        $this->assertContains('Palermo', $caba);
        $this->assertNotContains('Rosario', $caba);
        $this->assertContains('Rosario', array_column(Georef::localidades('82'), 'nombre'));
        $this->assertSame([], Georef::localidades('99'));

        // Un valor viejo que no está en la lista va primero, para que el formulario no lo cambie solo.
        $this->assertSame(['nombre' => '10ma Sección'], Georef::localidades('06', '10ma Sección')[0]);
        $this->assertSame(Georef::localidades('06'), Georef::localidades('06', 'La Plata'));
    }

    public function test_los_selects_piden_las_localidades_al_sitio_con_la_forma_de_la_api(): void
    {
        $this->getJson('/georef/localidades?provincia=02')
            ->assertOk()
            ->assertJsonFragment(['nombre' => 'Palermo'])
            ->assertHeader('Cache-Control', 'max-age=86400, public');

        $this->getJson('/georef/localidades?provincia=x')->assertOk()->assertExactJson(['localidades' => []]);
    }

    public function test_ningun_lado_depende_de_la_api_del_estado(): void
    {
        $archivos = array_merge(
            glob(app_path('Http/Controllers/*.php')),
            glob(resource_path('views/{backend,frontend}/*.blade.php'), GLOB_BRACE),
        );

        foreach ($archivos as $archivo) {
            // Una URL de la API (en PHP o en el JS de las vistas); los comentarios que la nombran no cuentan.
            $this->assertStringNotContainsString('https://apis.datos.gob.ar', (string) file_get_contents($archivo), basename($archivo));
        }
    }

    public function test_pedidos_del_panel_abre_sin_la_api(): void
    {
        config([
            'database.default' => 'sqlite_memoria',
            'database.connections.sqlite_memoria' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        DB::purge('sqlite_memoria');
        Schema::create('imagenes', function (Blueprint $t) {
            $t->id();
            $t->string('sector');
            $t->string('tipo')->nullable();
            $t->string('path')->nullable();
            $t->integer('producto_id')->nullable();
        });
        Schema::create('pedidos', function (Blueprint $t) {
            $t->id();
            $t->string('nombre')->nullable();
            $t->string('fecha')->nullable();
            $t->string('estado')->nullable();
            $t->string('estado_orden')->nullable();
            $t->string('total_pedido')->nullable();
            $t->string('provincia')->nullable();
            $t->timestamps();
        });
        DB::table('pedidos')->insert(['nombre' => 'Cliente de prueba', 'fecha' => '07/12/2026', 'estado' => 'Esperando pago', 'estado_orden' => 'Pendiente', 'total_pedido' => '1000', 'provincia' => '02', 'created_at' => now()]);

        $admin = new Admin(['name' => 'Tester', 'rol' => 'administrador']);
        $admin->id = 1;

        $this->actingAs($admin, 'admin')->get('/pedidos')->assertOk()->assertSee('Cliente de prueba');
    }
}
