<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\BuscadorController;
use App\Http\Controllers\CatalogoController;
use App\Http\Controllers\BibliotecaImagenesController;
use App\Http\Controllers\DescargaImagenesCategoriaController;
use App\Http\Controllers\ExcelProductosController;
use App\Http\Controllers\HomeSliderController;
use App\Http\Controllers\ImagenPorDefectoController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ImagenController;
use App\Http\Controllers\NosotrosController;
use App\Http\Controllers\CategoriaController;
use App\Http\Controllers\ProductoController;
use App\Http\Controllers\ContactoController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\MetadatosController;
use App\Http\Controllers\CodigoPostalController;
use App\Http\Controllers\ZonaPostalController;
use App\Http\Controllers\Auth\UserAuthController;
use App\Http\Controllers\Auth\AdminAuthController;
use App\Http\Controllers\CarritoController;
use App\Http\Controllers\NewsletterController;
use App\Http\Controllers\PedidoController;
use App\Http\Controllers\ImpuestoController;
use App\Http\Controllers\AnuncioController;
use App\Http\Controllers\CaracteristicaController;
use App\Http\Controllers\AparienciaController;
use App\Http\Controllers\DimensionController;
use App\Http\Controllers\DescargaController;
use App\Http\Controllers\NovedadController;
use App\Http\Controllers\MailController;
use App\Http\Controllers\MedidaController;
use App\Http\Controllers\RepuestosController;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

// Route::get('/', function () {
//     return view('welcome');
// });

// Cerrar la sesión de un cliente (menú de la cuenta en el header). Las rutas viejas de Breeze (login,
// recuperar/restablecer contraseña, verificación, perfil) se sacaron: el ingreso es por user.login y los
// clientes los da de alta BMH.
Route::post('logout', [\App\Http\Controllers\Auth\AuthenticatedSessionController::class, 'destroy'])
    ->middleware('auth')->name('logout');

// Rutas para usuarios
Route::prefix('user')->name('user.')->group(function () {
    // Anti-bots: rate limit por IP y por cuenta + honeypot y token de tiempo (ver EnsureHumanFormSubmission).
    Route::post('/login', [UserAuthController::class, 'login'])
        ->middleware(['throttle:login-clientes', 'human-form:username'])
        ->name('login'); // las rutas de esto se definen en el ajax
});

// Rutas para administradores
Route::get('/login/admin', [AdminAuthController::class, 'create'])->name('admin');
Route::prefix('admin')->name('admin.')->group(function () {
    Route::post('/login', [AdminAuthController::class, 'login'])
        ->middleware(['throttle:login-admin', 'human-form:username'])
        ->name('login');
    Route::post('/logout', [AdminAuthController::class, 'destroy'])->name('logout');
});

// Route::middleware(['auth:admin', 'admin'])->group(function () {
//     // Rutas de administrador
// });

Route::controller(HomeController::class)->group(function () {
    Route::get('/', 'home')->name('home');
    
    Route::middleware('admin')->group(function(){
        Route::put('dashboard/logo-update', 'updateLogo')->name('logo.update');
        Route::put('dashboard/slider-update', 'updateSlider')->name('slider.update');
        Route::put('dashboard/slider-texto', 'slider_texto')->name('slider.texto');
    });

    
});

// Catálogo con filtros: por categoría (/productos) y desde el buscador del
// header (/buscar) es la misma pantalla.
Route::get('productos', [CatalogoController::class, 'index'])->name('productos');
Route::get('buscar', [CatalogoController::class, 'index'])->name('search');
// Ofertas (zona pública): el catálogo con sus filtros, sólo con los productos en oferta.
Route::get('ofertas', [CatalogoController::class, 'index'])->name('ofertas');

// Sugerencias del buscador del header mientras se escribe.
Route::get('buscar/sugerencias', [BuscadorController::class, 'sugerencias'])
    ->middleware('throttle:buscador')
    ->name('search.sugerencias');

Route::controller(NosotrosController::class)->group(function () {
    Route::get('nosotros', 'index')->name('nosotros');
    Route::put('dashboard/nosotros', 'update')->middleware('admin')->name('nosotros.update');
});

Route::controller(CategoriaController::class)->group(function () {
    
    Route::get('categorias', 'index')->name('categorias');
    Route::get('/categoria/{id}/atributos', 'getAtributos')->name('categoria.atributos');

    Route::middleware('admin')->group(function(){
        Route::get('dashboard/categorias', 'dash_categorias')->name('dashboard.categorias');
        Route::get('dashboard/categoria/crear', 'create')->name('categoria.create');
        Route::post('dashboard/categoria/store', 'store')->name('categoria.store');
        Route::put('dashboard/categorias/update', 'update')->name('categoria.update');
        Route::delete('dashboard/subcat/delete', 'subcategoria_delete')->name('subcategoria.delete');
        Route::delete('dashboard/categorias', 'delete')->name('categoria.delete');
        Route::post('dashboard/categoria-destacada', 'actualizarDestacado')->name('categoria.destacada');
        Route::get('dashboard/categoria/{id}', 'show')->name('categoria.show');
        Route::post('dashboard/categoria/actualizar-porcentaje', 'actualizarPorcentaje')->name('categoria.actualizarPorcentaje');
        // Emparejar los bordes de las fotos (y volver a la original): de una categoría o de todas.
        Route::post('dashboard/categorias/bordes', 'bordesDeTodas')->name('categoria.bordes.todas');
        Route::post('dashboard/categorias/{categoria}/bordes', 'bordes')->whereNumber('categoria')->name('categoria.bordes');
    });

});

Route::controller(MedidaController::class)->group(function () {
    
    Route::middleware('admin')->group(function(){
        Route::post('dashboard/medida/store', 'store')->name('medida.store');
        Route::put('dashboard/medidas/update', 'update')->name('medida.update');
        Route::delete('dashboard/medidas', 'delete')->name('medida.delete');
    });

});

Route::controller(RepuestosController::class)->group(function () {
    
    Route::middleware('admin')->group(function(){
        Route::post('dashboard/repuesto/store', 'store')->name('repuesto.store');
        Route::put('dashboard/repuesto/update', 'update')->name('repuesto.update');
        Route::delete('dashboard/repuesto', 'delete')->name('repuesto.delete');
    });

});

Route::controller(ProductoController::class)->group(function () {
    
    Route::get('productos/imagen-predeterminada.svg', 'imagen_predeterminada')->name('producto.placeholder');
Route::get('filtro-rodamiento', 'filtroRodamiento')->name('filtroRodamientos');
    Route::get('productos-filtrar', 'filtrar_productos')->name('productos.filtrar');
    Route::get('producto', 'producto')->name('producto');
    Route::get('load', 'load')->name('productos.load');
    Route::get('searchZona', 'searchZona')->name('search.zona');

    Route::middleware('cliente')->group(function(){
        Route::get('productos-zona-clientes', 'productos_clientes')->name('productos.clientes');
        Route::get('productos-zona-filter', 'productos_clientes_filter')->name('productos.clientes.filter');
        Route::get('productos-zona-home', 'productos_clientes')->name('productos.home');
        Route::post('productos-clientes-buscar', 'productos_clientes_buscar')->name('productos.clientes.buscar');
        Route::get('lista-de-precios', 'lista_de_precios')->name('lista');
        Route::get('lista-de-precios/completa', \App\Http\Controllers\ListaPreciosCompletaController::class)->name('lista.completa');
        Route::get('productos-carrito-vista', 'productos_vista')->name('productos.carrito.vista');

    });

    Route::middleware('admin')->group(function(){
        Route::post('dashboard/producto-destacado', 'actualizarDestacado')->name('producto.destacada');
        Route::post('dashboard/producto-oferta', 'actualizarOferta')->name('producto.oferta');
        Route::get('dashboard/productos', 'dash_productos')->name('dashboard.productos');
        // dashboard/productos/exportar-excel: ver ExcelProductosController, más abajo.
        Route::get('dashboard/productos/imagenes-zip', DescargaImagenesCategoriaController::class)->name('dashboard.productos.imagenes');
        Route::get('dashboard/productos/crear', 'create')->name('producto.create');
        Route::post('dashboard/producto/store', 'store')->name('producto.store');
        Route::get('dashboard/productos/editar', 'edit')->name('producto.edit');
        Route::put('dashboard/productos/actualizar', 'update')->name('producto.update');
        Route::delete('dashboard/producto/delete', 'delete')->name('producto.delete');
        Route::put('dashboard/producto-imagen-update', 'imagen_update')->name('producto.imagen.update');
        Route::put('dashboard/producto-portada-update', 'portada_update')->name('producto.portada');
        Route::delete('dashboard/producto-portada', 'portada_delete')->name('producto.portada.delete');
        Route::post('dashboard/buscar-producto', 'dash_buscar_producto')->name('dashboard.buscar.producto');
        Route::get('dashboard/productos/buscar-partes', 'buscarPartes')->name('producto.buscar.partes');
        Route::post('dashboard/buscar-producto-oferta', 'dash_buscar_producto_oferta')->name('dashboard.buscar.producto.oferta');
        Route::post('dashboard/oferta/store', 'oferta_store')->name('oferta.store');
        Route::post('actualizar-clientes', 'actualizar_clientes')->name('actualizar.clientes');
        Route::post('actualizar-categoriasExcel', 'actualizar_categoriasExcel')->name('actualizar.categoriasExcel');
        Route::post('/producto/actualizar-porcentaje', 'actualizarPorcentaje')->name('producto.actualizarPorcentaje');


    });
});

// Biblioteca de imágenes (subida masiva con códigos) y Excel de productos (precio e imágenes).
Route::middleware('admin')->group(function () {
    Route::get('dashboard/imagenes', [BibliotecaImagenesController::class, 'index'])->name('dashboard.imagenes');
    Route::post('dashboard/imagenes', [BibliotecaImagenesController::class, 'store'])->name('dashboard.imagenes.store');
    Route::patch('dashboard/imagenes/{imagen}', [BibliotecaImagenesController::class, 'update'])->name('dashboard.imagenes.update');
    Route::delete('dashboard/imagenes/{imagen}', [BibliotecaImagenesController::class, 'destroy'])->name('dashboard.imagenes.destroy');
    // Emparejar bordes de las fotos de productos (o volver a las originales): de un producto, o todas de a tandas.
    Route::post('dashboard/imagenes/bordes', [\App\Http\Controllers\BordesFotosController::class, 'lote'])->name('dashboard.imagenes.bordes');
    Route::put('dashboard/imagenes/bordes/margen', [\App\Http\Controllers\BordesFotosController::class, 'ajustes'])->name('dashboard.imagenes.bordes.margen');
    Route::post('dashboard/productos/{producto}/bordes', [\App\Http\Controllers\BordesFotosController::class, 'producto'])->whereNumber('producto')->name('producto.bordes');

    Route::get('dashboard/productos/exportar-excel', [ExcelProductosController::class, 'exportar'])->name('dashboard.productos.exportar');
    Route::get('dashboard/productos/importar-excel', [ExcelProductosController::class, 'importar'])->name('dashboard.productos.excel.importar');
    Route::post('dashboard/productos/importar-excel', [ExcelProductosController::class, 'previsualizar'])->name('dashboard.productos.excel.previsualizar');
    Route::get('dashboard/productos/importar-excel/{token}', [ExcelProductosController::class, 'preview'])->name('dashboard.productos.excel.preview');
    Route::post('dashboard/productos/importar-excel/{token}/confirmar', [ExcelProductosController::class, 'confirmar'])->name('dashboard.productos.excel.confirmar');

    // Actualizar desde Excel → Precios: aplica y vuelve al listado con el reporte.
    Route::post('actualizar-precios', [\App\Http\Controllers\ActualizacionPreciosController::class, 'store'])->name('actualizar.precios');
    Route::get('dashboard/productos/actualizar-precios/{token}/no-actualizados', [\App\Http\Controllers\ActualizacionPreciosController::class, 'noActualizados'])->name('actualizar.precios.no-actualizados');
});

Route::controller(DimensionController::class)->middleware('admin')->group(function () {
    Route::delete('dashboard/dimension-delete', 'delete')->name('dimension.delete');
});

Route::controller(DescargaController::class)->group(function () {
    Route::get('descargas', 'index')->name('descargas');
    Route::get('datos-kc', 'datos_kc')->name('datos.kc');
    // Página pública sin login (la usa quien carga los datos KC): sólo planillas, anti-bots y límite de envíos.
    Route::post('datos-kc-update', 'datos_kc_update')->middleware(['throttle:datos-kc', 'human-form'])->name('datos.update');
    Route::middleware('admin')->group(function(){
        Route::get('dashboard/descargas', 'dash_descargas')->name('dashboard.descargas');
        Route::get('dashboard/lista-de-precios', 'dash_lista')->name('dashboard.lista');
        Route::post('dashboard/descarga-store', 'store')->name('descarga.store');
        Route::put('dashboard/descarga-update', 'update')->name('descarga.update');
        Route::delete('dashboard/descarga-delete', 'delete')->name('descarga.delete');
    });
});


Route::controller(CaracteristicaController::class)->group(function () {

    Route::middleware('admin')->group(function(){
        Route::get('dashboard/caracteristica', 'dash_caracteristicas')->name('dashboard.caracteristicas');
        Route::post('dashboard/caracteristicas-store', 'store')->name('caracteristicas.store');
        Route::put('dashboard/caracteristicas-update', 'update')->name('caracteristicas.update');
        Route::delete('dashboard/caracteristicas-delete', 'delete')->name('caracteristicas.delete');
        // Pedidos chicos de los selectores (Categorías y Productos) y de la pantalla de Características.
        Route::get('dashboard/caracteristicas/buscar', 'buscar')->name('caracteristicas.buscar');
        Route::get('dashboard/caracteristicas/sin-uso', 'sinUso')->name('caracteristicas.sin-uso');
        Route::get('dashboard/caracteristicas/origenes', 'origenes')->name('caracteristicas.origenes');
        Route::get('dashboard/caracteristicas/de-producto/{producto}', 'deProducto')->whereNumber('producto')->name('caracteristicas.de-producto');
        Route::get('dashboard/caracteristicas/{caracteristica}/vista-formato', 'vistaFormato')->whereNumber('caracteristica')->name('caracteristicas.vista-formato');
        Route::get('dashboard/caracteristicas/{caracteristica}/vista-fusion', 'vistaFusion')->whereNumber('caracteristica')->name('caracteristicas.vista-fusion');
        Route::post('dashboard/caracteristicas/{caracteristica}/fusionar', 'fusionar')->whereNumber('caracteristica')->name('caracteristicas.fusionar');
    });
});

// Extras: favicon, logos y colores del header y el footer.
Route::controller(AparienciaController::class)->middleware('admin')->group(function () {
    Route::get('dashboard/extras/favicon', 'favicon')->name('dashboard.extras.favicon');
    Route::put('dashboard/extras/favicon', 'updateFavicon')->name('extras.favicon.update');
    Route::get('dashboard/extras/barra-superior', 'barraSuperior')->name('dashboard.extras.barra-superior');
    Route::put('dashboard/extras/barra-superior', 'updateBarraSuperior')->name('extras.barra-superior.update');
    Route::get('dashboard/extras/header', 'header')->name('dashboard.extras.header');
    Route::put('dashboard/extras/header', 'updateHeader')->name('extras.header.update');
    Route::get('dashboard/extras/footer', 'footer')->name('dashboard.extras.footer');
    Route::put('dashboard/extras/footer', 'updateFooter')->name('extras.footer.update');
    // Lo que muestran los editores de Header y Footer: el header y el footer reales del sitio, en un iframe.
    Route::get('dashboard/extras/vista-previa/{pieza}', 'vistaPrevia')->whereIn('pieza', ['header', 'footer'])->name('extras.vista-previa');
});

// Extras: imagen que muestran los productos sin portada.
Route::controller(ImagenPorDefectoController::class)->middleware('admin')->group(function () {
    Route::get('dashboard/extras/imagen-por-defecto', 'edit')->name('dashboard.extras.imagen-por-defecto');
    Route::put('dashboard/extras/imagen-por-defecto', 'update')->name('extras.imagen-por-defecto.update');
    Route::delete('dashboard/extras/imagen-por-defecto', 'destroy')->name('extras.imagen-por-defecto.destroy');
});

Route::controller(NovedadController::class)->group(function () {
    Route::get('novedades', 'index')->name('novedades');
    Route::get('novedad', 'novedad')->name('novedad');
    Route::middleware('admin')->group(function(){
        Route::get('dashboard/novedades', 'dash_novedades')->name('dashboard.novedades');
        Route::get('dashboard/novedades/crear', 'create')->name('novedad.crear');
        Route::get('dashboard/novedades/editar', 'edit')->name('novedad.editar');
        Route::post('dashboard/novedad-store', 'store')->name('novedad.store');
        Route::put('dashboard/novedad-update', 'update')->name('novedad.update');
        Route::delete('dashboard/novedad-delete', 'delete')->name('novedad.delete');
        Route::post('dashboard/novedad-destacada', 'actualizarDestacada')->name('novedad.destacada');
    });
});


Route::controller(ContactoController::class)->group(function () {
    Route::get('contacto', 'index')->name('contacto');
    
    
    Route::put('contacto/update', 'update')->middleware('admin')->name('contacto.update');
    // Sin reCAPTCHA: rate limit por IP y por email + honeypot y token de tiempo (EnsureHumanFormSubmission).
    Route::post('contacto/enviar', 'mailContacto')->middleware(['throttle:contacto', 'human-form'])->name('enviar.mail');
});

Route::controller(PedidoController::class)->middleware('admin')->group(function () {
    Route::get('pedidos', 'ventas')->name('ventas');
        Route::get('pedido-datos', 'pedido_datos')->name('pedido.datos');
        Route::get('pedido-pdf', 'pedido_pdf')->name('pedido.pdf');
    Route::post('dashboard/buscar-pedido', 'dash_buscar_pedido')->name('dashboard.buscar.pedido');
    Route::post('dashboard/modificar-estado', 'update_estado')->name('update.estado');
    Route::post('dashboard/modificar-estado-orden', 'update_estado_orden')->name('update.estado.orden');
    Route::delete('pedido-delete', 'delete')->name('pedido.delete');
    Route::get('datos-transferencia', 'postcompra_transferencia')->name('postcompra.transferencia');
    Route::get('pedido-realizado', 'postcompra_general')->name('postcompra.general');
    Route::put('descuento-update', 'descuento_update')->name('descuento.update');
});

Route::controller(CarritoController::class)->group(function () {

    Route::get('carrito-publico', 'carrito_publico')->name('carrito.publico');
    Route::post('carrito/add', 'agregar_carrito')->name('carrito.agregar');
    Route::post('carrito/sumar', 'carrito_sumar')->name('carrito.sumar');
    Route::post('carrito/quitar', 'carrito_quitar')->name('carrito.quitar');
    Route::post('carrito/remover', 'carrito_remover')->name('carrito.remover');
    Route::post('carrito/actualizar-pedido', 'actualizar_pedido')->name('carrito.actualizar');



    Route::get('pedido', 'pedido')->name('pedido');
    Route::get('carrito/actualizar-total-pedido', 'actualizar_total_pedido')->name('actualizar.total.pedido');
    Route::get('compra-efectuada', 'registrar_pedido')->name('registrar.pedido');
    Route::post('realizar-pedido', 'realizar_pedido')->name('realizar.pedido');


    Route::middleware('cliente')->group(function(){
        Route::get('/carrito', 'carrito')->name('carrito');
        Route::get('/actualizar-subtotal', 'actualizar_subtotal')->name('actualizar.subtotal');
        
        Route::get('tipo-pago', 'tipo_envio')->name('tipo.envio');
        Route::post('repetir-pedido', 'repetir_pedido')->name('repetir.pedido');
        Route::post('repetir-pedido', 'repetir_pedido')->name('repetir.pedido');
      



    });
    
    // Route::post('carrito-desplegado/sumar', 'carrito_desplegado_sumar')->name('carrito.desplegado.sumar');
    // Route::post('carrito-desplegado/quitar', 'carrito_desplegado_quitar')->name('carrito.desplegado.quitar');
    // Route::post('carrito-desplegado/remover', 'carrito_desplegado_remover')->name('carrito.desplegado.remover');
    // Route::post('carrito/calcular', 'calcular_envio')->name('carrito.calcular');

    // Route::post('credito', 'generar_credito')->name('generar.credito');
    // Route::post('debito', 'generar_debito')->name('generar.debito');
    // Route::post('realizar-pedido', 'realizar_pedido')->name('realizar.pedido');
    
    // Route::get('checkeo-stock', 'checkear_stock')->name('checkear.stock');

    Route::middleware('admin')->group(function(){
        Route::get('dashboard/carrito/informacion', 'informacion')->name('dashboard.informacion');
        Route::put('dashboard/carrito/informacion/update', 'carrito_info_update')->name('carrito.informacion.update');
        Route::post('dashboard/carrito/bonifaciones', 'carrito_bonificaciones')->name('carrito.bonificaciones');

    });
});

Route::controller(MailController::class)->middleware('admin')->group(function () {
    
    Route::get('dashboard/mails', 'index')->name('dashboard.mails');
    Route::put('dashboard/mails-update', 'update')->name('mails.update');
    // Route::delete('newsletter/delete', 'delete')->name('newsletter.delete');
    // Route::get('newsletter/enviar', 'enviar')->name('newsletter.enviar');

    
});

Route::controller(NewsletterController::class)->group(function () {
    // Hoy no hay formulario de newsletter en el sitio: si vuelve, tiene que llevar <x-anti-bots />.
    Route::post('newsletter/crear', 'crear')->middleware(['throttle:newsletter', 'human-form:mail'])->name('newsletter.crear');
    
    Route::middleware('admin')->group(function(){
        Route::get('dashboard/newsletter', 'newsletter')->name('newsletter');
        Route::delete('newsletter/delete', 'delete')->name('newsletter.delete');
        Route::get('newsletter/enviar', 'enviar')->name('newsletter.enviar');
    });
    
});

Route::controller(CodigoPostalController::class)->group(function () {
    Route::get('dashboard/codigos-postales', 'codigos_postales')->middleware('admin')->name('dashboard.cp');
    Route::post('buscar-cp', 'buscar')->name('buscar.cp');
    Route::put('cp-update', 'update')->middleware('admin')->name('cp.update');
});

Route::controller(ZonaPostalController::class)->middleware('admin')->group(function () {
    Route::get('zonas-postales', 'zonas')->name('zonas.postales');
    Route::post('zonas-postales/store', 'store')->name('zona.store');
    Route::put('zonas-postales/update', 'update')->name('zona.update');
    Route::delete('zonas-postales/delete', 'delete')->name('zona.delete');
});

Route::controller(ImpuestoController::class)->middleware('admin')->group(function (){
    Route::get('impuestos', 'impuestos')->name('dashboard.impuestos');
    Route::put('impuesto-update', 'update')->name('impuesto.update');
});

Route::controller(AnuncioController::class)->middleware('admin')->group(function (){
    Route::get('anuncio', 'index')->name('dashboard.anuncio');
    Route::put('anuncio/update', 'update')->name('anuncio.update');
    Route::post('anuncio/mostrar', 'mostrar')->name('anuncio.mostrar');
});

// Registro público de clientes y alta de usuarios desde el panel: el anti-bots sólo se aplica sin sesión del panel.
Route::post('dashboard/crear-usuario', [RegisteredUserController::class, 'store'])
                ->middleware(['throttle:registro', 'human-form:username,excepto-admin'])
                ->name('crear.usuario');

// Localidades de una provincia para los selects, desde la copia local de georef (no depende de la API del Estado).
Route::get('georef/localidades', [\App\Http\Controllers\GeorefController::class, 'localidades'])->name('georef.localidades');

Route::controller(UserController::class)->group(function () {
    Route::get('registro', 'form_registro')->name('form-registro');

    Route::middleware('cliente')->group(function(){
        Route::get('mis-datos', 'cliente_datos')->name('cliente.datos');
        Route::post('mis-datos-reventa', 'reventaCliente')->name('reventa.user');
        Route::post('mis-datos-margenes', 'margenesReventa')->name('reventa.margenes');
        Route::post('mis-datos-cliente', 'updateDate')->name('clienteD.update');
        Route::get('historial', 'cliente_historial')->name('cliente.historial');
        Route::get('cliente-pedido', 'vendedor_pedido_datos')->name('cliente.pedido');
    });

    // Route::middleware('vendedor')->group(function(){
    //     Route::get('clientes', 'vendedor_clientes')->name('vendedor.clientes');
    //     Route::put('clientes-asociar', 'vendedor_clientes_asociar')->name('vendedor.clientes.asociar');
    //     Route::delete('clientes-desasociar', 'vendedor_clientes_desasociar')->name('vendedor.clientes.desasociar');
    //     Route::get('cliente', 'vendedor_cliente')->name('vendedor.cliente');
    //     Route::get('cliente-pedido', 'vendedor_pedido_datos')->name('vendedor.pedido.datos');
    // });
    
    
    Route::middleware('admin')->group(function(){
        Route::get('dashboard/nuevo-usuario', 'nuevoUsuario')->name('nuevo.usuario');
        Route::get('dashboard/usuarios', 'usuarios')->name('usuarios');
        Route::delete('eliminar-usuario', 'delete')->name('usuario.delete');
        Route::put('editar-usuario', 'update')->name('usuario.update');
        Route::get('dashboard/clientes', 'clientes')->name('dashboard.clientes');
        Route::get('dashboard/vendedores', 'vendedores')->name('dashboard.vendedores');
        Route::put('dashboard/clientes/update', 'cliente_update')->name('cliente.update');
        Route::post('dashboard/clientes/buscar', 'cliente_buscar')->name('cliente.buscar');
        Route::delete('dashboard/clientes/delete', 'cliente_delete')->name('cliente.delete');
        Route::post('dashboard/clientes/habilitar', 'cliente_habilitar')->name('cliente.habilitar');
        Route::put('dashboard/vendedores/update', 'vendedor_update')->name('vendedor.update');
        Route::delete('eliminar-vendedor', 'vendedor_delete')->name('vendedor.delete');

    });
});

// Admin → Metadatos SEO (como en Conelec).
Route::controller(MetadatosController::class)->middleware('admin')->group(function () {
    Route::get('dashboard/metadatos', 'index')->name('metadatos');
    Route::post('dashboard/metadatos/paginas/{pagina}', 'updatePagina')
        ->whereIn('pagina', array_keys(\App\Support\Seo\SeoPages::definitions()))->name('metadatos.pagina');
    Route::post('dashboard/metadatos/verificacion', 'updateVerificacion')->name('metadatos.verificacion');
    Route::post('dashboard/metadatos/imagen', 'updateImagen')->name('metadatos.imagen');
    Route::delete('dashboard/metadatos/imagen', 'destroyImagen')->name('metadatos.imagen.quitar');
});

// Lo que leen Google y Bing para recorrer el sitio (robots.txt es el archivo estático de public).
Route::get('sitemap.xml', [MetadatosController::class, 'sitemap'])->name('sitemap');

// Campana del panel: estado (JSON, la actualiza cada 45 s) y «revisar» un cliente nuevo.
Route::middleware('admin')->group(function () {
    Route::get('dashboard/notificaciones', \App\Http\Controllers\PanelNotificacionesController::class)->middleware('throttle:60,1')->name('panel.notificaciones');
    Route::get('dashboard/clientes/{cliente}/revisar', [\App\Http\Controllers\PanelNotificacionesController::class, 'revisarCliente'])->whereNumber('cliente')->name('panel.cliente.revisar');
});

// Home › Trabajamos con (logos de clientes y proveedores) y Home › Sección Nosotros.
Route::controller(\App\Http\Controllers\HomeSeccionesController::class)->middleware('admin')->prefix('dashboard/home')->name('dashboard.home.')->group(function () {
    Route::get('trabajamos-con', 'trabajamosCon')->name('trabajamos-con');
    Route::post('trabajamos-con', 'guardarMarca')->name('trabajamos-con.store');
    Route::put('trabajamos-con/{marca}', 'actualizarMarca')->name('trabajamos-con.update');
    Route::patch('trabajamos-con/{marca}/visible', 'visibilidadMarca')->name('trabajamos-con.visible');
    Route::delete('trabajamos-con/{marca}', 'borrarMarca')->name('trabajamos-con.destroy');
    Route::get('seccion-nosotros', 'seccionNosotros')->name('seccion-nosotros');
    Route::put('seccion-nosotros', 'actualizarSeccionNosotros')->name('seccion-nosotros.update');
});

Route::controller(DashboardController::class)->middleware(['admin'])->group(function () {
    Route::get('/adm', 'index');
    Route::get('/dashboard', 'index')->name('dashboard');

    Route::get('dashboard/logo', 'logo')->name('dashboard.logo');
    Route::get('dashboard/home-slider', 'home_slider')->name('dashboard.home-slider');

    Route::get('dashboard/ofertas', 'ofertas')->name('dashboard.ofertas');

    Route::get('dashboard/nosotros', 'nosotros')->name('dashboard.nosotros');
    
    // Contacto › Contenido (datos, mapa, redes y a quién llegan las consultas). Mensajes: ContactoMensajeController.
    Route::get('dashboard/contacto', 'contacto')->name('dashboard.contacto');
    

    Route::get('dashboard/medidas', 'medidas')->name('dashboard.medidas');
    Route::get('dashboard/repuestos', 'repuestos')->name('dashboard.repuestos');
    Route::get('dashboard/bonificaciones', 'bonificaciones')->name('dashboard.bonificaciones');

});

// Contacto › Mensajes: la bandeja de consultas de /contacto (como en Conelec).
Route::controller(\App\Http\Controllers\ContactoMensajeController::class)->middleware('admin')->group(function () {
    Route::get('dashboard/contacto/mensajes', 'index')->name('dashboard.contacto.mensajes');
    Route::delete('dashboard/contacto/mensajes', 'destroyMany')->name('contacto.mensajes.destroy-many');
    Route::patch('dashboard/contacto/mensajes/{mensaje}/leido', 'leido')->whereNumber('mensaje')->name('contacto.mensajes.leido');
    Route::delete('dashboard/contacto/mensajes/{mensaje}', 'destroy')->whereNumber('mensaje')->name('contacto.mensajes.destroy');
    Route::post('dashboard/contacto/mensajes/{mensaje}/respuestas', 'responder')->whereNumber('mensaje')->middleware('throttle:20,1')->name('contacto.mensajes.responder');
    Route::post('dashboard/contacto/mensajes/{mensaje}/respuestas/{respuesta}/reenviar', 'reenviar')->whereNumber(['mensaje', 'respuesta'])->middleware('throttle:20,1')->name('contacto.mensajes.reenviar');
});

Route::controller(ImagenController::class)->middleware('admin')->group(function () {
    Route::post('dashboard/home-slider', 'store')->name('imagen.store');
    Route::delete('dashboard/home-slider', 'delete')->name('imagen.delete');
});

Route::controller(HomeSliderController::class)->middleware('admin')->group(function () {
    Route::post('dashboard/home-slider/media', 'store')->name('home-slider.store');
    Route::put('dashboard/home-slider/{imagen}/media', 'update')->name('home-slider.update');
});

// BMH AI Technical Sales Advisor
require __DIR__.'/assistant.php';

