<?php

use App\Http\Controllers\Cartera\EstadoCuentaController;
use App\Http\Controllers\Cartera\FacturaPdfController;
use App\Http\Controllers\Cartera\PlantillaContactosController;
use App\Http\Controllers\Catalogo\CodigoBarrasController;
use App\Http\Controllers\Catalogo\EtiquetasMasivasController;
use App\Http\Controllers\Compras\ImportacionPdfController;
use App\Http\Controllers\Compras\ImportOCController;
use App\Http\Controllers\Compras\OrdenCompraPdfController;
use App\Http\Controllers\Compras\PlantillaImportOCController;
use App\Http\Controllers\Compras\RecepcionPdfController;
use App\Http\Controllers\Dropi\EscanerController;
use App\Http\Controllers\Dropi\ManifiestoController;
use App\Http\Controllers\Dropi\PlantillaImportProductosController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect('/app'));

// Interruptor de canal Empresa <-> Dropi (modo global del panel admin).
Route::middleware(['web', 'auth'])->get('/set-canal/{canal}', function (string $canal) {
    session(['gb_canal' => in_array($canal, ['dropi', 'empresa'], true) ? $canal : 'empresa']);
    return back();
})->name('set.canal');

// ============================================================
// NUEVO STACK · Laravel + Inertia + Vue 3 (bajo /app)
// El panel Filament sigue en /admin durante la migración gradual.
// ============================================================

// Auth (guest)
Route::middleware(['web', 'guest'])->prefix('app')->group(function () {
    Route::get('/login', [\App\Http\Controllers\App\AuthController::class, 'showLogin'])->name('app.login');
    Route::post('/login', [\App\Http\Controllers\App\AuthController::class, 'login'])->middleware('throttle:8,1');

    // F7 · El empleado pone su contraseña por primera vez. Va acá y no en el
    //      grupo de `auth` porque justamente todavía no tiene sesión: el
    //      enlace se lo manda Gestión Humana por WhatsApp.
    Route::get('/activar-portal', [\App\Http\Controllers\App\PortalColaboradorController::class, 'mostrarActivacion'])->name('app.portal.activar');
    Route::post('/activar-portal', [\App\Http\Controllers\App\PortalColaboradorController::class, 'activar'])
        ->middleware('throttle:10,60');

    /*
     * Olvidé mi contraseña.
     *
     * Hasta hoy el ERP no tenía ninguna salida: quien la olvidaba le
     * escribía a alguien para que se la cambiara a mano, y esa persona
     * terminaba escogiéndole la clave y sabiéndola.
     *
     * El formulario de restablecer va FIRMADO (`signed`): el enlace no se
     * puede fabricar a mano, y además lleva un token de un solo uso.
     */
    Route::get('/olvide-clave', [\App\Http\Controllers\App\ClaveController::class, 'olvide'])
        ->name('app.clave.olvide');
    Route::post('/olvide-clave', [\App\Http\Controllers\App\ClaveController::class, 'enviarEnlace'])
        ->middleware('throttle:6,60')
        ->name('app.clave.enviar');

    Route::get('/restablecer-clave', [\App\Http\Controllers\App\ClaveController::class, 'restablecerForm'])
        ->middleware('signed')
        ->name('app.clave.restablecer.form');
    Route::post('/restablecer-clave', [\App\Http\Controllers\App\ClaveController::class, 'restablecer'])
        ->middleware('throttle:10,60')
        ->name('app.clave.restablecer');
});

// App (auth)
Route::middleware(['web', 'auth'])->prefix('app')->group(function () {
    Route::get('/', \App\Http\Controllers\App\DashboardController::class)->name('app.dashboard');
    // MEJORAS-A · ⌘K búsqueda global
    Route::get('/buscar', \App\Http\Controllers\App\BusquedaGlobalController::class)->name('app.buscar');
    Route::get('/cosas-del-dia', \App\Http\Controllers\App\CosasDelDiaController::class)->name('app.cosas');
    Route::post('/copiloto', [\App\Http\Controllers\App\CopilotoController::class, 'preguntar'])->name('app.copiloto');
    Route::get('/notificaciones', \App\Http\Controllers\App\NotificacionesController::class)->name('app.notificaciones');
    Route::post('/notificaciones/leidas', [\App\Http\Controllers\App\NotificacionesController::class, 'marcarLeidas'])->name('app.notificaciones.leidas');
    Route::get('/mapa-colombia', \App\Http\Controllers\App\MapaColombiaController::class)->name('app.mapa');
    Route::post('/logout', [\App\Http\Controllers\App\AuthController::class, 'logout'])->name('app.logout');

    // Cambiar la propia contraseña estando adentro. Sin esto, nadie podía.
    Route::get('/mi-clave', [\App\Http\Controllers\App\ClaveController::class, 'miClave'])->name('app.clave.mia');
    Route::post('/mi-clave', [\App\Http\Controllers\App\ClaveController::class, 'cambiar'])
        ->middleware('throttle:10,60')->name('app.clave.cambiar');


    // Reglas de Negocio (admin)
    Route::get('/reglas', [\App\Http\Controllers\App\ReglasController::class, 'index'])->name('app.reglas');
    Route::post('/reglas', [\App\Http\Controllers\App\ReglasController::class, 'guardar'])->name('app.reglas.guardar');

    // Cartera · Dashboard
    Route::get('/cartera', \App\Http\Controllers\App\CarteraDashboardController::class)->name('app.cartera.dashboard');

    // Cartera · Facturas
    Route::get('/facturas', [\App\Http\Controllers\App\FacturasController::class, 'index'])->name('app.facturas.index');
    /*
     * F2b · las dos puertas para crear facturas que no vienen de un pedido.
     * Van ANTES de `/facturas/{factura}`: si quedaran despues, «plantilla-excel»
     * entraria por el route-model binding y moriria en un 404.
     */
    Route::get('/facturas/plantilla-excel', [\App\Http\Controllers\App\FacturasController::class, 'plantillaExcel'])->middleware('throttle:20,1')->name('app.facturas.plantilla');
    Route::post('/facturas/manual', [\App\Http\Controllers\App\FacturasController::class, 'guardarManual'])->middleware('throttle:30,1')->name('app.facturas.manual');
    Route::post('/facturas/importar-excel/previa', [\App\Http\Controllers\App\FacturasController::class, 'previsualizarExcel'])->middleware('throttle:20,1')->name('app.facturas.importar.previa');
    Route::post('/facturas/importar-excel', [\App\Http\Controllers\App\FacturasController::class, 'importarExcel'])->middleware('throttle:10,1')->name('app.facturas.importar');
    Route::get('/facturas/{factura}', [\App\Http\Controllers\App\FacturasController::class, 'show'])->name('app.facturas.show');
    // F2 · cambiar el destino fiscal de una factura o de varias desde el listado.
    Route::post('/facturas/destino', [\App\Http\Controllers\App\FacturasController::class, 'cambiarDestino'])->middleware('throttle:30,1')->name('app.facturas.destino');

    // Rol Facturador · bandeja de pedidos listos para facturar en SIIGO.
    Route::get('/facturacion/bandeja', [\App\Http\Controllers\App\FacturacionController::class, 'bandeja'])->middleware('throttle:30,1')->name('app.facturacion.bandeja');
    Route::get('/facturacion/preview/{pedido}', [\App\Http\Controllers\App\FacturacionController::class, 'preview'])->name('app.facturacion.preview');
    Route::post('/facturacion/facturar/{pedido}', [\App\Http\Controllers\App\FacturacionController::class, 'facturar'])->middleware('throttle:10,1')->name('app.facturacion.facturar');

    // Acciones SIIGO sobre facturas (anular/mail/PDF/XML/errores DIAN).
    Route::post('/facturas/{factura}/siigo/anular', [\App\Http\Controllers\App\FacturasSiigoAccionesController::class, 'anular'])->middleware('throttle:10,1')->name('app.facturas.siigo.anular');
    // Reencolar la factura a SIIGO. Lo tenian las otras siete entidades que
    //   viajan y no la factura de venta, que es la unica con plazo legal.
    Route::post('/facturas/{factura}/reenviar-siigo', [\App\Http\Controllers\App\FacturasSiigoAccionesController::class, 'reenviarSiigo'])->middleware('throttle:20,1')->name('app.facturas.siigo.reenviar');
    Route::post('/facturas/{factura}/siigo/reenviar-mail', [\App\Http\Controllers\App\FacturasSiigoAccionesController::class, 'reenviarMail'])->middleware('throttle:20,1')->name('app.facturas.siigo.reenviar-mail');
    Route::get('/facturas/{factura}/siigo/pdf', [\App\Http\Controllers\App\FacturasSiigoAccionesController::class, 'pdf'])->middleware('throttle:30,1')->name('app.facturas.siigo.pdf');
    Route::get('/facturas/{factura}/siigo/xml', [\App\Http\Controllers\App\FacturasSiigoAccionesController::class, 'xml'])->middleware('throttle:30,1')->name('app.facturas.siigo.xml');
    Route::get('/facturas/{factura}/siigo/errores-dian', [\App\Http\Controllers\App\FacturasSiigoAccionesController::class, 'erroresDian'])->middleware('throttle:30,1')->name('app.facturas.siigo.errores-dian');

    // Cartera · Contactos
    Route::get('/contactos', [\App\Http\Controllers\App\ContactosController::class, 'index'])->name('app.contactos.index');
    // Alta y edición de contactos · antes sólo existían en el panel Filament.
    Route::get('/contactos/nuevo', [\App\Http\Controllers\App\ContactosController::class, 'form'])->name('app.contactos.nuevo');
    Route::post('/contactos', [\App\Http\Controllers\App\ContactosController::class, 'guardar'])->name('app.contactos.crear');
    Route::get('/contactos/{contacto}/editar', [\App\Http\Controllers\App\ContactosController::class, 'form'])->name('app.contactos.editar');
    Route::post('/contactos/{contacto}', [\App\Http\Controllers\App\ContactosController::class, 'guardar'])->name('app.contactos.actualizar');
    Route::get('/contactos/{contacto}', [\App\Http\Controllers\App\ContactosController::class, 'show'])->name('app.contactos.show');
    // Cartera de clientes · gerencia asigna o libera la cuenta.
    Route::post('/contactos/{contacto}/vendedor', [\App\Http\Controllers\App\ContactosController::class, 'asignarVendedor'])
        ->name('app.contactos.vendedor');

    // Cartera · Pagos
    // Maestro de métodos de pago y comisiones de vendedores · vivían sólo en
    // el panel Filament, que quedó reservado para Dropi.
    Route::get('/cartera/metodos-pago', [\App\Http\Controllers\App\MetodosPagoController::class, 'index'])->name('app.metodos-pago.index');
    Route::get('/cartera/metodos-pago/tipos-siigo', [\App\Http\Controllers\App\MetodosPagoController::class, 'tiposSiigo'])
        ->middleware('throttle:30,1')->name('app.metodos-pago.tipos-siigo');
    Route::post('/cartera/metodos-pago', [\App\Http\Controllers\App\MetodosPagoController::class, 'guardar'])->name('app.metodos-pago.crear');
    Route::post('/cartera/metodos-pago/{metodo}', [\App\Http\Controllers\App\MetodosPagoController::class, 'guardar'])->name('app.metodos-pago.actualizar');
    Route::delete('/cartera/metodos-pago/{metodo}', [\App\Http\Controllers\App\MetodosPagoController::class, 'eliminar'])->name('app.metodos-pago.eliminar');

    Route::get('/cartera/comisiones', [\App\Http\Controllers\App\ComisionesController::class, 'index'])->name('app.comisiones.index');
    Route::post('/cartera/comisiones/calcular', [\App\Http\Controllers\App\ComisionesController::class, 'calcular'])->name('app.comisiones.calcular');
    Route::post('/cartera/comisiones/{comision}/estado', [\App\Http\Controllers\App\ComisionesController::class, 'cambiarEstado'])->name('app.comisiones.estado');
    Route::post('/cartera/comisiones/config', [\App\Http\Controllers\App\ComisionesController::class, 'guardarConfig'])->name('app.comisiones.config.crear');
    Route::post('/cartera/comisiones/config/{config}', [\App\Http\Controllers\App\ComisionesController::class, 'guardarConfig'])->name('app.comisiones.config.actualizar');
    Route::delete('/cartera/comisiones/config/{config}', [\App\Http\Controllers\App\ComisionesController::class, 'eliminarConfig'])->name('app.comisiones.config.eliminar');

    Route::get('/pagos', [\App\Http\Controllers\App\PagosController::class, 'index'])->name('app.pagos.index');
    Route::get('/pagos/csv', [\App\Http\Controllers\App\PagosController::class, 'exportar'])->middleware('throttle:10,1')->name('app.pagos.csv');
    // Registrar plata entrando · antes sólo existía en el panel Filament.
    Route::get('/pagos/facturas-pendientes', [\App\Http\Controllers\App\PagosController::class, 'facturasPendientes'])
        ->middleware('throttle:60,1')->name('app.pagos.facturas');
    Route::post('/pagos', [\App\Http\Controllers\App\PagosController::class, 'guardar'])->name('app.pagos.guardar');

    // Cartera · Crédito y cobranza
    Route::get('/credito', [\App\Http\Controllers\App\CreditoController::class, 'index'])->name('app.credito.index');
    // FIL-C · Cartera extras
    Route::get('/cartera/reportes', [\App\Http\Controllers\App\CarteraExtrasController::class, 'reportes'])->name('app.cartera.reportes');
    Route::get('/cartera/cobranzas', [\App\Http\Controllers\App\CarteraExtrasController::class, 'cobranzasIndex'])->name('app.cartera.cobranzas');
    Route::post('/cartera/cobranzas', [\App\Http\Controllers\App\CarteraExtrasController::class, 'cobranzaCrear'])->name('app.cartera.cobranza.crear');
    Route::get('/cartera/solicitudes', [\App\Http\Controllers\App\CarteraExtrasController::class, 'solicitudesIndex'])->name('app.cartera.solicitudes');
    Route::post('/cartera/solicitudes/{solicitud}/resolver', [\App\Http\Controllers\App\CarteraExtrasController::class, 'solicitudResolver'])->name('app.cartera.solicitud.resolver');
    // Re-audit M5 R4 SEG-M4 · throttle en agregados pesados.
    Route::get('/cartera/movimientos', [\App\Http\Controllers\App\CarteraExtrasController::class, 'movimientos'])->middleware('throttle:30,1')->name('app.cartera.movimientos');
    // F2c · el export se lleva EL MISMO filtro que pinto la tabla.
    Route::get('/cartera/movimientos/csv', [\App\Http\Controllers\App\CarteraExtrasController::class, 'movimientosCsv'])->middleware('throttle:10,1')->name('app.cartera.movimientos.csv');

    // Compras / Inventario / Contabilidad
    Route::get('/compras', [\App\Http\Controllers\App\ComprasController::class, 'index'])->name('app.compras.index');
    Route::get('/compras/csv', [\App\Http\Controllers\App\ComprasController::class, 'exportar'])->middleware('throttle:10,1')->name('app.compras.csv');
    // Si una compra se declara o no. Se decide en la orden y la arrastran
    // las recepciones que todavia no viajaron a SIIGO.
    Route::post('/compras/destino', [\App\Http\Controllers\App\ComprasController::class, 'cambiarDestino'])->middleware('throttle:30,1')->name('app.compras.destino');
    // Re-audit M2 R3 PATRÓN R (SEG-A5) · throttle en agregados/mutaciones.
    Route::get('/compras/reporte', [\App\Http\Controllers\App\ComprasGestionController::class, 'reporte'])->middleware('throttle:30,1')->name('app.compras.reporte');
    Route::get('/compras/oc/nueva', [\App\Http\Controllers\App\ComprasGestionController::class, 'ocForm'])->name('app.compras.oc.nueva');
    Route::post('/compras/oc', [\App\Http\Controllers\App\ComprasGestionController::class, 'ocCrear'])->middleware('throttle:60,1')->name('app.compras.oc.crear');
    // Compras slice 1 · orden de importación desde el Excel de Alejandro + pre-liquidación.
    // Crear el proveedor desde la orden nueva, sin abrir Contactos (que también muestra clientes).
    Route::post('/compras/proveedor', [\App\Http\Controllers\App\ComprasGestionController::class, 'proveedorCrear'])->middleware('throttle:20,1')->name('app.compras.proveedor.crear');
    Route::post('/compras/oc/leer-excel', [\App\Http\Controllers\App\ComprasGestionController::class, 'ocLeerExcel'])->middleware('throttle:20,1')->name('app.compras.oc.leer-excel');
    Route::post('/compras/oc/{orden}/parametros', [\App\Http\Controllers\App\ComprasGestionController::class, 'ocParametros'])->middleware('throttle:60,1')->name('app.compras.oc.parametros');
    Route::get('/compras/calculadora', [\App\Http\Controllers\App\ComprasGestionController::class, 'calculadora'])->name('app.compras.calculadora');
    Route::post('/compras/calculadora', [\App\Http\Controllers\App\ComprasGestionController::class, 'calcular'])->middleware('throttle:120,1')->name('app.compras.calcular');
    Route::get('/compras/oc/{orden}', [\App\Http\Controllers\App\ComprasGestionController::class, 'ocShow'])->name('app.compras.oc.show');
    // Editar la orden mientras es borrador (7-dic-2026).
    Route::get('/compras/oc/{orden}/editar', [\App\Http\Controllers\App\ComprasGestionController::class, 'ocEditar'])->name('app.compras.oc.editar');
    Route::put('/compras/oc/{orden}', [\App\Http\Controllers\App\ComprasGestionController::class, 'ocActualizar'])->middleware('throttle:60,1')->name('app.compras.oc.actualizar');
    Route::post('/compras/oc/{orden}/aprobar', [\App\Http\Controllers\App\ComprasGestionController::class, 'ocAprobar'])->middleware('throttle:60,1')->name('app.compras.oc.aprobar');
    Route::post('/compras/oc/{orden}/iva', [\App\Http\Controllers\App\ComprasGestionController::class, 'ocIva'])->middleware('throttle:60,1')->name('app.compras.oc.iva');
    Route::post('/compras/oc/{orden}/anular', [\App\Http\Controllers\App\ComprasGestionController::class, 'ocAnular'])->middleware('throttle:20,1')->name('app.compras.oc.anular');
    // Sprint 3 · A.1 · duplicar OC + reenviar recepción a SIIGO.
    Route::post('/compras/oc/{orden}/duplicar', [\App\Http\Controllers\App\ComprasGestionController::class, 'ocDuplicar'])->middleware('throttle:20,1')->name('app.compras.oc.duplicar');
    Route::post('/compras/oc/{orden}/reenviar-siigo', [\App\Http\Controllers\App\ComprasGestionController::class, 'ocReenviarSiigo'])->middleware('throttle:20,1')->name('app.compras.oc.reenviar-siigo');
    Route::post('/compras/recepcion/{recepcion}/reenviar-siigo', [\App\Http\Controllers\App\ComprasGestionController::class, 'recepcionReenviarSiigo'])->middleware('throttle:20,1')->name('app.compras.recepcion.reenviar-siigo');
    // Sprint 4 · G.3 · CRUD Productos Vue formato SIIGO (4 pestañas).
    Route::get('/catalogo/productos', [\App\Http\Controllers\App\ProductosController::class, 'index'])->name('app.catalogo.productos');
    Route::get('/catalogo/productos/verificar-referencia', [\App\Http\Controllers\App\ProductosController::class, 'verificarReferencia']);
    Route::get('/catalogo/productos/sugerir-referencia', [\App\Http\Controllers\App\ProductosController::class, 'sugerirReferencia']);
    Route::get('/catalogo/productos/nuevo', [\App\Http\Controllers\App\ProductosController::class, 'crearForm'])->name('app.catalogo.productos.nuevo');
    Route::get('/catalogo/productos/{producto}', [\App\Http\Controllers\App\ProductosController::class, 'show'])->name('app.catalogo.productos.show');
    Route::post('/catalogo/productos', [\App\Http\Controllers\App\ProductosController::class, 'guardar'])->name('app.catalogo.productos.crear');
    Route::put('/catalogo/productos/{producto}', [\App\Http\Controllers\App\ProductosController::class, 'guardar'])->name('app.catalogo.productos.actualizar');
    // Precio de venta por lista de un producto agregado. Los granulares lo
    // llevan por variante; los agregados no tenian donde, y por eso no se
    // podian vender.
    Route::put('/catalogo/productos/{producto}/precios', [\App\Http\Controllers\App\ProductosController::class, 'guardarPrecios'])->name('app.catalogo.productos.precios');
    Route::delete('/catalogo/productos/{producto}', [\App\Http\Controllers\App\ProductosController::class, 'eliminar'])->name('app.catalogo.productos.eliminar');

    /*
     * Listas de precios de a lista entera.
     *
     * El precio sólo se podia cargar producto por producto, entrando a la ficha
     * de cada uno. Con ochenta variantes son ochenta pantallas, asi que no lo
     * hizo nadie: el 2026-11-07, en produccion, las cuatro listas de Great Baby
     * figuraban «sin precios cargados» — y sin precios el vendedor abre su
     * panel, busca un cliente y no le aparece nada.
     */
    Route::get('/catalogo/listas-precios', [\App\Http\Controllers\App\ListasPreciosController::class, 'index'])->name('app.catalogo.listas-precios');
    Route::get('/catalogo/listas-precios/{lista}', [\App\Http\Controllers\App\ListasPreciosController::class, 'show'])->name('app.catalogo.listas-precios.show');
    Route::put('/catalogo/listas-precios/{lista}', [\App\Http\Controllers\App\ListasPreciosController::class, 'guardar'])->middleware('throttle:30,1');
    Route::post('/catalogo/listas-precios/{lista}/previsualizar', [\App\Http\Controllers\App\ListasPreciosController::class, 'previsualizar'])->middleware('throttle:60,1');
    // FASE C · CRUD robusto
    Route::post('/catalogo/productos/{producto}/clonar', [\App\Http\Controllers\App\ProductosController::class, 'clonar'])->middleware('throttle:10,1')->name('app.catalogo.productos.clonar');
    // FASE F3.A17 · bulk-edit throttle: 10/min · opera sobre lote de hasta 1000
    // productos y encola 1 push SIIGO por cada uno. Sin throttle, un script
    // podía saturar la cola y agotar el rate limit SIIGO (60/min).
    Route::post('/catalogo/productos-bulk-edit', [\App\Http\Controllers\App\ProductosController::class, 'bulkEdit'])->middleware('throttle:10,1')->name('app.catalogo.productos.bulk-edit');
    // PROD-13 · bulk push a SIIGO · throttle idéntico a bulk-edit (10/min, 500/lote).
    Route::post('/catalogo/productos-bulk-push-siigo', [\App\Http\Controllers\App\ProductosController::class, 'bulkPushSiigo'])->middleware('throttle:10,1')->name('app.catalogo.productos.bulk-push-siigo');
    Route::get('/catalogo/productos-papelera', [\App\Http\Controllers\App\ProductosController::class, 'papelera'])->name('app.catalogo.productos.papelera');
    Route::post('/catalogo/productos-papelera/{id}/restaurar', [\App\Http\Controllers\App\ProductosController::class, 'restaurar'])->name('app.catalogo.productos.restaurar');
    // FASE D3 · Forzar push manual a SIIGO · FASE F3.A17 throttle 20/min
    // (igual que otros endpoints `reenviar-siigo` del proyecto).
    Route::post('/catalogo/productos/{producto}/forzar-sync', [\App\Http\Controllers\App\ProductosController::class, 'forzarSync'])->middleware('throttle:20,1')->name('app.catalogo.productos.forzar-sync');
    // FASE H6 · Imágenes del producto (hasta 5 slots)
    Route::post('/catalogo/productos/{producto}/imagenes', [\App\Http\Controllers\App\ProductosController::class, 'subirImagen'])->middleware('throttle:30,1')->name('app.catalogo.productos.imagen.subir');
    Route::delete('/catalogo/productos/{producto}/imagenes/{imagen}', [\App\Http\Controllers\App\ProductosController::class, 'eliminarImagen'])->middleware('throttle:30,1')->name('app.catalogo.productos.imagen.eliminar');
    // FASE G · Import / Export Excel SIIGO · throttle para evitar DoS self-inflicted
    // en export (genera XLSX de hasta 5k productos) e import (encola push masivo).
    Route::get('/catalogo/productos-exportar-siigo', [\App\Http\Controllers\App\ProductosController::class, 'exportarExcelSiigo'])->middleware('throttle:10,1')->name('app.catalogo.productos.exportar-siigo');
    Route::get('/catalogo/productos-plantilla-siigo', [\App\Http\Controllers\App\ProductosController::class, 'plantillaExcelSiigo'])->name('app.catalogo.productos.plantilla-siigo');
    Route::post('/catalogo/productos-importar-siigo', [\App\Http\Controllers\App\ProductosController::class, 'importarExcelSiigo'])->middleware('throttle:5,10')->name('app.catalogo.productos.importar-siigo');
    Route::get('/catalogo/productos-importar-siigo/estado', [\App\Http\Controllers\App\ProductosController::class, 'importarEstado'])->name('app.catalogo.productos.importar-siigo.estado');
    Route::get('/catalogo/productos-buscar', [\App\Http\Controllers\App\ProductosController::class, 'buscar'])->name('app.catalogo.productos.buscar');
    Route::get('/catalogo/siigo-grupos', [\App\Http\Controllers\App\ProductosController::class, 'grupos']);
    Route::get('/catalogo/siigo-subgrupos', [\App\Http\Controllers\App\ProductosController::class, 'subgrupos']);
    Route::get('/catalogo/siigo-clases', [\App\Http\Controllers\App\ProductosController::class, 'clases']);
    // Sprint 4 · G.2 · CRUD jerarquía SIIGO.
    Route::get('/catalogo/jerarquia-siigo', [\App\Http\Controllers\App\JerarquiaSiigoController::class, 'index'])->name('app.catalogo.jerarquia-siigo');
    Route::post('/catalogo/jerarquia-siigo/linea', [\App\Http\Controllers\App\JerarquiaSiigoController::class, 'lineaGuardar']);
    Route::delete('/catalogo/jerarquia-siigo/linea/{linea}', [\App\Http\Controllers\App\JerarquiaSiigoController::class, 'lineaEliminar']);
    Route::post('/catalogo/jerarquia-siigo/grupo', [\App\Http\Controllers\App\JerarquiaSiigoController::class, 'grupoGuardar']);
    Route::delete('/catalogo/jerarquia-siigo/grupo/{grupo}', [\App\Http\Controllers\App\JerarquiaSiigoController::class, 'grupoEliminar']);
    Route::post('/catalogo/jerarquia-siigo/subgrupo', [\App\Http\Controllers\App\JerarquiaSiigoController::class, 'subgrupoGuardar']);
    Route::delete('/catalogo/jerarquia-siigo/subgrupo/{subgrupo}', [\App\Http\Controllers\App\JerarquiaSiigoController::class, 'subgrupoEliminar']);
    Route::post('/catalogo/jerarquia-siigo/clase', [\App\Http\Controllers\App\JerarquiaSiigoController::class, 'claseGuardar']);
    Route::delete('/catalogo/jerarquia-siigo/clase/{clase}', [\App\Http\Controllers\App\JerarquiaSiigoController::class, 'claseEliminar']);
    // Sprint 4 · B.3 · CRUD Retenciones (Retefuente/Reteica/Reteiva).
    Route::get('/cartera/retenciones', [\App\Http\Controllers\App\RetencionesController::class, 'index'])->name('app.cartera.retenciones');
    Route::post('/cartera/retenciones', [\App\Http\Controllers\App\RetencionesController::class, 'guardar']);
    // El interruptor de la lista: prender y apagar sin abrir el formulario.
    Route::post('/cartera/retenciones/{regla}/activa', [\App\Http\Controllers\App\RetencionesController::class, 'alternar']);
    Route::delete('/cartera/retenciones/{regla}', [\App\Http\Controllers\App\RetencionesController::class, 'eliminar']);
    // Sprint 4 · B.1 · Notas crédito manuales.
    Route::get('/cartera/notas-credito', [\App\Http\Controllers\App\NotasCreditoController::class, 'index'])->name('app.cartera.notas-credito');
    Route::post('/cartera/notas-credito', [\App\Http\Controllers\App\NotasCreditoController::class, 'crear'])->middleware('throttle:30,1');
    Route::post('/cartera/notas-credito/{notaCredito}/reenviar-siigo', [\App\Http\Controllers\App\NotasCreditoController::class, 'reenviarSiigo'])->middleware('throttle:20,1');
    // Sprint 4 · B.2 · Notas débito.
    Route::get('/cartera/notas-debito', [\App\Http\Controllers\App\NotasDebitoController::class, 'index'])->name('app.cartera.notas-debito');
    Route::post('/cartera/notas-debito', [\App\Http\Controllers\App\NotasDebitoController::class, 'crear'])->middleware('throttle:30,1');
    Route::post('/cartera/notas-debito/{notaDebito}/reenviar-siigo', [\App\Http\Controllers\App\NotasDebitoController::class, 'reenviarSiigo'])->middleware('throttle:20,1');
    // Sprint 4 · B.4 · Asientos manuales.
    Route::get('/contabilidad/asientos-manuales', [\App\Http\Controllers\App\AsientosManualesController::class, 'index'])->name('app.contabilidad.asientos-manuales');
    Route::post('/contabilidad/asientos-manuales', [\App\Http\Controllers\App\AsientosManualesController::class, 'crear'])->middleware('throttle:20,1');
    Route::post('/contabilidad/asientos-manuales/{asientoManual}/aprobar', [\App\Http\Controllers\App\AsientosManualesController::class, 'aprobar'])->middleware('throttle:20,1');
    // Flujo de caja · proyección por área contra el real que calcula el ERP.
    Route::get('/tesoreria/flujo-de-caja', [\App\Http\Controllers\App\FlujoDeCajaController::class, 'index'])->name('app.tesoreria.flujo');
    Route::post('/tesoreria/flujo-de-caja/proyeccion', [\App\Http\Controllers\App\FlujoDeCajaController::class, 'guardarProyeccion'])->middleware('throttle:60,1');
    Route::post('/tesoreria/flujo-de-caja/concepto', [\App\Http\Controllers\App\FlujoDeCajaController::class, 'guardarConcepto'])->middleware('throttle:20,1');

    // Cuentas por pagar con datos del ERP · la otra lee de la API de SIIGO.
    Route::get('/compras/cuentas-por-pagar', [\App\Http\Controllers\App\CuentasPorPagarController::class, 'index'])->name('app.compras.cuentas-por-pagar');

    // Programación de pagos · qué se paga, cuándo y con la firma de quién.
    Route::get('/compras/programacion-pagos', [\App\Http\Controllers\App\ProgramacionPagosController::class, 'index'])->name('app.compras.programacion-pagos');
    Route::post('/compras/programacion-pagos', [\App\Http\Controllers\App\ProgramacionPagosController::class, 'guardar'])->middleware('throttle:20,1');
    Route::post('/compras/programacion-pagos/{programacion}/autorizar', [\App\Http\Controllers\App\ProgramacionPagosController::class, 'autorizar'])->middleware('throttle:20,1');
    Route::post('/compras/programacion-pagos/{programacion}/anular', [\App\Http\Controllers\App\ProgramacionPagosController::class, 'anular'])->middleware('throttle:20,1');

    // Cajas y bancos · dónde está la plata y quién responde por ella.
    /*
     * Conciliacion bancaria contra el extracto.
     *
     * `conciliaciones_bancarias` existia desde septiembre y NINGUN controlador
     * la nombraba: no habia ruta por donde llegarle. Y aun enganchada habria
     * servido a medias, porque guardaba un saldo escrito a mano y la resta
     * contra el sistema —eso dice cuanto sobra, no CUAL movimiento sobra.
     */
    Route::get('/contabilidad/conciliacion-bancaria', [\App\Http\Controllers\App\ConciliacionBancariaController::class, 'index'])->name('app.contabilidad.conciliacion-bancaria');
    Route::post('/contabilidad/conciliacion-bancaria/previsualizar', [\App\Http\Controllers\App\ConciliacionBancariaController::class, 'previsualizar'])->middleware('throttle:30,1');
    Route::post('/contabilidad/conciliacion-bancaria', [\App\Http\Controllers\App\ConciliacionBancariaController::class, 'guardar'])->middleware('throttle:20,1');
    Route::get('/contabilidad/conciliacion-bancaria/{conciliacion}', [\App\Http\Controllers\App\ConciliacionBancariaController::class, 'show'])->name('app.contabilidad.conciliacion-bancaria.show');
    Route::post('/contabilidad/conciliacion-bancaria/{conciliacion}/lineas/{linea}', [\App\Http\Controllers\App\ConciliacionBancariaController::class, 'marcarLinea'])->middleware('throttle:60,1');

    Route::get('/contabilidad/cajas', [\App\Http\Controllers\App\CajasController::class, 'index'])->name('app.contabilidad.cajas');
    Route::post('/contabilidad/cajas', [\App\Http\Controllers\App\CajasController::class, 'guardar'])->middleware('throttle:20,1');
    Route::post('/contabilidad/cajas/{caja}/activa', [\App\Http\Controllers\App\CajasController::class, 'alternar'])->middleware('throttle:30,1');

    // El día de una caja: ingresos, gastos y el arqueo con conteo físico.
    Route::get('/contabilidad/cajas/{caja}/dia', [\App\Http\Controllers\App\ArqueoCajaController::class, 'index'])->name('app.contabilidad.caja.dia');
    Route::post('/contabilidad/cajas/{caja}/movimientos', [\App\Http\Controllers\App\ArqueoCajaController::class, 'agregarMovimiento'])->middleware('throttle:60,1');
    Route::post('/contabilidad/cajas/{caja}/movimientos/{movimiento}/quitar', [\App\Http\Controllers\App\ArqueoCajaController::class, 'quitarMovimiento'])->middleware('throttle:60,1');
    Route::post('/contabilidad/cajas/{caja}/cerrar', [\App\Http\Controllers\App\ArqueoCajaController::class, 'cerrar'])->middleware('throttle:20,1');
    // Pasar plata a otra caja: deja las dos puntas amarradas.
    Route::post('/contabilidad/cajas/{caja}/trasladar', [\App\Http\Controllers\App\ArqueoCajaController::class, 'trasladar'])->middleware('throttle:30,1');

    // Anular un asiento equivocado. Exige motivo; no aplica si ya está en SIIGO.
    Route::post('/contabilidad/asientos-manuales/{asientoManual}/anular', [\App\Http\Controllers\App\AsientosManualesController::class, 'anular'])->middleware('throttle:20,1');
    Route::post('/contabilidad/asientos-manuales/{asientoManual}/reenviar-siigo', [\App\Http\Controllers\App\AsientosManualesController::class, 'reenviarSiigo'])->middleware('throttle:20,1');
    // Sprint 4 · B.3+ · Pagos a proveedor (con retenciones aplicadas).
    Route::get('/cartera/pagos-proveedor', [\App\Http\Controllers\App\PagosProveedorController::class, 'index'])->name('app.cartera.pagos-proveedor');
    Route::post('/cartera/pagos-proveedor', [\App\Http\Controllers\App\PagosProveedorController::class, 'crear'])->middleware('throttle:30,1');
    Route::post('/cartera/pagos-proveedor/{pagoProveedor}/reenviar-siigo', [\App\Http\Controllers\App\PagosProveedorController::class, 'reenviarSiigo'])->middleware('throttle:20,1');
    // COMP-B5 · pago nace pendiente; confirmar dispara el push a SIIGO.
    Route::post('/cartera/pagos-proveedor/{pagoProveedor}/confirmar', [\App\Http\Controllers\App\PagosProveedorController::class, 'confirmar'])->middleware('throttle:30,1')->name('app.cartera.pagos-proveedor.confirmar');
    Route::post('/cartera/pagos-proveedor/{pagoProveedor}/anular', [\App\Http\Controllers\App\PagosProveedorController::class, 'anular'])->middleware('throttle:20,1')->name('app.cartera.pagos-proveedor.anular');
    // QA-FIX #11 · preview retenciones desde el motor real.
    Route::post('/api/retenciones/preview', [\App\Http\Controllers\App\PagosProveedorController::class, 'previewRetenciones'])->middleware('throttle:120,1');
    // La factura del proveedor trae mercancía que no está en el catálogo:
    // quien descarga la enlaza o la crea sin salir de la recepción. Antes su
    // única salida era el catálogo, que pide otra casilla, y en la práctica
    // recibía igual y el inventario no se movía sin que nadie se enterara.
    Route::post('/compras/oc/linea/{item}/producto', [\App\Http\Controllers\App\ComprasGestionController::class, 'lineaProducto'])->middleware('throttle:60,1')->name('app.compras.oc.linea.producto');

    Route::get('/compras/recepcion/nueva', [\App\Http\Controllers\App\ComprasGestionController::class, 'recepcionForm'])->name('app.compras.recepcion.nueva');
    Route::post('/compras/recepcion', [\App\Http\Controllers\App\ComprasGestionController::class, 'recepcionCrear'])->middleware('throttle:60,1')->name('app.compras.recepcion.crear');
    Route::get('/compras/recepcion/{recepcion}', [\App\Http\Controllers\App\ComprasGestionController::class, 'recepcionShow'])->name('app.compras.recepcion.show');
    Route::post('/compras/recepcion/{recepcion}/reclasificar', [\App\Http\Controllers\App\ComprasGestionController::class, 'recepcionReclasificar'])->middleware('throttle:60,1')->name('app.compras.recepcion.reclasificar');
    Route::get('/compras/importacion', [\App\Http\Controllers\App\ComprasGestionController::class, 'importacionIndex'])->name('app.compras.importacion');
    Route::get('/compras/importacion/nueva', [\App\Http\Controllers\App\ComprasGestionController::class, 'importacionForm'])->name('app.compras.importacion.nueva');
    Route::get('/compras/importacion/{importacion}', [\App\Http\Controllers\App\ComprasGestionController::class, 'importacionShow'])->name('app.compras.importacion.show');
    Route::post('/compras/importacion', [\App\Http\Controllers\App\ComprasGestionController::class, 'importacionCrear'])->middleware('throttle:60,1')->name('app.compras.importacion.crear');
    Route::post('/compras/importacion/{importacion}/gasto', [\App\Http\Controllers\App\ComprasGestionController::class, 'importacionGastoAgregar'])->middleware('throttle:60,1')->name('app.compras.importacion.gasto');
    // Documentos del contenedor (BL, listas de empaque, DUTA…) y comprobantes de gasto.
    Route::post('/compras/importacion/{importacion}/documento', [\App\Http\Controllers\App\ImportacionDocumentosController::class, 'subir'])->middleware('throttle:60,1')->name('app.compras.importacion.documento');
    Route::get('/compras/importacion/documento/{documento}', [\App\Http\Controllers\App\ImportacionDocumentosController::class, 'descargar'])->name('app.compras.importacion.documento.ver');
    Route::delete('/compras/importacion/documento/{documento}', [\App\Http\Controllers\App\ImportacionDocumentosController::class, 'eliminar'])->name('app.compras.importacion.documento.quitar');
    // Lo que Alejandro hace en Excel: sugerido, archivo para China, etiquetas y lista de empaque.
    Route::get('/compras/sugerido', [\App\Http\Controllers\App\HerramientasComprasController::class, 'sugerido'])->middleware('throttle:60,1')->name('app.compras.sugerido');
    Route::post('/compras/sugerido/{producto}/de-linea', [\App\Http\Controllers\App\HerramientasComprasController::class, 'deLinea'])->middleware('throttle:60,1')->name('app.compras.sugerido.de-linea');
    Route::get('/compras/orden/{orden}/excel', [\App\Http\Controllers\App\HerramientasComprasController::class, 'excel'])->middleware('throttle:20,1')->name('app.compras.orden.excel');
    Route::get('/compras/orden/{orden}/etiquetas', [\App\Http\Controllers\App\HerramientasComprasController::class, 'etiquetasPdf'])->middleware('throttle:20,1')->name('app.compras.orden.etiquetas');
    Route::post('/catalogo/producto/{producto}/etiqueta', [\App\Http\Controllers\App\HerramientasComprasController::class, 'subirEtiqueta'])->middleware('throttle:30,1')->name('app.catalogo.etiqueta');
    Route::delete('/catalogo/producto/{producto}/etiqueta', [\App\Http\Controllers\App\HerramientasComprasController::class, 'quitarEtiqueta'])->middleware('throttle:30,1')->name('app.catalogo.etiqueta.quitar');
    Route::post('/catalogo/producto/{producto}/referencia', [\App\Http\Controllers\App\HerramientasComprasController::class, 'agregarReferencia'])->middleware('throttle:30,1')->name('app.catalogo.referencia');
    Route::delete('/catalogo/referencia/{referencia}', [\App\Http\Controllers\App\HerramientasComprasController::class, 'quitarReferencia'])->middleware('throttle:30,1')->name('app.catalogo.referencia.quitar');
    Route::get('/compras/importacion/{importacion}/documento/{documento}/comparar', [\App\Http\Controllers\App\HerramientasComprasController::class, 'comparacion'])->middleware('throttle:30,1')->name('app.compras.importacion.comparar');
    Route::post('/compras/importacion/{importacion}/empaque/motivo', [\App\Http\Controllers\App\HerramientasComprasController::class, 'guardarMotivo'])->middleware('throttle:60,1')->name('app.compras.importacion.empaque.motivo');
    Route::post('/compras/importacion/{importacion}/empaque/motivos', [\App\Http\Controllers\App\HerramientasComprasController::class, 'guardarMotivos'])->middleware('throttle:60,1')->name('app.compras.importacion.empaque.motivos');
    Route::post('/compras/importacion/{importacion}/empaque/vincular', [\App\Http\Controllers\App\HerramientasComprasController::class, 'vincularReferencia'])->middleware('throttle:30,1')->name('app.compras.importacion.empaque.vincular');
    // Pagos a China: vencimientos, seguimiento y lo que hay que tener listo cada semana.
    Route::get('/compras/pagos-exterior', [\App\Http\Controllers\App\PagosExteriorController::class, 'index'])->name('app.compras.pagos-exterior');
    Route::post('/compras/pagos-exterior/{compromiso}/seguimiento', [\App\Http\Controllers\App\PagosExteriorController::class, 'seguimiento'])->middleware('throttle:60,1')->name('app.compras.pagos-exterior.seguimiento');
    Route::post('/compras/pagos-exterior/{compromiso}/pagado', [\App\Http\Controllers\App\PagosExteriorController::class, 'pagado'])->middleware('throttle:60,1')->name('app.compras.pagos-exterior.pagado');
    Route::post('/compras/orden/{orden}/plan-pago', [\App\Http\Controllers\App\PagosExteriorController::class, 'plan'])->middleware('throttle:60,1')->name('app.compras.orden.plan-pago');
    Route::post('/compras/orden/{orden}/productos', [\App\Http\Controllers\App\ImportacionSeguimientoController::class, 'crearProductos'])->middleware('throttle:30,1')->name('app.compras.orden.productos');
    // Armar y seguir el contenedor: sus órdenes, etapas, declaraciones e inspecciones.
    Route::put('/compras/importacion/{importacion}/datos', [\App\Http\Controllers\App\ImportacionSeguimientoController::class, 'actualizar'])->middleware('throttle:60,1')->name('app.compras.importacion.datos');
    Route::post('/compras/orden/{orden}/contenedor', [\App\Http\Controllers\App\ImportacionSeguimientoController::class, 'ponerEnContenedor'])->middleware('throttle:60,1')->name('app.compras.orden.contenedor');
    Route::post('/compras/importacion/{importacion}/orden', [\App\Http\Controllers\App\ImportacionSeguimientoController::class, 'ligarOrden'])->middleware('throttle:60,1')->name('app.compras.importacion.orden');
    Route::delete('/compras/importacion/{importacion}/orden/{orden}', [\App\Http\Controllers\App\ImportacionSeguimientoController::class, 'soltarOrden'])->middleware('throttle:60,1')->name('app.compras.importacion.orden.soltar');
    Route::post('/compras/importacion/{importacion}/etapa', [\App\Http\Controllers\App\ImportacionSeguimientoController::class, 'marcarEtapa'])->middleware('throttle:60,1')->name('app.compras.importacion.etapa');
    Route::delete('/compras/importacion/{importacion}/etapa/{etapa}', [\App\Http\Controllers\App\ImportacionSeguimientoController::class, 'quitarEtapa'])->middleware('throttle:60,1')->name('app.compras.importacion.etapa.quitar');
    Route::post('/compras/importacion/{importacion}/declaracion', [\App\Http\Controllers\App\ImportacionSeguimientoController::class, 'guardarDeclaracion'])->middleware('throttle:60,1')->name('app.compras.importacion.declaracion');
    Route::put('/compras/importacion/{importacion}/declaracion/{declaracion}', [\App\Http\Controllers\App\ImportacionSeguimientoController::class, 'guardarDeclaracion'])->middleware('throttle:60,1')->name('app.compras.importacion.declaracion.editar');
    Route::delete('/compras/importacion/{importacion}/declaracion/{declaracion}', [\App\Http\Controllers\App\ImportacionSeguimientoController::class, 'quitarDeclaracion'])->middleware('throttle:60,1')->name('app.compras.importacion.declaracion.quitar');
    Route::post('/compras/importacion/{importacion}/inspeccion', [\App\Http\Controllers\App\ImportacionSeguimientoController::class, 'registrarInspeccion'])->middleware('throttle:60,1')->name('app.compras.importacion.inspeccion');
    Route::post('/compras/importacion/{importacion}/inspeccion/{inspeccion}/resolver', [\App\Http\Controllers\App\ImportacionSeguimientoController::class, 'resolverInspeccion'])->middleware('throttle:60,1')->name('app.compras.importacion.inspeccion.resolver');
    Route::post('/compras/importacion/{importacion}/liquidar', [\App\Http\Controllers\App\ComprasGestionController::class, 'importacionLiquidar'])->middleware('throttle:20,1')->name('app.compras.importacion.liquidar');
    Route::get('/inventario', [\App\Http\Controllers\App\InventarioController::class, 'index'])->name('app.inventario.index');
    // Importador Excel del cliente Aracely (formato REPORTE · productos agregados)
    Route::get('/inventario/importar-cliente', [\App\Http\Controllers\App\ImportarInventarioClienteController::class, 'show'])->name('app.inventario.importar.cliente');
    Route::post('/inventario/importar-cliente', [\App\Http\Controllers\App\ImportarInventarioClienteController::class, 'procesar'])->middleware('throttle:30,1')->name('app.inventario.importar.cliente.procesar');
    // Documento de cada carga masiva: motivo, referencias y su asiento contable.
    Route::get('/inventario/cargas/{carga}', [\App\Http\Controllers\App\CargasInventarioController::class, 'show'])->middleware('throttle:60,1')->name('app.inventario.cargas.show');
    // Valorización por categoría en Excel (reunión 9-dic, punto 8): la de una carga y la de hoy.
    Route::get('/inventario/cargas/{carga}/valorizacion', [\App\Http\Controllers\App\ValorizacionInventarioController::class, 'carga'])->middleware('throttle:20,1')->name('app.inventario.cargas.valorizacion');
    Route::get('/inventario/valorizacion', [\App\Http\Controllers\App\ValorizacionInventarioController::class, 'hoy'])->middleware('throttle:20,1')->name('app.inventario.valorizacion');
    // Re-audit M3 PATRÓN θ (SEG-A3) · throttle en /app/inventario/* — antes sin
    //   límite; kardex agregaba 500 movs, reporte-stock hacía SUM group by sobre
    //   todo el kardex. Un actor autenticado saturaba la DB con requests.
    Route::get('/inventario/kardex', [\App\Http\Controllers\App\InventarioGestionController::class, 'kardex'])->middleware('throttle:30,1')->name('app.inventario.kardex');
    Route::get('/inventario/reporte-stock', [\App\Http\Controllers\App\InventarioGestionController::class, 'reporteStock'])->middleware('throttle:30,1')->name('app.inventario.reporte');
    Route::get('/inventario/conteos', [\App\Http\Controllers\App\InventarioGestionController::class, 'conteosIndex'])->middleware('throttle:60,1')->name('app.inventario.conteos');
    Route::post('/inventario/conteos', [\App\Http\Controllers\App\InventarioGestionController::class, 'conteoCrear'])->middleware('throttle:30,1')->name('app.inventario.conteo.crear');
    Route::get('/inventario/traslados', [\App\Http\Controllers\App\InventarioGestionController::class, 'trasladosIndex'])->middleware('throttle:60,1')->name('app.inventario.traslados');
    Route::post('/inventario/traslados', [\App\Http\Controllers\App\InventarioGestionController::class, 'trasladoCrear'])->middleware('throttle:30,1')->name('app.inventario.traslado.crear');
    // PATRÓN α · UI operativa traslados (Show + repeater items + state machine).
    Route::get('/inventario/traslados/{id}', [\App\Http\Controllers\App\InventarioGestionController::class, 'trasladoShow'])->middleware('throttle:60,1')->name('app.inventario.traslado.show');
    Route::post('/inventario/traslados/{id}/items', [\App\Http\Controllers\App\InventarioGestionController::class, 'trasladoItemGuardar'])->middleware('throttle:60,1')->name('app.inventario.traslado.item.guardar');
    Route::delete('/inventario/traslados/{id}/items/{itemId}', [\App\Http\Controllers\App\InventarioGestionController::class, 'trasladoItemEliminar'])->middleware('throttle:60,1')->name('app.inventario.traslado.item.eliminar');
    Route::post('/inventario/traslados/{id}/enviar', [\App\Http\Controllers\App\InventarioGestionController::class, 'trasladoEnviar'])->middleware('throttle:30,1')->name('app.inventario.traslado.enviar');
    Route::post('/inventario/traslados/{id}/recibir', [\App\Http\Controllers\App\InventarioGestionController::class, 'trasladoRecibir'])->middleware('throttle:30,1')->name('app.inventario.traslado.recibir');
    Route::post('/inventario/traslados/{id}/anular', [\App\Http\Controllers\App\InventarioGestionController::class, 'trasladoAnular'])->middleware('throttle:30,1')->name('app.inventario.traslado.anular');
    Route::post('/inventario/traslados/{id}/aprobar', [\App\Http\Controllers\App\InventarioGestionController::class, 'trasladoAprobar'])->middleware('throttle:30,1')->name('app.inventario.traslado.aprobar');
    // PATRÓN α · UI captura conteo físico (Show + iniciar + guardar item + cerrar).
    Route::get('/inventario/conteos/{id}', [\App\Http\Controllers\App\InventarioGestionController::class, 'conteoShow'])->middleware('throttle:60,1')->name('app.inventario.conteo.show');
    Route::post('/inventario/conteos/{id}/iniciar', [\App\Http\Controllers\App\InventarioGestionController::class, 'conteoIniciar'])->middleware('throttle:20,1')->name('app.inventario.conteo.iniciar');
    Route::post('/inventario/conteos/{id}/items/{itemId}', [\App\Http\Controllers\App\InventarioGestionController::class, 'conteoItemGuardar'])->middleware('throttle:120,1')->name('app.inventario.conteo.item');
    Route::post('/inventario/conteos/{id}/cerrar', [\App\Http\Controllers\App\InventarioGestionController::class, 'conteoCerrar'])->middleware('throttle:20,1')->name('app.inventario.conteo.cerrar');
    // Sprint 3 · A.4 · anular en curso + eliminar borrador vacío.
    Route::post('/inventario/conteos/{id}/anular', [\App\Http\Controllers\App\InventarioGestionController::class, 'conteoAnular'])->middleware('throttle:20,1')->name('app.inventario.conteo.anular');
    Route::delete('/inventario/conteos/{id}', [\App\Http\Controllers\App\InventarioGestionController::class, 'conteoEliminar'])->middleware('throttle:20,1')->name('app.inventario.conteo.eliminar');
    // El catálogo con el que clasifica la bodega: las oficinas (de quién es la
    // mercancía) y los almacenes (en qué estado está). El área las entregó por
    // escrito y avisó que van a cambiar, así que se editan desde la pantalla.
    Route::get('/inventario/catalogo-bodega', [\App\Http\Controllers\App\CatalogoBodegaController::class, 'index'])->middleware('throttle:60,1')->name('app.inventario.catalogo-bodega');
    Route::post('/inventario/catalogo-bodega/oficina', [\App\Http\Controllers\App\CatalogoBodegaController::class, 'guardarOficina'])->middleware('throttle:30,1')->name('app.inventario.catalogo-bodega.oficina');
    Route::post('/inventario/catalogo-bodega/almacen', [\App\Http\Controllers\App\CatalogoBodegaController::class, 'guardarAlmacen'])->middleware('throttle:30,1')->name('app.inventario.catalogo-bodega.almacen');
    Route::post('/inventario/catalogo-bodega/mapear', [\App\Http\Controllers\App\CatalogoBodegaController::class, 'mapear'])->middleware('throttle:30,1')->name('app.inventario.catalogo-bodega.mapear');

    // UBIC-2 · CRUD Ubicaciones (bodegas / puntos de venta).
    Route::get('/inventario/ubicaciones', [\App\Http\Controllers\App\InventarioUbicacionesController::class, 'index'])->middleware('throttle:60,1')->name('app.inventario.ubicaciones');
    Route::post('/inventario/ubicaciones', [\App\Http\Controllers\App\InventarioUbicacionesController::class, 'guardar'])->middleware('throttle:30,1')->name('app.inventario.ubicacion.guardar');
    // UBIC-4 · sync resoluciones DIAN desde SIIGO (document-types tipo FV).
    Route::post('/inventario/ubicaciones/sync-resoluciones', [\App\Http\Controllers\App\InventarioUbicacionesController::class, 'sincronizarResoluciones'])->middleware('throttle:5,1')->name('app.inventario.ubicacion.sync-resoluciones');
    // UBIC-6 · marca una resolución SIIGO como default para auto-asignación.
    Route::post('/inventario/ubicaciones/resolucion-default', [\App\Http\Controllers\App\InventarioUbicacionesController::class, 'marcarResolucionDefault'])->middleware('throttle:10,1')->name('app.inventario.ubicacion.resolucion-default');
    // UBIC-8 · crear la gente de bodega —bodeguero, alistador, despachador—
    // sin salir del CRUD de ubicaciones. Lo hace el jefe de bodega, que es
    // quien sabe que entró alguien nuevo el lunes.
    Route::post('/inventario/ubicaciones/admin-bodega', [\App\Http\Controllers\App\InventarioUbicacionesController::class, 'crearAdminBodega'])->middleware('throttle:10,1')->name('app.inventario.ubicacion.admin-bodega');
    // Y decir quién responde por cada estante, que es trabajo de todos los
    // días: va aparte de `guardar`, que además toca SIIGO y el PUC.
    Route::post('/inventario/ubicaciones/responsable', [\App\Http\Controllers\App\InventarioUbicacionesController::class, 'asignarResponsable'])->middleware('throttle:60,1')->name('app.inventario.ubicacion.responsable');
    // UBIC-9 · botón manual "Enviar a SIIGO" (crear o re-enviar warehouse).
    Route::post('/inventario/ubicaciones/{id}/enviar-siigo', [\App\Http\Controllers\App\InventarioUbicacionesController::class, 'enviarASiigo'])->middleware('throttle:20,1')->name('app.inventario.ubicacion.enviar-siigo');
    Route::post('/inventario/ubicaciones/{id}/toggle', [\App\Http\Controllers\App\InventarioUbicacionesController::class, 'toggleActiva'])->middleware('throttle:30,1')->name('app.inventario.ubicacion.toggle');
    Route::delete('/inventario/ubicaciones/{id}', [\App\Http\Controllers\App\InventarioUbicacionesController::class, 'eliminar'])->middleware('throttle:30,1')->name('app.inventario.ubicacion.eliminar');
    Route::get('/inventario/alertas', [\App\Http\Controllers\App\InventarioGestionController::class, 'alertasIndex'])->middleware('throttle:60,1')->name('app.inventario.alertas');
    Route::post('/inventario/alertas', [\App\Http\Controllers\App\InventarioGestionController::class, 'alertaGuardar'])->middleware('throttle:30,1')->name('app.inventario.alerta.guardar');
    // INV-B2 · Import masivo Excel + plantilla descargable.
    Route::get('/inventario/plantilla-masiva.xlsx', [\App\Http\Controllers\App\InventarioGestionController::class, 'plantillaMasivaExcel'])->middleware('throttle:30,1')->name('app.inventario.plantilla-masiva');
    Route::post('/inventario/conteos/{id}/importar', [\App\Http\Controllers\App\InventarioGestionController::class, 'conteoImportarMasivo'])->middleware('throttle:20,1')->name('app.inventario.conteo.importar');
    Route::post('/inventario/traslados/{id}/importar', [\App\Http\Controllers\App\InventarioGestionController::class, 'trasladoImportarMasivo'])->middleware('throttle:20,1')->name('app.inventario.traslado.importar');
    Route::post('/inventario/alertas/importar', [\App\Http\Controllers\App\InventarioGestionController::class, 'alertasImportarMasivo'])->middleware('throttle:20,1')->name('app.inventario.alerta.importar');
    // INV-B1 · Buscador inteligente global en Inventario/Logística.
    Route::get('/inventario/buscador', [\App\Http\Controllers\App\InventarioGestionController::class, 'buscadorInteligente'])->middleware('throttle:120,1')->name('app.inventario.buscador');

    // COMP-B1 · Devoluciones a proveedor (wizard Vue + push a NC compra SIIGO).
    Route::get('/compras/devoluciones', [\App\Http\Controllers\App\DevolucionProveedorController::class, 'index'])->name('app.compras.devoluciones.index');
    Route::get('/compras/devoluciones/nueva', [\App\Http\Controllers\App\DevolucionProveedorController::class, 'create'])->name('app.compras.devoluciones.crear');
    Route::get('/compras/devoluciones/items/buscar', [\App\Http\Controllers\App\DevolucionProveedorController::class, 'buscarItems'])->middleware('throttle:120,1')->name('app.compras.devoluciones.items.buscar');
    Route::get('/compras/devoluciones/{id}', [\App\Http\Controllers\App\DevolucionProveedorController::class, 'show'])->where('id', '[0-9]+')->name('app.compras.devoluciones.show');
    Route::post('/compras/devoluciones', [\App\Http\Controllers\App\DevolucionProveedorController::class, 'guardar'])->middleware('throttle:30,1')->name('app.compras.devoluciones.guardar');
    Route::post('/compras/devoluciones/{id}/items', [\App\Http\Controllers\App\DevolucionProveedorController::class, 'itemGuardar'])->where('id', '[0-9]+')->middleware('throttle:60,1')->name('app.compras.devoluciones.item.guardar');
    Route::delete('/compras/devoluciones/{id}/items/{itemId}', [\App\Http\Controllers\App\DevolucionProveedorController::class, 'itemEliminar'])->where(['id' => '[0-9]+', 'itemId' => '[0-9]+'])->middleware('throttle:60,1')->name('app.compras.devoluciones.item.eliminar');
    Route::get('/compras/devoluciones/{id}/preview-asiento', [\App\Http\Controllers\App\DevolucionProveedorController::class, 'previewAsiento'])->where('id', '[0-9]+')->middleware('throttle:60,1')->name('app.compras.devoluciones.preview');
    Route::post('/compras/devoluciones/{id}/confirmar', [\App\Http\Controllers\App\DevolucionProveedorController::class, 'confirmar'])->where('id', '[0-9]+')->middleware('throttle:20,1')->name('app.compras.devoluciones.confirmar');
    Route::post('/compras/devoluciones/{id}/reenviar-siigo', [\App\Http\Controllers\App\DevolucionProveedorController::class, 'reenviarSiigo'])->where('id', '[0-9]+')->middleware('throttle:20,1')->name('app.compras.devoluciones.reenviar-siigo');
    Route::delete('/compras/devoluciones/{id}', [\App\Http\Controllers\App\DevolucionProveedorController::class, 'descartar'])->where('id', '[0-9]+')->middleware('throttle:20,1')->name('app.compras.devoluciones.descartar');
    Route::delete('/inventario/alertas/{id}', [\App\Http\Controllers\App\InventarioGestionController::class, 'alertaEliminar'])->middleware('throttle:30,1')->name('app.inventario.alerta.eliminar');
    Route::get('/inventario/buscar-variantes', [\App\Http\Controllers\App\InventarioGestionController::class, 'buscarVariantes'])->middleware('throttle:60,1')->name('app.inventario.buscar.variantes');
    // Re-audit M5 SEG-A1 · throttle:30,1 en agregados pesados. Sin él, un
    // usuario autenticado puede tumbar la DB spammeando reportes con rangos
    // de años. `reportes` (landing estática) queda sin throttle porque no
    // consulta agregados.
    Route::get('/contabilidad', [\App\Http\Controllers\App\ContabilidadController::class, 'index'])->middleware('throttle:30,1')->name('app.contabilidad.index');
    Route::get('/contabilidad/panel', [\App\Http\Controllers\App\ContabilidadExtrasController::class, 'panel'])->middleware('throttle:30,1')->name('app.contabilidad.panel');
    // CONT-C1 · Dashboard único de documentos pendientes de SIIGO.
    Route::get('/contabilidad/pendientes-siigo', [\App\Http\Controllers\App\ContabilidadPendientesSiigoController::class, 'index'])->middleware('throttle:30,1')->name('app.contabilidad.pendientes-siigo');

    // CONT-C2/C3/C4 · Discrepancias ERP ↔ SIIGO + ver journal + reintentar.
    Route::get('/contabilidad/discrepancias-siigo', [\App\Http\Controllers\App\ContabilidadDiscrepanciasController::class, 'index'])->middleware('throttle:30,1')->name('app.contabilidad.discrepancias-siigo');
    Route::get('/contabilidad/asientos-manuales/{asiento}/ver-siigo', [\App\Http\Controllers\App\ContabilidadDiscrepanciasController::class, 'verSiigo'])->middleware('throttle:30,1')->name('app.contabilidad.asiento.ver-siigo');
    // CONT-C5 · Validación mapeo PUC → SIIGO (diagnóstico antes del push).
    Route::get('/contabilidad/validacion-puc-siigo', [\App\Http\Controllers\App\ValidacionPucSiigoController::class, 'index'])->middleware('throttle:30,1')->name('app.contabilidad.validacion-puc-siigo');
    Route::get('/contabilidad/reportes', [\App\Http\Controllers\App\ContabilidadExtrasController::class, 'reportes'])->name('app.contabilidad.reportes');
    // Los dos estados financieros que el hub listaba como «no listo».
    Route::get('/contabilidad/balance-general', [\App\Http\Controllers\App\ContabilidadExtrasController::class, 'balanceGeneral'])->middleware('throttle:30,1')->name('app.contabilidad.balance-general');
    Route::get('/contabilidad/estado-resultados', [\App\Http\Controllers\App\ContabilidadExtrasController::class, 'estadoResultados'])->middleware('throttle:30,1')->name('app.contabilidad.estado-resultados');
    // CONT-C8 · Export CSV con gate esRoot (ver controller).
    Route::get('/contabilidad/reportes/exportar-csv', [\App\Http\Controllers\App\ContabilidadExtrasController::class, 'exportarCsv'])->middleware('throttle:10,1')->name('app.contabilidad.reportes.exportar-csv');
    Route::get('/contabilidad/reporte-detalle', [\App\Http\Controllers\App\ContabilidadExtrasController::class, 'reporteDetalle'])->middleware('throttle:60,1')->name('app.contabilidad.detalle');
    // Reportes que genera SIIGO (no el ERP) · sirven para contrastar la
    // contabilidad local contra la oficial.
    Route::post('/contabilidad/siigo/balance-prueba', [\App\Http\Controllers\App\ContabilidadExtrasController::class, 'siigoBalancePrueba'])->middleware('throttle:10,1')->name('app.contabilidad.siigo.balance-prueba');
    Route::get('/contabilidad/siigo/cuentas-por-pagar', [\App\Http\Controllers\App\ContabilidadExtrasController::class, 'siigoCuentasPorPagar'])->middleware('throttle:20,1')->name('app.contabilidad.siigo.cuentas-por-pagar');
    Route::get('/contabilidad/siigo/conciliacion', [\App\Http\Controllers\App\ContabilidadExtrasController::class, 'conciliacionFacturas'])->middleware('throttle:20,1')->name('app.contabilidad.siigo.conciliacion');

    // Plantillas de documento WYSIWYG (Aracely)
    // Roles y permisos · el admin crea el rol, marca qué ve y elige quién lo tiene.
    Route::get('/roles', [\App\Http\Controllers\App\RolesController::class, 'index'])->name('app.roles.index');
    Route::get('/roles/nuevo', [\App\Http\Controllers\App\RolesController::class, 'form'])->name('app.roles.nuevo');
    Route::post('/roles', [\App\Http\Controllers\App\RolesController::class, 'guardar'])->middleware('throttle:30,1')->name('app.roles.crear');
    Route::get('/roles/{rol}', [\App\Http\Controllers\App\RolesController::class, 'form'])->whereNumber('rol')->name('app.roles.editar');
    Route::post('/roles/{rol}', [\App\Http\Controllers\App\RolesController::class, 'guardar'])->whereNumber('rol')->middleware('throttle:30,1')->name('app.roles.guardar');
    Route::delete('/roles/{rol}', [\App\Http\Controllers\App\RolesController::class, 'eliminar'])->whereNumber('rol')->middleware('throttle:10,1')->name('app.roles.eliminar');

    Route::get('/plantillas', [\App\Http\Controllers\App\PlantillasController::class, 'index'])->name('app.plantillas.index');
    Route::post('/plantillas', [\App\Http\Controllers\App\PlantillasController::class, 'guardar'])->name('app.plantillas.guardar');
    Route::delete('/plantillas/{plantilla}', [\App\Http\Controllers\App\PlantillasController::class, 'eliminar'])->name('app.plantillas.eliminar');
    Route::post('/plantillas/preview', [\App\Http\Controllers\App\PlantillasController::class, 'preview'])
        ->middleware('throttle:30,1')->name('app.plantillas.preview');

    // Dropi / Catálogo / Empresa / SIIGO
    Route::get('/dropi', [\App\Http\Controllers\App\DropiController::class, 'index'])->name('app.dropi.index');
    // Dropi · Operación (DRP-A: Alistador, Devolución, Escáner cámara, Discrepancias)
    Route::get('/dropi/alistador', [\App\Http\Controllers\App\DropiOperacionController::class, 'alistador'])->name('app.dropi.alistador');
    Route::post('/dropi/alistador/heartbeat', [\App\Http\Controllers\App\DropiOperacionController::class, 'heartbeat'])
        ->middleware('throttle:120,1')  // Re-audit N8/H5 · 2 req/s por IP tope
        ->name('app.dropi.alistador.heartbeat');
    // Re-audit DR-ι (SEG-M4) · throttle en flujo alistador — antes sin límite:
    //   spam de despachos + WhatsApp job por segundo. Ahora 30/min tope.
    Route::post('/dropi/alistador/pedido/{pedido}/tomar', [\App\Http\Controllers\App\DropiOperacionController::class, 'tomarPedido'])->middleware('throttle:60,1')->name('app.dropi.alistador.tomar');
    Route::post('/dropi/alistador/pedido/{pedido}/empacar', [\App\Http\Controllers\App\DropiOperacionController::class, 'empacarPedido'])->middleware('throttle:60,1')->name('app.dropi.alistador.empacar');
    Route::post('/dropi/alistador/pedido/{pedido}/despachar', [\App\Http\Controllers\App\DropiOperacionController::class, 'despacharPedido'])->middleware('throttle:30,1')->name('app.dropi.alistador.despachar');
    Route::get('/dropi/devolucion/registrar', [\App\Http\Controllers\App\DropiOperacionController::class, 'devolucionForm'])->name('app.dropi.devolucion.registrar');
    Route::post('/dropi/devolucion/registrar', [\App\Http\Controllers\App\DropiOperacionController::class, 'devolucionGuardar'])->middleware('throttle:30,1')->name('app.dropi.devolucion.guardar');
    Route::get('/dropi/escaner-camara', [\App\Http\Controllers\App\DropiOperacionController::class, 'escanerCamara'])->name('app.dropi.escaner-camara');
    Route::post('/dropi/escaner/buscar', [\App\Http\Controllers\App\DropiOperacionController::class, 'escanerBuscar'])->middleware('throttle:60,1')->name('app.dropi.escaner.buscar');
    Route::get('/dropi/discrepancias', [\App\Http\Controllers\App\DropiOperacionController::class, 'discrepancias'])->name('app.dropi.discrepancias');

    // Dropi · Gestión (DRP-B)
    Route::get('/dropi/pedidos/{pedido}/editar', [\App\Http\Controllers\App\DropiGestionController::class, 'pedidoEditar'])->name('app.dropi.pedido.editar');
    Route::match(['put', 'post'], '/dropi/pedidos/{pedido}/actualizar', [\App\Http\Controllers\App\DropiGestionController::class, 'pedidoActualizar'])->name('app.dropi.pedido.actualizar');
    Route::get('/dropi/cortes', [\App\Http\Controllers\App\DropiGestionController::class, 'cortesIndex'])->name('app.dropi.cortes');
    Route::post('/dropi/cortes', [\App\Http\Controllers\App\DropiGestionController::class, 'corteCrear'])->name('app.dropi.corte.crear');
    Route::post('/dropi/cortes/{corte}/cerrar', [\App\Http\Controllers\App\DropiGestionController::class, 'corteCerrar'])->name('app.dropi.corte.cerrar');
    Route::get('/dropi/wallet', [\App\Http\Controllers\App\DropiGestionController::class, 'walletIndex'])->name('app.dropi.wallet');
    Route::post('/dropi/wallet', [\App\Http\Controllers\App\DropiGestionController::class, 'walletCrear'])->name('app.dropi.wallet.crear');
    Route::get('/dropi/ubicaciones', [\App\Http\Controllers\App\DropiGestionController::class, 'ubicacionesIndex'])->name('app.dropi.ubicaciones');
    Route::post('/dropi/ubicaciones', [\App\Http\Controllers\App\DropiGestionController::class, 'ubicacionGuardar'])->name('app.dropi.ubicacion.guardar');
    Route::delete('/dropi/ubicaciones/{ubicacion}', [\App\Http\Controllers\App\DropiGestionController::class, 'ubicacionEliminar'])->name('app.dropi.ubicacion.eliminar');

    // Dropi · Reportes/Inventario/Import (DRP-C)
    Route::get('/dropi/inventario-en-vivo', [\App\Http\Controllers\App\DropiReportesController::class, 'inventarioEnVivo'])->name('app.dropi.inventario');
    Route::get('/dropi/reportes', [\App\Http\Controllers\App\DropiReportesController::class, 'reportes'])->name('app.dropi.reportes');
    // Dropi · crear productos y cargar su stock desde el ERP (reemplaza las plantillas de Dropi).
    Route::get('/dropi/carga-productos', [\App\Http\Controllers\App\DropiCargaProductosController::class, 'index'])->name('app.dropi.carga-productos.index');
    Route::get('/dropi/carga-productos/plantilla', [\App\Http\Controllers\App\DropiCargaProductosController::class, 'plantilla'])->name('app.dropi.carga-productos.plantilla');
    Route::post('/dropi/carga-productos/excel', [\App\Http\Controllers\App\DropiCargaProductosController::class, 'previsualizar'])->middleware('throttle:10,1')->name('app.dropi.carga-productos.excel');
    Route::post('/dropi/carga-productos/individual', [\App\Http\Controllers\App\DropiCargaProductosController::class, 'individual'])->middleware('throttle:30,1')->name('app.dropi.carga-productos.individual');
    Route::post('/dropi/carga-productos/individual-crear', [\App\Http\Controllers\App\DropiCargaProductosController::class, 'individualCrear'])->middleware('throttle:30,1')->name('app.dropi.carga-productos.individual-crear');
    Route::get('/dropi/carga-productos/consignacion/{dropiProducto}', [\App\Http\Controllers\App\DropiCargaProductosController::class, 'consignacion'])->whereNumber('dropiProducto')->name('app.dropi.carga-productos.consignacion');
    Route::get('/dropi/carga-productos/buscar', [\App\Http\Controllers\App\DropiCargaProductosController::class, 'buscar'])->middleware('throttle:60,1')->name('app.dropi.carga-productos.buscar');
    Route::get('/dropi/carga-productos/{carga}', [\App\Http\Controllers\App\DropiCargaProductosController::class, 'show'])->name('app.dropi.carga-productos.show');
    Route::put('/dropi/carga-productos/{carga}', [\App\Http\Controllers\App\DropiCargaProductosController::class, 'guardarCarga'])->name('app.dropi.carga-productos.guardar');
    Route::put('/dropi/carga-productos/{carga}/operaciones/{op}', [\App\Http\Controllers\App\DropiCargaProductosController::class, 'actualizarOperacion'])->name('app.dropi.carga-productos.operacion');
    Route::put('/dropi/carga-productos/{carga}/operaciones/{op}/razon', [\App\Http\Controllers\App\DropiCargaProductosController::class, 'guardarRazon'])->name('app.dropi.carga-productos.razon');
    Route::get('/dropi/carga-productos/{carga}/excel', [\App\Http\Controllers\App\DropiCargaProductosController::class, 'exportar'])->middleware('throttle:20,1')->name('app.dropi.carga-productos.exportar');
    Route::post('/dropi/carga-productos/{carga}/leer', [\App\Http\Controllers\App\DropiCargaProductosController::class, 'leer'])->middleware('throttle:120,1')->name('app.dropi.carga-productos.leer');
    Route::post('/dropi/carga-productos/{carga}/confirmar', [\App\Http\Controllers\App\DropiCargaProductosController::class, 'confirmar'])->name('app.dropi.carga-productos.confirmar');
    Route::post('/dropi/carga-productos/{carga}/procesar', [\App\Http\Controllers\App\DropiCargaProductosController::class, 'procesar'])->middleware('throttle:60,1')->name('app.dropi.carga-productos.procesar');
    Route::post('/dropi/carga-productos/{carga}/reintentar', [\App\Http\Controllers\App\DropiCargaProductosController::class, 'reintentar'])->name('app.dropi.carga-productos.reintentar');
    Route::get('/dropi/productos/importar', [\App\Http\Controllers\App\DropiReportesController::class, 'importarForm'])->name('app.dropi.productos.importar');
    Route::post('/dropi/productos/importar', [\App\Http\Controllers\App\DropiReportesController::class, 'importarProcesar'])->name('app.dropi.productos.importar.procesar');
    Route::get('/catalogo', [\App\Http\Controllers\App\CatalogoController::class, 'index'])->name('app.catalogo.index');
    Route::get('/empresa', [\App\Http\Controllers\App\EmpresaController::class, 'index'])->name('app.empresa.index');
    Route::post('/empresa', [\App\Http\Controllers\App\EmpresaController::class, 'guardar'])->name('app.empresa.guardar');
    // Multiempresa · cuenta de SIIGO de cada razón social que no es la principal.
    Route::post('/empresa/{empresa}/siigo', [\App\Http\Controllers\App\EmpresaController::class, 'guardarSiigo'])->name('app.empresa.siigo');
    Route::post('/empresa/{empresa}/siigo/probar', [\App\Http\Controllers\App\EmpresaController::class, 'probarSiigo'])->middleware('throttle:10,1')->name('app.empresa.siigo.probar');
    Route::get('/siigo', [\App\Http\Controllers\App\SiigoController::class, 'index'])->name('app.siigo.index');
    // F8 · panel de control del sync SIIGO
    Route::post('/siigo/kill-switch', [\App\Http\Controllers\App\SiigoController::class, 'toggleKillSwitch'])->name('app.siigo.kill-switch');
    // Credenciales + prueba de conexión · vivían en la pantalla de Filament,
    // que se retiró al dejar /admin sólo para Dropi.
    Route::post('/siigo/credenciales', [\App\Http\Controllers\App\SiigoController::class, 'guardarCredenciales'])->name('app.siigo.credenciales');
    Route::post('/siigo/probar-conexion', [\App\Http\Controllers\App\SiigoController::class, 'probarConexion'])->name('app.siigo.probar');
    Route::post('/siigo/logs/{log}/reintentar', [\App\Http\Controllers\App\SiigoController::class, 'reintentar'])->name('app.siigo.reintentar');
    Route::get('/siigo/logs', [\App\Http\Controllers\App\SiigoController::class, 'logs'])->name('app.siigo.logs');
    // Visor en vivo · trae lo que SIIGO tiene (comprobación bidireccional del CRUD).
    Route::get('/siigo/verificar/producto/{producto}', [\App\Http\Controllers\App\SiigoController::class, 'verificarProducto'])->name('app.siigo.verificar.producto');
    // UBIC-10 · Descargar el Excel de saldos iniciales con layout nativo SIIGO.
    Route::get('/siigo/saldos-iniciales.xlsx', [\App\Http\Controllers\App\SiigoController::class, 'descargarSaldosIniciales'])->middleware('throttle:10,1')->name('app.siigo.saldos-iniciales');
    // PROD-14 · reporte global de discrepancias ERP↔SIIGO.
    Route::get('/siigo/discrepancias', [\App\Http\Controllers\App\SiigoController::class, 'discrepancias'])->name('app.siigo.discrepancias');
    Route::get('/siigo/discrepancias/calcular', [\App\Http\Controllers\App\SiigoController::class, 'discrepanciasCalcular'])->middleware('throttle:5,1')->name('app.siigo.discrepancias.calcular');
    // Reconciliar · dispara pull completo SIIGO→ERP + detección de zombies.
    Route::post('/siigo/reconciliar', [\App\Http\Controllers\App\SiigoController::class, 'reconciliar'])->name('app.siigo.reconciliar');
    Route::get('/siigo/reconciliar/estado', [\App\Http\Controllers\App\SiigoController::class, 'reconciliarEstado'])->name('app.siigo.reconciliar.estado');
    // FASE E · Semáforo global ligero
    Route::get('/siigo/semaforo', [\App\Http\Controllers\App\SiigoController::class, 'semaforo'])->name('app.siigo.semaforo');
    Route::post('/siigo/reconciliar/deshacer', [\App\Http\Controllers\App\SiigoController::class, 'deshacerUltimaReconciliacion'])->name('app.siigo.reconciliar.deshacer');
    // Importar un producto SIIGO por su code (útil para sandbox compartido).
    Route::post('/siigo/importar-por-code', [\App\Http\Controllers\App\SiigoController::class, 'importarPorCode'])->name('app.siigo.importar-code');
    // Sincronizar catálogos SIIGO (taxes, account-groups, warehouses, price-lists, etc).
    Route::post('/siigo/sincronizar-catalogos', [\App\Http\Controllers\App\SiigoController::class, 'sincronizarCatalogos'])->name('app.siigo.sync-catalogos');
    // Catálogo /v1/document-types (FC/FV/NC/ND/RP/DS/CC/RC) para alimentar los
    // selectores de settings `siigo.doc_type_*` en el panel Reglas tras conectar
    // la cuenta real del cliente. GET devuelve agrupado por type; POST re-sincroniza.
    Route::get('/siigo/document-types', [\App\Http\Controllers\App\SiigoController::class, 'documentTypes'])->name('app.siigo.document-types');
    Route::post('/siigo/document-types/sync', [\App\Http\Controllers\App\SiigoController::class, 'documentTypesSync'])->middleware('throttle:5,1')->name('app.siigo.document-types.sync');
    // Catálogo /v1/taxes agrupado por tipo (IVA, Retefuente, ReteICA, etc.)
    // Alimenta los selectores de settings `siigo.tax_id_*` en el panel Reglas.
    Route::get('/siigo/taxes', [\App\Http\Controllers\App\SiigoController::class, 'taxes'])->name('app.siigo.taxes');
    Route::post('/siigo/taxes/sync', [\App\Http\Controllers\App\SiigoController::class, 'taxesSync'])->middleware('throttle:5,1')->name('app.siigo.taxes.sync');
    // Plan de cuentas (PUC) en Vue · reutiliza ImportadorPlanCuentas + PlanCuenta existentes
    Route::get('/contabilidad/plan-cuentas', [\App\Http\Controllers\App\PlanCuentasController::class, 'index'])->name('app.contabilidad.plan-cuentas');
    Route::post('/contabilidad/plan-cuentas', [\App\Http\Controllers\App\PlanCuentasController::class, 'guardar'])->name('app.contabilidad.plan-cuentas.guardar');
    Route::delete('/contabilidad/plan-cuentas/{planCuenta}', [\App\Http\Controllers\App\PlanCuentasController::class, 'eliminar'])->name('app.contabilidad.plan-cuentas.eliminar');
    Route::post('/contabilidad/plan-cuentas/importar', [\App\Http\Controllers\App\PlanCuentasController::class, 'importar'])->name('app.contabilidad.plan-cuentas.importar');
    Route::get('/contabilidad/plan-cuentas/plantilla', [\App\Http\Controllers\App\PlanCuentasController::class, 'plantilla'])->name('app.contabilidad.plan-cuentas.plantilla');
    // FIL-E · Catálogo maestras + Bandeja
    Route::get('/catalogo/maestras', [\App\Http\Controllers\App\CatalogoMaestrasController::class, 'index'])->name('app.catalogo.maestras');
    Route::post('/catalogo/marca', [\App\Http\Controllers\App\CatalogoMaestrasController::class, 'marcaGuardar']);
    Route::delete('/catalogo/marca/{marca}', [\App\Http\Controllers\App\CatalogoMaestrasController::class, 'marcaEliminar']);
    Route::post('/catalogo/categoria', [\App\Http\Controllers\App\CatalogoMaestrasController::class, 'categoriaGuardar']);
    Route::delete('/catalogo/categoria/{categoria}', [\App\Http\Controllers\App\CatalogoMaestrasController::class, 'categoriaEliminar']);
    Route::post('/catalogo/color', [\App\Http\Controllers\App\CatalogoMaestrasController::class, 'colorGuardar']);
    Route::delete('/catalogo/color/{color}', [\App\Http\Controllers\App\CatalogoMaestrasController::class, 'colorEliminar']);
    Route::get('/bandeja-importaciones', [\App\Http\Controllers\App\BandejaImportacionesController::class, 'index'])->name('app.bandeja');

    // M10 · Gastos y reembolsos
    Route::get('/gastos', [\App\Http\Controllers\App\GastosController::class, 'index'])->name('app.gastos');
    Route::post('/gastos', [\App\Http\Controllers\App\GastosController::class, 'crear'])->name('app.gastos.crear');
    Route::post('/gastos/{gasto}/aprobar', [\App\Http\Controllers\App\GastosController::class, 'aprobar'])->name('app.gastos.aprobar');
    Route::post('/gastos/{gasto}/rechazar', [\App\Http\Controllers\App\GastosController::class, 'rechazar'])->name('app.gastos.rechazar');
    // Lo que el contador decide: contra que cuenta va el gasto y si se declara.
    Route::post('/gastos/{gasto}/contabilizar', [\App\Http\Controllers\App\GastosController::class, 'contabilizar'])->middleware('throttle:30,1')->name('app.gastos.contabilizar');
    Route::post('/gastos/{gasto}/pagado', [\App\Http\Controllers\App\GastosController::class, 'marcarPagado'])->name('app.gastos.pagado');

    // M9 · Gestión Humana
    // F1 · Requisiciones. Van primero porque son el arranque del proceso, y
    //      con su propio permiso: el líder de área entra acá sin ver el resto
    //      de Gestión Humana (salarios y hojas de vida de toda la empresa).
    Route::get('/rrhh/requisiciones', [\App\Http\Controllers\App\RequisicionesController::class, 'index'])->name('app.rrhh.requisiciones');
    Route::post('/rrhh/requisiciones', [\App\Http\Controllers\App\RequisicionesController::class, 'store'])->name('app.rrhh.requisicion.crear');
    Route::get('/rrhh/requisiciones/{requisicion}', [\App\Http\Controllers\App\RequisicionesController::class, 'show'])->name('app.rrhh.requisicion.show');
    Route::put('/rrhh/requisiciones/{requisicion}', [\App\Http\Controllers\App\RequisicionesController::class, 'update'])->name('app.rrhh.requisicion.actualizar');
    // El formato impreso · era el único de los doce sin PDF.
    Route::get('/rrhh/requisiciones/{requisicion}/pdf', [\App\Http\Controllers\App\RequisicionesController::class, 'pdf'])->name('app.rrhh.requisicion.pdf');
    Route::post('/rrhh/requisiciones/{requisicion}/enviar', [\App\Http\Controllers\App\RequisicionesController::class, 'enviar'])->name('app.rrhh.requisicion.enviar');
    Route::post('/rrhh/requisiciones/{requisicion}/aprobar', [\App\Http\Controllers\App\RequisicionesController::class, 'aprobar'])->name('app.rrhh.requisicion.aprobar');
    Route::post('/rrhh/requisiciones/{requisicion}/rechazar', [\App\Http\Controllers\App\RequisicionesController::class, 'rechazar'])->name('app.rrhh.requisicion.rechazar');
    Route::post('/rrhh/requisiciones/{requisicion}/vacante', [\App\Http\Controllers\App\RequisicionesController::class, 'abrirVacante'])->name('app.rrhh.requisicion.vacante');
    // F2 · El jefe elige de la terna desde SU pantalla, sin entrar a Gestión Humana.
    Route::post('/rrhh/candidatos/{candidato}/elegir', [\App\Http\Controllers\App\RequisicionesController::class, 'elegirDeLaTerna'])->name('app.rrhh.candidato.elegir');

    Route::get('/rrhh/vacantes', [\App\Http\Controllers\App\RrhhController::class, 'vacantesIndex'])->name('app.rrhh.vacantes');
    Route::post('/rrhh/vacantes', [\App\Http\Controllers\App\RrhhController::class, 'vacanteCrear'])->name('app.rrhh.vacante.crear');
    // Una vacante abierta lo quedaba para siempre: el enum tenía «cerrada»
    // desde el principio y no había con qué escribirla.
    Route::post('/rrhh/vacantes/{vacante}/cerrar', [\App\Http\Controllers\App\RrhhController::class, 'vacanteCerrar'])->whereNumber('vacante')->name('app.rrhh.vacante.cerrar');
    Route::post('/rrhh/vacantes/{vacante}/reabrir', [\App\Http\Controllers\App\RrhhController::class, 'vacanteReabrir'])->whereNumber('vacante')->name('app.rrhh.vacante.reabrir');
    // F2 · La vacante se abre directo en su tablero de selección: la pantalla
    //      vieja escribía etapas que ya no existen y rompía al leerlas.
    Route::get('/rrhh/vacantes/{vacante}', [\App\Http\Controllers\App\SeleccionController::class, 'tablero'])->name('app.rrhh.vacante.show');
    Route::post('/rrhh/vacantes/{vacante}/candidatos', [\App\Http\Controllers\App\SeleccionController::class, 'crear'])->name('app.rrhh.candidato.crear');
    Route::post('/rrhh/candidatos/{candidato}/mover', [\App\Http\Controllers\App\SeleccionController::class, 'mover'])->name('app.rrhh.candidato.mover');
    Route::post('/rrhh/candidatos/{candidato}/descartar', [\App\Http\Controllers\App\SeleccionController::class, 'descartar'])->name('app.rrhh.candidato.descartar');
    Route::post('/rrhh/candidatos/{candidato}/antecedentes', [\App\Http\Controllers\App\SeleccionController::class, 'antecedentes'])->name('app.rrhh.candidato.antecedentes');
    Route::post('/rrhh/candidatos/{candidato}/valorar', [\App\Http\Controllers\App\SeleccionController::class, 'valorar'])->name('app.rrhh.candidato.valorar');
    Route::get('/rrhh/candidatos/{candidato}/hoja-de-vida', [\App\Http\Controllers\App\SeleccionController::class, 'verHojaDeVida'])->name('app.rrhh.candidato.hv');

    /*
     * Las preguntas que agrega el jefe del área a SU vacante.
     *
     * Las del formato son ejemplos de lo que se puede preguntar; éstas
     * las pone quien sabe qué hay que preguntarle a alguien para este
     * cargo. No se borran: se desactivan.
     */
    Route::post('/rrhh/vacantes/{vacante}/preguntas', [\App\Http\Controllers\App\SeleccionController::class, 'agregarPregunta'])->name('app.rrhh.vacante.pregunta');
    Route::post('/rrhh/preguntas/{pregunta}/alternar', [\App\Http\Controllers\App\SeleccionController::class, 'alternarPregunta'])->name('app.rrhh.pregunta.alternar');
    // El certificado de antecedentes, por controlador y no por URL pública:
    // lleva el nombre y el documento de alguien que todavía no trabaja acá.
    Route::get('/rrhh/candidatos/{candidato}/antecedentes/soporte', [\App\Http\Controllers\App\SeleccionController::class, 'verAntecedentes'])->name('app.rrhh.candidato.antecedentes.soporte');
    Route::get('/rrhh/empleados', [\App\Http\Controllers\App\RrhhController::class, 'empleadosIndex'])->name('app.rrhh.empleados');
    Route::post('/rrhh/empleados', [\App\Http\Controllers\App\RrhhController::class, 'empleadoCrear'])->name('app.rrhh.empleado.crear');

    // F7 · «Mi espacio»: lo que el empleado ve de sí mismo.
    Route::get('/mi-espacio', [\App\Http\Controllers\App\PortalColaboradorController::class, 'miEspacio'])->name('app.miespacio');
    Route::post('/mi-espacio/asignaciones/{asignacion}/reportar', [\App\Http\Controllers\App\PortalColaboradorController::class, 'reportarNovedad'])->name('app.miespacio.reportar');
    Route::get('/mi-espacio/documentos/{documento}', [\App\Http\Controllers\App\PortalColaboradorController::class, 'miDocumento'])->name('app.miespacio.documento');
    Route::post('/rrhh/empleados/{empleado}/acceso', [\App\Http\Controllers\App\EmpleadoController::class, 'crearAcceso'])->name('app.rrhh.empleado.acceso');

    // F9 · Dotación y herramientas: qué tiene cada quien.
    Route::get('/rrhh/asignaciones', [\App\Http\Controllers\App\AsignacionesController::class, 'index'])->name('app.rrhh.asignaciones');
    Route::post('/rrhh/asignaciones', [\App\Http\Controllers\App\AsignacionesController::class, 'entregar'])->name('app.rrhh.asignacion.entregar');
    Route::post('/rrhh/asignaciones/{asignacion}/devolver', [\App\Http\Controllers\App\AsignacionesController::class, 'devolver'])->name('app.rrhh.asignacion.devolver');
    Route::post('/rrhh/reportes/{reporte}/atender', [\App\Http\Controllers\App\AsignacionesController::class, 'atenderReporte'])->name('app.rrhh.reporte.atender');

    // F11 · Los indicadores que se le presentan a la Junta Directiva.
    // Fase B · El cuadro de novedades que se le manda al contador cada mes.
    //   De acá sale el ausentismo de los indicadores: antes de esto el
    //   indicador existía pero devolvía «no disponible».
    Route::get('/rrhh/novedades', [\App\Http\Controllers\App\NovedadesController::class, 'index'])->name('app.rrhh.novedades');
    Route::post('/rrhh/novedades', [\App\Http\Controllers\App\NovedadesController::class, 'store'])->name('app.rrhh.novedad.crear');
    Route::put('/rrhh/novedades/{novedad}', [\App\Http\Controllers\App\NovedadesController::class, 'update'])->name('app.rrhh.novedad.actualizar');
    Route::delete('/rrhh/novedades/{novedad}', [\App\Http\Controllers\App\NovedadesController::class, 'destroy'])->name('app.rrhh.novedad.eliminar');
    Route::get('/rrhh/novedades/exportar', [\App\Http\Controllers\App\NovedadesController::class, 'exportar'])->name('app.rrhh.novedades.exportar');
    Route::get('/rrhh/novedades/{novedad}/soporte', [\App\Http\Controllers\App\NovedadesController::class, 'verSoporte'])->name('app.rrhh.novedad.soporte');

    Route::get('/rrhh/indicadores', [\App\Http\Controllers\App\IndicadoresRrhhController::class, 'index'])->name('app.rrhh.indicadores');
    Route::get('/rrhh/indicadores/pdf', [\App\Http\Controllers\App\IndicadoresRrhhController::class, 'pdf'])->name('app.rrhh.indicadores.pdf');
    Route::get('/rrhh/indicadores/retiros', [\App\Http\Controllers\App\IndicadoresRrhhController::class, 'retirosExcel'])->name('app.rrhh.indicadores.retiros');
    Route::post('/rrhh/empleados/{empleado}/retiro', [\App\Http\Controllers\App\IndicadoresRrhhController::class, 'registrarRetiro'])->name('app.rrhh.empleado.retiro');

    // F6 · Sacar la información: PDF para la carpeta física (que la norma
    //      exige) y CSV para abrir en Excel, masivo y de a uno.
    Route::get('/rrhh/empleados/{empleado}/pdf', [\App\Http\Controllers\App\ExportacionRrhhController::class, 'historiaLaboral'])->name('app.rrhh.empleado.pdf');
    Route::get('/rrhh/candidatos/{candidato}/pdf', [\App\Http\Controllers\App\ExportacionRrhhController::class, 'procesoCandidato'])->name('app.rrhh.candidato.pdf');
    Route::get('/rrhh/exportar/empleados', [\App\Http\Controllers\App\ExportacionRrhhController::class, 'empleadosExcel'])->name('app.rrhh.exportar.empleados');
    Route::get('/rrhh/exportar/vacantes/{vacante}/candidatos', [\App\Http\Controllers\App\ExportacionRrhhController::class, 'candidatosExcel'])->name('app.rrhh.exportar.candidatos');
    Route::get('/rrhh/exportar/requisiciones', [\App\Http\Controllers\App\ExportacionRrhhController::class, 'requisicionesExcel'])->name('app.rrhh.exportar.requisiciones');

    // F8 · La inducción con temario. Antes era un campo de texto libre que
    //      de siete personas llenó una.
    Route::post('/rrhh/empleados/{empleado}/induccion-temario', [\App\Http\Controllers\App\InduccionController::class, 'guardar'])->name('app.rrhh.induccion.guardar');
    Route::get('/rrhh/empleados/{empleado}/induccion-temario/pdf', [\App\Http\Controllers\App\InduccionController::class, 'pdf'])->name('app.rrhh.induccion.pdf');

    // F10 · La liquidación definitiva del contrato. Vive en la ficha de la
    //       persona, al lado de la entrevista de retiro y la entrega de
    //       cargo: las tres son lo que pasa cuando alguien sale.
    Route::post('/rrhh/empleados/{empleado}/liquidacion', [\App\Http\Controllers\App\LiquidacionController::class, 'calcular'])->name('app.rrhh.liquidacion.calcular');
    Route::post('/rrhh/empleados/{empleado}/liquidacion/aprobar', [\App\Http\Controllers\App\LiquidacionController::class, 'aprobar'])->name('app.rrhh.liquidacion.aprobar');
    Route::post('/rrhh/empleados/{empleado}/liquidacion/pagar', [\App\Http\Controllers\App\LiquidacionController::class, 'pagar'])->name('app.rrhh.liquidacion.pagar');
    Route::get('/rrhh/empleados/{empleado}/liquidacion/pdf', [\App\Http\Controllers\App\LiquidacionController::class, 'pdf'])->name('app.rrhh.liquidacion.pdf');

    // La bandeja de tesorería: su mano de los tres flujos. Los botones
    //   vivían en pantallas que piden , que el Contador no tiene, así
    //   que en la práctica los apretaba otro por ella.
    Route::get('/rrhh/tesoreria', [\App\Http\Controllers\App\TesoreriaRrhhController::class, 'index'])->name('app.rrhh.tesoreria');

    // Nómina · tres manos: Gestión Humana liquida, gerencia aprueba,
    //          tesorería paga. Quien calcula lo que se paga no autoriza pagarlo.
    Route::get('/rrhh/nomina', [\App\Http\Controllers\App\NominaController::class, 'index'])->name('app.rrhh.nomina');
    Route::post('/rrhh/nomina/liquidar', [\App\Http\Controllers\App\NominaController::class, 'liquidar'])->name('app.rrhh.nomina.liquidar');
    Route::post('/rrhh/nomina/{nomina}/aprobar', [\App\Http\Controllers\App\NominaController::class, 'aprobar'])->name('app.rrhh.nomina.aprobar');
    Route::post('/rrhh/nomina/{nomina}/pagar', [\App\Http\Controllers\App\NominaController::class, 'pagar'])->name('app.rrhh.nomina.pagar');
    Route::get('/rrhh/nomina/{nomina}/exportar', [\App\Http\Controllers\App\NominaController::class, 'exportar'])->name('app.rrhh.nomina.exportar');
    Route::get('/rrhh/nomina/linea/{linea}/desprendible', [\App\Http\Controllers\App\NominaController::class, 'desprendible'])->name('app.rrhh.nomina.desprendible');

    // Fase C · Las dos entrevistas del proceso: saber hacer y psicológica.
    //          El tablero movía la tarjeta de etapa sin guardar una palabra
    //          de lo que se preguntó.
    Route::post('/rrhh/candidatos/{candidato}/entrevista', [\App\Http\Controllers\App\EntrevistaCandidatoController::class, 'guardar'])->name('app.rrhh.candidato.entrevista');
    Route::get('/rrhh/entrevistas/{entrevista}/pdf', [\App\Http\Controllers\App\EntrevistaCandidatoController::class, 'pdf'])->name('app.rrhh.entrevista.pdf');

    // Fase C · Las psicotécnicas del proceso de selección. Se guarda el
    //          concepto del profesional y el informe firmado, NUNCA las
    //          respuestas (dato sensible de salud · Ley 1581/2012).
    Route::post('/rrhh/candidatos/{candidato}/psicotecnica', [\App\Http\Controllers\App\PruebaPsicotecnicaController::class, 'guardar'])->name('app.rrhh.candidato.psicotecnica');
    Route::get('/rrhh/psicotecnicas/{prueba}/informe', [\App\Http\Controllers\App\PruebaPsicotecnicaController::class, 'verInforme'])->name('app.rrhh.psicotecnica.informe');

    // Fase G · El listado maestro de formatos. El código, la versión y la
    //          fecha del recuadro de control de cada impreso, que antes
    //          estaban escritos dentro de las plantillas.
    Route::get('/rrhh/formatos', [\App\Http\Controllers\App\FormatoControladoController::class, 'index'])->name('app.rrhh.formatos');
    Route::put('/rrhh/formatos/{formato}', [\App\Http\Controllers\App\FormatoControladoController::class, 'actualizar'])->name('app.rrhh.formato.actualizar');

    // F5a · La orden de contratación que autoriza la Junta Directiva.
    //       Es el control entre «el jefe eligió» y «arranca la contratación».
    Route::get('/rrhh/ordenes', [\App\Http\Controllers\App\OrdenContratacionController::class, 'index'])->name('app.rrhh.ordenes');
    Route::post('/rrhh/candidatos/{candidato}/orden', [\App\Http\Controllers\App\OrdenContratacionController::class, 'solicitar'])->name('app.rrhh.orden.solicitar');
    // Fase D1 · completar e imprimir el formato GH-F-018.
    Route::put('/rrhh/ordenes/{orden}', [\App\Http\Controllers\App\OrdenContratacionController::class, 'actualizar'])->name('app.rrhh.orden.actualizar');
    Route::get('/rrhh/ordenes/{orden}/pdf', [\App\Http\Controllers\App\OrdenContratacionController::class, 'pdf'])->name('app.rrhh.orden.pdf');
    Route::post('/rrhh/ordenes/{orden}/autorizar', [\App\Http\Controllers\App\OrdenContratacionController::class, 'autorizar'])->name('app.rrhh.orden.autorizar');
    Route::post('/rrhh/ordenes/{orden}/negar', [\App\Http\Controllers\App\OrdenContratacionController::class, 'negar'])->name('app.rrhh.orden.negar');

    // F5b · El jefe de área y SU gente (concepto de período de prueba).
    Route::get('/rrhh/mi-equipo', [\App\Http\Controllers\App\MiEquipoController::class, 'index'])->name('app.rrhh.miequipo');
    Route::post('/rrhh/mi-equipo/{empleado}/concepto', [\App\Http\Controllers\App\MiEquipoController::class, 'conceptoDePrueba'])->name('app.rrhh.miequipo.concepto');

    // F3 · Contratación: de «lo elegimos» a «ya trabaja acá».
    Route::get('/rrhh/contrataciones', [\App\Http\Controllers\App\ContratacionController::class, 'index'])->name('app.rrhh.contrataciones');
    Route::post('/rrhh/candidatos/{candidato}/contratar', [\App\Http\Controllers\App\ContratacionController::class, 'abrir'])->name('app.rrhh.contratacion.abrir');
    Route::get('/rrhh/contrataciones/{contratacion}', [\App\Http\Controllers\App\ContratacionController::class, 'show'])->name('app.rrhh.contratacion.show');
    Route::post('/rrhh/contrataciones/{contratacion}/acuerdo', [\App\Http\Controllers\App\ContratacionController::class, 'acuerdo'])->name('app.rrhh.contratacion.acuerdo');
    Route::post('/rrhh/contrataciones/{contratacion}/examen', [\App\Http\Controllers\App\ContratacionController::class, 'examen'])->name('app.rrhh.contratacion.examen');
    // Fase D2 · la carta SST-F-001 que la persona lleva a la IPS.
    Route::get('/rrhh/contrataciones/{contratacion}/emo', [\App\Http\Controllers\App\OrdenExamenMedicoController::class, 'paraContratacion'])->name('app.rrhh.contratacion.emo');
    // Fase D3 · la carta GH-F-007 con los papeles que debe traer el aspirante.
    Route::get('/rrhh/contrataciones/{contratacion}/documentos-solicitud', [\App\Http\Controllers\App\ContratacionController::class, 'solicitudDocumentos'])->name('app.rrhh.contratacion.documentos.solicitud');
    Route::post('/rrhh/contrataciones/{contratacion}/firmar', [\App\Http\Controllers\App\ContratacionController::class, 'firmarContrato'])->name('app.rrhh.contratacion.firmar');
    Route::post('/rrhh/contrataciones/{contratacion}/afiliacion', [\App\Http\Controllers\App\ContratacionController::class, 'afiliacion'])->name('app.rrhh.contratacion.afiliacion');
    Route::post('/rrhh/contrataciones/{contratacion}/documento', [\App\Http\Controllers\App\ContratacionController::class, 'subirDocumento'])->name('app.rrhh.contratacion.documento');
    Route::post('/rrhh/contrataciones/{contratacion}/completar', [\App\Http\Controllers\App\ContratacionController::class, 'completar'])->name('app.rrhh.contratacion.completar');
    Route::post('/rrhh/contrataciones/{contratacion}/cancelar', [\App\Http\Controllers\App\ContratacionController::class, 'cancelar'])->name('app.rrhh.contratacion.cancelar');
    Route::get('/rrhh/documentos/{documento}', [\App\Http\Controllers\App\ContratacionController::class, 'verDocumento'])->name('app.rrhh.documento.ver');

    // F3 + F4 · La ficha del empleado: historia laboral, inducción y prueba.
    Route::get('/rrhh/empleados/{empleado}', [\App\Http\Controllers\App\EmpleadoController::class, 'show'])->name('app.rrhh.empleado.show');
    // Fase A · los datos laborales que pide el cuadro de novedades.
    Route::put('/rrhh/empleados/{empleado}/ficha', [\App\Http\Controllers\App\EmpleadoController::class, 'fichaLaboral'])->name('app.rrhh.empleado.ficha');
    // El periódico, el de egreso y los demás, para quien ya trabaja acá.
    Route::get('/rrhh/empleados/{empleado}/emo', [\App\Http\Controllers\App\OrdenExamenMedicoController::class, 'paraEmpleado'])->name('app.rrhh.empleado.emo');
    Route::post('/rrhh/empleados/{empleado}/induccion', [\App\Http\Controllers\App\EmpleadoController::class, 'induccion'])->name('app.rrhh.empleado.induccion');
    Route::post('/rrhh/empleados/{empleado}/prueba', [\App\Http\Controllers\App\EmpleadoController::class, 'periodoDePrueba'])->name('app.rrhh.empleado.prueba');
    Route::post('/rrhh/empleados/{empleado}/prueba/evaluar', [\App\Http\Controllers\App\EmpleadoController::class, 'evaluarPrueba'])->name('app.rrhh.empleado.prueba.evaluar');
    // Fase E · el formato GH-F-015 de una evaluación concreta.
    Route::get('/rrhh/empleados/{empleado}/prueba/{evaluacion}/pdf', [\App\Http\Controllers\App\EmpleadoController::class, 'evaluacionPruebaPdf'])->name('app.rrhh.empleado.prueba.pdf');
    // Fase F1 · entrevista de retiro.
    Route::post('/rrhh/empleados/{empleado}/entrevista-retiro', [\App\Http\Controllers\App\EntrevistaRetiroController::class, 'guardar'])->name('app.rrhh.empleado.entrevista-retiro');
    Route::get('/rrhh/empleados/{empleado}/entrevista-retiro/pdf', [\App\Http\Controllers\App\EntrevistaRetiroController::class, 'pdf'])->name('app.rrhh.empleado.entrevista-retiro.pdf');
    // Fase F2 · entrega de cargo y paz y salvo · tres áreas, tres firmas.
    Route::post('/rrhh/empleados/{empleado}/entrega-cargo', [\App\Http\Controllers\App\EntregaCargoController::class, 'guardar'])->name('app.rrhh.empleado.entrega-cargo');
    Route::post('/rrhh/empleados/{empleado}/entrega-cargo/{area}/confirmar', [\App\Http\Controllers\App\EntregaCargoController::class, 'confirmar'])->name('app.rrhh.empleado.entrega-cargo.confirmar');
    Route::get('/rrhh/empleados/{empleado}/entrega-cargo/pdf', [\App\Http\Controllers\App\EntregaCargoController::class, 'pdf'])->name('app.rrhh.empleado.entrega-cargo.pdf');
    Route::post('/rrhh/empleados/{empleado}/documento', [\App\Http\Controllers\App\EmpleadoController::class, 'subirDocumento'])->name('app.rrhh.empleado.documento');

    // LOG-J9 · Marketing (préstamos de productos a bodega)
    Route::get('/marketing', [\App\Http\Controllers\App\MarketingPrestamosController::class, 'index'])->name('app.marketing.index');
    // Marketing pide el préstamo desde su propio panel: la pantalla de
    // traslados de Inventario le responde 403 y además lista los movimientos
    // de toda la empresa, que no le corresponden.
    Route::post('/marketing/prestamo', [\App\Http\Controllers\App\MarketingPrestamosController::class, 'prestamoCrear'])
        ->middleware('throttle:30,1')->name('app.marketing.prestamo.crear');

    // M8 · Marketing
    Route::get('/marketing/parrilla', [\App\Http\Controllers\App\MarketingController::class, 'parrilla'])->name('app.marketing.parrilla');
    Route::post('/marketing/parrilla', [\App\Http\Controllers\App\MarketingController::class, 'postCrear'])->name('app.marketing.post.crear');
    Route::put('/marketing/parrilla/{post}', [\App\Http\Controllers\App\MarketingController::class, 'postActualizar'])->name('app.marketing.post.actualizar');
    Route::delete('/marketing/parrilla/{post}', [\App\Http\Controllers\App\MarketingController::class, 'postEliminar'])->name('app.marketing.post.eliminar');
    Route::get('/marketing/producto/{producto}/ficha', [\App\Http\Controllers\App\MarketingController::class, 'fichaEditar'])->name('app.marketing.ficha');
    Route::match(['put', 'post'], '/marketing/producto/{producto}/ficha', [\App\Http\Controllers\App\MarketingController::class, 'fichaGuardar'])->name('app.marketing.ficha.guardar');
    // MKT-1 a MKT-4 · publicación, piezas, tablero por contenedor y producción
    Route::post('/marketing/producto/{producto}/publicar', [\App\Http\Controllers\App\MarketingController::class, 'publicar'])->name('app.marketing.publicar');
    Route::put('/marketing/producto/{producto}/piezas', [\App\Http\Controllers\App\MarketingController::class, 'piezas'])->name('app.marketing.piezas');
    Route::get('/marketing/tablero', [\App\Http\Controllers\App\MarketingController::class, 'tablero'])->name('app.marketing.tablero');
    Route::post('/marketing/parrilla/{post}/etapa', [\App\Http\Controllers\App\MarketingController::class, 'postEtapa'])->name('app.marketing.post.etapa');
    // Tablero de lanzamiento por contenedor (TABLERO GREAT BABY.pdf, 30-oct).
    Route::get('/marketing/lanzamientos', [\App\Http\Controllers\App\MarketingLanzamientosController::class, 'index'])->name('app.marketing.lanzamientos');
    Route::post('/marketing/lanzamientos', [\App\Http\Controllers\App\MarketingLanzamientosController::class, 'crear'])->name('app.marketing.lanzamiento.crear');
    Route::get('/marketing/lanzamientos/{lanzamiento}', [\App\Http\Controllers\App\MarketingLanzamientosController::class, 'show'])->name('app.marketing.lanzamiento');
    Route::post('/marketing/lanzamientos/tarjeta/{tarjeta}/mover', [\App\Http\Controllers\App\MarketingLanzamientosController::class, 'mover'])->middleware('throttle:120,1')->name('app.marketing.lanzamiento.mover');
    Route::post('/marketing/lanzamientos/tarjeta/{tarjeta}/aprobar', [\App\Http\Controllers\App\MarketingLanzamientosController::class, 'aprobar'])->name('app.marketing.lanzamiento.aprobar');
    Route::post('/marketing/lanzamientos/tarjeta/{tarjeta}/devolver', [\App\Http\Controllers\App\MarketingLanzamientosController::class, 'devolver'])->name('app.marketing.lanzamiento.devolver');
    Route::put('/marketing/lanzamientos/tarjeta/{tarjeta}', [\App\Http\Controllers\App\MarketingLanzamientosController::class, 'actualizar'])->name('app.marketing.lanzamiento.actualizar');
    Route::post('/marketing/lanzamientos/tarjeta/{tarjeta}/comentario', [\App\Http\Controllers\App\MarketingLanzamientosController::class, 'comentar'])->middleware('throttle:60,1')->name('app.marketing.lanzamiento.comentar');
    Route::post('/marketing/lanzamientos/item/{item}', [\App\Http\Controllers\App\MarketingLanzamientosController::class, 'marcar'])->middleware('throttle:240,1')->name('app.marketing.lanzamiento.marcar');
    // Informe mensual de Marketing («Requerimientos Marketing V5», 6).
    Route::get('/marketing/informes', [\App\Http\Controllers\App\MarketingInformesController::class, 'index'])->name('app.marketing.informes');
    Route::post('/marketing/informes', [\App\Http\Controllers\App\MarketingInformesController::class, 'crear'])->name('app.marketing.informes.crear');
    Route::get('/marketing/informes/imagen/{tipo}/{id}', [\App\Http\Controllers\App\MarketingInformesController::class, 'imagen'])->whereNumber('id')->name('app.marketing.informes.imagen');
    Route::post('/marketing/informes/publicacion/{publicacion}', [\App\Http\Controllers\App\MarketingInformesController::class, 'publicacionActualizar'])->name('app.marketing.informes.publicacion.actualizar');
    Route::delete('/marketing/informes/publicacion/{publicacion}', [\App\Http\Controllers\App\MarketingInformesController::class, 'publicacionBorrar'])->name('app.marketing.informes.publicacion.borrar');
    Route::post('/marketing/informes/campana/{campana}', [\App\Http\Controllers\App\MarketingInformesController::class, 'campanaActualizar'])->name('app.marketing.informes.campana.actualizar');
    Route::delete('/marketing/informes/campana/{campana}', [\App\Http\Controllers\App\MarketingInformesController::class, 'campanaBorrar'])->name('app.marketing.informes.campana.borrar');
    Route::get('/marketing/informes/{informe}', [\App\Http\Controllers\App\MarketingInformesController::class, 'show'])->name('app.marketing.informe');
    Route::put('/marketing/informes/{informe}/metricas', [\App\Http\Controllers\App\MarketingInformesController::class, 'metricas'])->name('app.marketing.informe.metricas');
    Route::put('/marketing/informes/{informe}/resultados', [\App\Http\Controllers\App\MarketingInformesController::class, 'resultados'])->name('app.marketing.informe.resultados');
    Route::post('/marketing/informes/{informe}/erp', [\App\Http\Controllers\App\MarketingInformesController::class, 'erp'])->middleware('throttle:20,1')->name('app.marketing.informe.erp');
    Route::put('/marketing/informes/{informe}/textos', [\App\Http\Controllers\App\MarketingInformesController::class, 'textos'])->name('app.marketing.informe.textos');
    Route::post('/marketing/informes/{informe}/publicaciones', [\App\Http\Controllers\App\MarketingInformesController::class, 'publicacionCrear'])->name('app.marketing.informe.publicacion');
    Route::post('/marketing/informes/{informe}/parrilla', [\App\Http\Controllers\App\MarketingInformesController::class, 'desdeParrilla'])->name('app.marketing.informe.parrilla');
    Route::post('/marketing/informes/{informe}/campanas', [\App\Http\Controllers\App\MarketingInformesController::class, 'campanaCrear'])->name('app.marketing.informe.campana');
    Route::get('/marketing/informes/{informe}/pdf', [\App\Http\Controllers\App\MarketingInformesController::class, 'pdf'])->middleware('throttle:20,1')->name('app.marketing.informe.pdf');
    Route::post('/marketing/lanzamientos/tarjeta/{tarjeta}/adjunto', [\App\Http\Controllers\App\MarketingLanzamientosController::class, 'adjuntar'])->middleware('throttle:60,1')->name('app.marketing.lanzamiento.adjuntar');
    Route::get('/marketing/lanzamientos/adjunto/{adjunto}', [\App\Http\Controllers\App\MarketingLanzamientosController::class, 'verAdjunto'])->name('app.marketing.lanzamiento.adjunto');
    Route::post('/marketing/lanzamientos/tarjeta/{tarjeta}/vinculo', [\App\Http\Controllers\App\MarketingLanzamientosController::class, 'vincular'])->name('app.marketing.lanzamiento.vincular');
    Route::delete('/marketing/lanzamientos/vinculo/{vinculo}', [\App\Http\Controllers\App\MarketingLanzamientosController::class, 'desvincular'])->name('app.marketing.lanzamiento.desvincular');
    Route::get('/marketing/lanzamientos/tarjeta/{tarjeta}/vinculables', [\App\Http\Controllers\App\MarketingLanzamientosController::class, 'vinculables'])->middleware('throttle:120,1')->name('app.marketing.lanzamiento.vinculables');
    Route::get('/marketing/creativos', [\App\Http\Controllers\App\MarketingCreativosController::class, 'index'])->name('app.marketing.creativos');
    Route::post('/marketing/creativos', [\App\Http\Controllers\App\MarketingCreativosController::class, 'subir'])->middleware('throttle:60,1')->name('app.marketing.creativo.subir');
    Route::put('/marketing/creativos/{creativo}', [\App\Http\Controllers\App\MarketingCreativosController::class, 'actualizar'])->name('app.marketing.creativo.actualizar');
    Route::delete('/marketing/creativos/{creativo}', [\App\Http\Controllers\App\MarketingCreativosController::class, 'eliminar'])->name('app.marketing.creativo.eliminar');
    Route::get('/marketing/creativos/{creativo}/ver', [\App\Http\Controllers\App\MarketingCreativosController::class, 'ver'])->name('app.marketing.creativo.ver');
    Route::get('/marketing/creativos/{creativo}/descargar', [\App\Http\Controllers\App\MarketingCreativosController::class, 'descargar'])->name('app.marketing.creativo.descargar');

    // Tareas del equipo (3-dic-2026, «Requerimientos Marketing V5», punto 2).
    Route::get('/tareas', [\App\Http\Controllers\App\TareasController::class, 'index'])->name('app.tareas');
    Route::post('/tareas', [\App\Http\Controllers\App\TareasController::class, 'crear'])->middleware('throttle:60,1')->name('app.tareas.crear');
    Route::post('/tareas/actividad', [\App\Http\Controllers\App\TareasController::class, 'registrarActividad'])->middleware('throttle:60,1')->name('app.tareas.actividad');
    Route::get('/tareas/relacionables', [\App\Http\Controllers\App\TareasController::class, 'relacionables'])->middleware('throttle:120,1')->name('app.tareas.relacionables');
    Route::get('/tareas/adjunto/{adjunto}', [\App\Http\Controllers\App\TareasController::class, 'verAdjunto'])->name('app.tareas.adjunto');
    Route::put('/tareas/{tarea}', [\App\Http\Controllers\App\TareasController::class, 'actualizar'])->name('app.tareas.actualizar');
    Route::post('/tareas/{tarea}/mover', [\App\Http\Controllers\App\TareasController::class, 'mover'])->middleware('throttle:120,1')->name('app.tareas.mover');
    Route::post('/tareas/{tarea}/aprobar', [\App\Http\Controllers\App\TareasController::class, 'aprobar'])->name('app.tareas.aprobar');
    Route::post('/tareas/{tarea}/devolver', [\App\Http\Controllers\App\TareasController::class, 'devolver'])->name('app.tareas.devolver');
    Route::post('/tareas/{tarea}/comentario', [\App\Http\Controllers\App\TareasController::class, 'comentar'])->middleware('throttle:60,1')->name('app.tareas.comentar');
    Route::post('/tareas/{tarea}/adjunto', [\App\Http\Controllers\App\TareasController::class, 'adjuntar'])->middleware('throttle:60,1')->name('app.tareas.adjuntar');
    // Solicitudes entre áreas («Requerimientos Marketing V5», 3 y 4).
    Route::get('/solicitudes', [\App\Http\Controllers\App\SolicitudesController::class, 'index'])->name('app.solicitudes');
    Route::post('/solicitudes', [\App\Http\Controllers\App\SolicitudesController::class, 'crear'])->middleware('throttle:60,1')->name('app.solicitudes.crear');
    Route::get('/solicitudes/relacionables', [\App\Http\Controllers\App\SolicitudesController::class, 'relacionables'])->middleware('throttle:120,1')->name('app.solicitudes.relacionables');
    Route::get('/solicitudes/adjunto/{adjunto}', [\App\Http\Controllers\App\SolicitudesController::class, 'verAdjunto'])->name('app.solicitudes.adjunto');
    Route::post('/solicitudes/{solicitud}/mover', [\App\Http\Controllers\App\SolicitudesController::class, 'mover'])->middleware('throttle:120,1')->name('app.solicitudes.mover');
    Route::post('/solicitudes/{solicitud}/asignar', [\App\Http\Controllers\App\SolicitudesController::class, 'asignar'])->name('app.solicitudes.asignar');
    Route::post('/solicitudes/{solicitud}/comentario', [\App\Http\Controllers\App\SolicitudesController::class, 'comentar'])->middleware('throttle:60,1')->name('app.solicitudes.comentar');
    Route::post('/solicitudes/{solicitud}/adjunto', [\App\Http\Controllers\App\SolicitudesController::class, 'adjuntar'])->middleware('throttle:60,1')->name('app.solicitudes.adjuntar');
    Route::post('/solicitudes/{solicitud}/caracteristica', [\App\Http\Controllers\App\SolicitudesController::class, 'caracteristica'])->middleware('throttle:60,1')->name('app.solicitudes.caracteristica');
    Route::post('/solicitudes/{solicitud}/tarea', [\App\Http\Controllers\App\SolicitudesController::class, 'crearTarea'])->name('app.solicitudes.tarea');

    // M7 · Garantías
    Route::get('/garantias', [\App\Http\Controllers\App\GarantiasController::class, 'index'])->name('app.garantias.index');
    Route::get('/garantias/nueva', [\App\Http\Controllers\App\GarantiasController::class, 'form'])->name('app.garantias.nueva');
    /*
     * El buscador del formulario. Va ANTES de `/garantias/{ticket}`, que no
     * tiene restricción numérica y se comería la palabra.
     *
     * No reusa `/app/inventario/buscar-variantes`: ese está cerrado a
     * Aracely, alistador y admin de bodega, y quien atiende garantías
     * —ServicioCliente— recibía 403.
     */
    Route::get('/garantias/buscar-producto', [\App\Http\Controllers\App\GarantiasController::class, 'buscarProducto'])->middleware('throttle:60,1')->name('app.garantias.buscar-producto');
    Route::post('/garantias', [\App\Http\Controllers\App\GarantiasController::class, 'crear'])->name('app.garantias.crear');
    Route::get('/garantias/{ticket}', [\App\Http\Controllers\App\GarantiasController::class, 'show'])->where('ticket', '[0-9]+')->name('app.garantias.show');
    Route::post('/garantias/{ticket}/decidir', [\App\Http\Controllers\App\GarantiasController::class, 'decidir'])->name('app.garantias.decidir');
    Route::post('/garantias/{ticket}/reposicion', [\App\Http\Controllers\App\GarantiasController::class, 'iniciarReposicion'])->name('app.garantias.reposicion');
    Route::post('/garantias/{ticket}/cerrar', [\App\Http\Controllers\App\GarantiasController::class, 'cerrar'])->name('app.garantias.cerrar');
    /*
     * El costo va aparte del cierre a proposito: el flete llega facturado
     * semanas despues, y exigirlo para cerrar solo lograria que cierren con
     * ceros. El ticket guardaba `valor_reposicion` —lo que paga el CLIENTE, que
     * en garantia es cero— y nada de lo que le cuesta a la empresa.
     */
    Route::post('/garantias/{ticket}/costo', [\App\Http\Controllers\App\GarantiasController::class, 'cargarCosto'])->middleware('throttle:30,1')->name('app.garantias.costo');

    // Pedidos B2B (recibidos del portal)
    Route::get('/pedidos-b2b', [\App\Http\Controllers\App\PedidosB2BController::class, 'index'])->name('app.pedidos-b2b.index');
    Route::get('/pedidos-b2b/{pedido}', [\App\Http\Controllers\App\PedidosB2BController::class, 'show'])->name('app.pedidos-b2b.show');
    Route::post('/pedidos-b2b/{pedido}/aprobar', [\App\Http\Controllers\App\PedidosB2BController::class, 'aprobar'])->name('app.pedidos-b2b.aprobar');
    Route::post('/pedidos-b2b/{pedido}/rechazar', [\App\Http\Controllers\App\PedidosB2BController::class, 'rechazar'])->name('app.pedidos-b2b.rechazar');
    Route::post('/pedidos-b2b/{pedido}/facturar', [\App\Http\Controllers\App\PedidosB2BController::class, 'facturar'])->name('app.pedidos-b2b.facturar');
    Route::post('/pedidos-b2b/{pedido}/empresa', [\App\Http\Controllers\App\PedidosB2BController::class, 'cambiarEmpresa'])->name('app.pedidos-b2b.empresa');
    // De qué bodega sale. El aviso de «asignale una bodega» mandaba a hacer
    // algo que la pantalla no permitía; acá está la puerta.
    Route::post('/pedidos-b2b/{pedido}/bodega', [\App\Http\Controllers\App\PedidosB2BController::class, 'cambiarBodega'])->middleware('throttle:30,1')->name('app.pedidos-b2b.bodega');
    // LOG-J7 · gate duro: no se despacha sin factura (raíz inventario negativo que reportó Don Jorge).
    Route::post('/pedidos-b2b/{pedido}/despachar', [\App\Http\Controllers\App\PedidosB2BController::class, 'despachar'])->middleware('throttle:30,1')->name('app.pedidos-b2b.despachar');

    // LOG-J5 · Cola Don Jorge · reemplaza el Excel manual de alistamiento.
    // Seguimiento de guías · dónde está lo que ya salió de bodega.
    /*
     * De qué bodega sale cada ciudad.
     *
     * La tabla existe desde octubre y nunca tuvo pantalla, así que estaba
     * vacía: todo pedido nacía sin bodega de origen, no se le apartaba
     * mercancía y la cola de bodega nunca lo veía. Va al lado de la cola, que
     * es la que se arregla con ella.
     */
    // El index corre dos agregados sobre contactos y pedidos; se le pone el
    // mismo techo que a la pantalla hermana del catálogo.
    Route::get('/logistica/reglas-ruteo', [\App\Http\Controllers\App\ReglasRuteoController::class, 'index'])->middleware('throttle:60,1')->name('app.ruteo.index');
    Route::post('/logistica/reglas-ruteo', [\App\Http\Controllers\App\ReglasRuteoController::class, 'guardar'])->middleware('throttle:30,1')->name('app.ruteo.guardar');
    Route::post('/logistica/reglas-ruteo/{regla}/alternar', [\App\Http\Controllers\App\ReglasRuteoController::class, 'alternar'])->middleware('throttle:30,1')->name('app.ruteo.alternar');
    Route::delete('/logistica/reglas-ruteo/{regla}', [\App\Http\Controllers\App\ReglasRuteoController::class, 'eliminar'])->middleware('throttle:30,1')->name('app.ruteo.eliminar');

    Route::get('/logistica/guias', [\App\Http\Controllers\App\SeguimientoGuiasController::class, 'index'])->name('app.guias.index');
    Route::post('/logistica/guias/{pedido}/entregar', [\App\Http\Controllers\App\SeguimientoGuiasController::class, 'entregar'])->middleware('throttle:60,1')->name('app.guias.entregar');
    Route::get('/logistica/cola-jorge', [\App\Http\Controllers\App\ColaJorgeController::class, 'index'])->name('app.cola-jorge.index');
    Route::post('/logistica/cola-jorge/{pedido}/asignar', [\App\Http\Controllers\App\ColaJorgeController::class, 'asignar'])->middleware('throttle:60,1')->name('app.cola-jorge.asignar');
    Route::post('/logistica/cola-jorge/{pedido}/iniciar', [\App\Http\Controllers\App\ColaJorgeController::class, 'iniciar'])->middleware('throttle:60,1')->name('app.cola-jorge.iniciar');
    Route::post('/logistica/cola-jorge/{pedido}/finalizar', [\App\Http\Controllers\App\ColaJorgeController::class, 'finalizar'])->middleware('throttle:60,1')->name('app.cola-jorge.finalizar');
    // LOG-J5-fix · resolver novedad del alistamiento (gerencia/admin de bodega).
    // Traer de Exhibición lo que falta para completar un pedido. Es el único
    // traslado que un alistador puede hacer sin el permiso `traslados`, y
    // está acotado a los dos extremos: ver surtirDesdeRespaldo().
    Route::post('/logistica/cola-jorge/{pedido}/surtir', [\App\Http\Controllers\App\ColaJorgeController::class, 'surtirDesdeRespaldo'])->middleware('throttle:60,1')->name('app.cola-jorge.surtir');
    Route::post('/logistica/cola-jorge/{pedido}/resolver-novedad', [\App\Http\Controllers\App\ColaJorgeController::class, 'resolverNovedad'])->middleware('throttle:30,1')->name('app.cola-jorge.resolver-novedad');
    // LOG-J6 · hoja de picking imprimible con Rack · Sección · Nivel.
    // La oleada va ANTES de la ruta con {pedido}: si fuera despues, Laravel
    // tomaria «oleada» como el id del pedido y respondaria 404.
    Route::get('/logistica/cola-jorge/oleada', [\App\Http\Controllers\App\ColaJorgeController::class, 'oleada'])->name('app.cola-jorge.oleada');
    Route::get('/logistica/cola-jorge/{pedido}/picking', [\App\Http\Controllers\App\ColaJorgeController::class, 'imprimir'])->name('app.cola-jorge.picking');

    /*
     * Devoluciones del cliente · entran al almacén 08 y se revisan al día
     * siguiente (procedimiento del área, 23-nov-2026).
     *
     * Las dos rutas de búsqueda van ANTES de la que lleva {devolucion}: si
     * fueran después, Laravel tomaría «clientes» como el id y respondería 404.
     */
    Route::get('/logistica/devoluciones-cliente', [\App\Http\Controllers\App\DevolucionClienteController::class, 'index'])->name('app.devoluciones-cliente');
    Route::get('/logistica/devoluciones-cliente/nueva', [\App\Http\Controllers\App\DevolucionClienteController::class, 'crear'])->name('app.devoluciones-cliente.crear');
    Route::get('/logistica/devoluciones-cliente/clientes', [\App\Http\Controllers\App\DevolucionClienteController::class, 'clientes'])->name('app.devoluciones-cliente.clientes');
    Route::get('/logistica/devoluciones-cliente/pedidos', [\App\Http\Controllers\App\DevolucionClienteController::class, 'pedidosDelCliente'])->name('app.devoluciones-cliente.pedidos');
    Route::post('/logistica/devoluciones-cliente', [\App\Http\Controllers\App\DevolucionClienteController::class, 'guardar'])->name('app.devoluciones-cliente.guardar');
    Route::get('/logistica/devoluciones-cliente/{devolucion}', [\App\Http\Controllers\App\DevolucionClienteController::class, 'show'])->name('app.devoluciones-cliente.show');
    Route::post('/logistica/devoluciones-cliente/{devolucion}/items', [\App\Http\Controllers\App\DevolucionClienteController::class, 'itemGuardar'])->name('app.devoluciones-cliente.item');
    Route::delete('/logistica/devoluciones-cliente/{devolucion}/items/{item}', [\App\Http\Controllers\App\DevolucionClienteController::class, 'itemEliminar'])->name('app.devoluciones-cliente.item-eliminar');
    Route::post('/logistica/devoluciones-cliente/{devolucion}/confirmar', [\App\Http\Controllers\App\DevolucionClienteController::class, 'confirmar'])->name('app.devoluciones-cliente.confirmar');
    Route::post('/logistica/devoluciones-cliente/{devolucion}/revisada', [\App\Http\Controllers\App\DevolucionClienteController::class, 'marcarRevisada'])->name('app.devoluciones-cliente.revisada');
    Route::delete('/logistica/devoluciones-cliente/{devolucion}', [\App\Http\Controllers\App\DevolucionClienteController::class, 'descartar'])->name('app.devoluciones-cliente.descartar');

    // LOG-J1 + Miracle port · Panel de Gestión Comercial del Vendedor.
    Route::get('/vendedor', [\App\Http\Controllers\App\VendedorPedidoController::class, 'index'])->name('app.vendedor.index');
    Route::get('/vendedor/ventas-por-cliente', [\App\Http\Controllers\App\VendedorPedidoController::class, 'ventasPorCliente'])->name('app.vendedor.ventas-por-cliente');
    Route::get('/vendedor/contado-credito', [\App\Http\Controllers\App\VendedorPedidoController::class, 'contadoCredito'])->name('app.vendedor.contado-credito');
    Route::get('/vendedor/seguimiento', [\App\Http\Controllers\App\VendedorPedidoController::class, 'seguimiento'])->name('app.vendedor.seguimiento');
    /*
     * Cotizaciones. El ERP solo sabia levantar pedidos, y un cliente B2B casi
     * nunca compra en la primera conversacion: pide precios, compara y vuelve a
     * la semana. Ese paso se hacia por WhatsApp y se transcribia a mano.
     *
     * La cotizacion se ARMA en la pantalla del vendedor (misma ruta de pedido
     * nuevo, otro boton): el carrito y los precios son los mismos, lo unico que
     * cambia es a donde va.
     */
    /*
     * Metas del equipo comercial. El panel del vendedor mostraba lo vendido y
     * nada contra que compararlo: «$4.120.000 este mes» no dice si va bien o
     * mal, y el vendedor se enteraba en la reunion de fin de mes.
     *
     * Van ANTES de `/vendedor/{...}` no haria falta, pero quedan juntas con lo
     * comercial a proposito. Ponerlas es de Gerencia; verlas, de cada quien.
     */
    Route::get('/vendedor/metas', [\App\Http\Controllers\App\MetasVendedorController::class, 'index'])->name('app.vendedor.metas');
    Route::post('/vendedor/metas', [\App\Http\Controllers\App\MetasVendedorController::class, 'guardar'])->middleware('throttle:30,1');
    Route::post('/vendedor/metas/copiar', [\App\Http\Controllers\App\MetasVendedorController::class, 'copiarDelMesAnterior'])->middleware('throttle:20,1');

    Route::get('/cotizaciones', [\App\Http\Controllers\App\CotizacionesController::class, 'index'])->name('app.cotizaciones.index');
    Route::get('/cotizaciones/{cotizacion}', [\App\Http\Controllers\App\CotizacionesController::class, 'show'])->name('app.cotizaciones.show');
    Route::post('/cotizaciones/{cotizacion}/enviar', [\App\Http\Controllers\App\CotizacionesController::class, 'enviar'])->middleware('throttle:30,1');
    Route::post('/cotizaciones/{cotizacion}/responder', [\App\Http\Controllers\App\CotizacionesController::class, 'responder'])->middleware('throttle:30,1');
    Route::post('/cotizaciones/{cotizacion}/convertir', [\App\Http\Controllers\App\CotizacionesController::class, 'convertir'])->middleware('throttle:20,1');

    Route::get('/vendedor/pedido-nuevo/{contactoId}', [\App\Http\Controllers\App\VendedorPedidoController::class, 'nuevo'])->name('app.vendedor.nuevo');
    Route::post('/vendedor/cotizacion-nueva/{contactoId}', [\App\Http\Controllers\App\CotizacionesController::class, 'crear'])->middleware('throttle:30,1')->name('app.vendedor.cotizar');
    Route::post('/vendedor/pedido-nuevo/{contactoId}', [\App\Http\Controllers\App\VendedorPedidoController::class, 'confirmar'])->middleware('throttle:30,1')->name('app.vendedor.confirmar');

    // CRM
    Route::get('/crm', [\App\Http\Controllers\App\CrmController::class, 'index'])->name('app.crm.index');
    Route::post('/crm/interaccion', [\App\Http\Controllers\App\CrmController::class, 'crearInteraccion'])->name('app.crm.interaccion.crear');
    Route::post('/crm/segmentar', [\App\Http\Controllers\App\CrmController::class, 'segmentarAhora'])->name('app.crm.segmentar');
    // Re-audit SEG A3 · rate-limit anti-enumeración.
    Route::get('/api/contactos/buscar', [\App\Http\Controllers\App\ContactosController::class, 'buscarApi'])
        ->middleware('throttle:60,1')->name('app.contactos.buscar');

    // Estación de Empaque (escaneo con throttle generoso — pistola dispara ~30/min real)
    Route::get('/estacion-empaque', [\App\Http\Controllers\App\EstacionEmpaqueController::class, 'index'])->name('app.estacion');
    Route::middleware('throttle:120,1')->group(function () {
        Route::post('/estacion-empaque/escanear', [\App\Http\Controllers\App\EstacionEmpaqueController::class, 'escanear'])->name('app.estacion.escanear');
        Route::post('/estacion-empaque/foto', [\App\Http\Controllers\App\EstacionEmpaqueController::class, 'guardarFoto'])->name('app.estacion.foto');
        Route::post('/estacion-empaque/confirmar', [\App\Http\Controllers\App\EstacionEmpaqueController::class, 'confirmar'])->name('app.estacion.confirmar');
        Route::post('/estacion-empaque/guia', [\App\Http\Controllers\App\EstacionEmpaqueController::class, 'guia'])->name('app.estacion.guia');
        Route::post('/estacion-empaque/cancelar', [\App\Http\Controllers\App\EstacionEmpaqueController::class, 'cancelar'])->name('app.estacion.cancelar');
    });
});
Route::post('/logout', [\App\Http\Controllers\App\AuthController::class, 'logout'])->middleware(['web', 'auth']);

// ============================================================
// PORTAL B2B · Clientes con guard 'cliente' bajo /portal
// ============================================================
Route::middleware(['web', 'guest:cliente'])->prefix('portal')->group(function () {
    Route::get('/login', [\App\Http\Controllers\Portal\PortalAuthController::class, 'showLogin'])->name('portal.login');
    // Re-audit SEG A2 · dos throttles combinados:
    //   - throttle:portal-login → 5 intentos por (IP + email documento) por minuto
    //   - throttle:portal-login-ip → 15 intentos por IP por 10 min (defensa distribuida)
    Route::post('/login', [\App\Http\Controllers\Portal\PortalAuthController::class, 'login'])
        ->middleware(['throttle:portal-login', 'throttle:portal-login-ip']);

    // H3 · reset password del portal (3 pasos: solicitar → form → submit).
    // Throttle: 5 solicitudes por hora por IP (anti-spam / anti-enumeración).
    Route::post('/password/olvide', [\App\Http\Controllers\Portal\PortalAuthController::class, 'olvidePassword'])
        ->middleware('throttle:5,60')->name('portal.password.olvide');
    Route::get('/password/reset', [\App\Http\Controllers\Portal\PortalAuthController::class, 'resetForm'])
        ->middleware('signed')->name('portal.password.reset.form');
    Route::post('/password/reset', [\App\Http\Controllers\Portal\PortalAuthController::class, 'resetSubmit'])
        ->middleware('throttle:10,60')->name('portal.password.reset.submit');
});

Route::middleware(['web', 'auth:cliente'])->prefix('portal')->group(function () {
    Route::get('/', \App\Http\Controllers\Portal\PortalHomeController::class)->name('portal.home');
    Route::post('/logout', [\App\Http\Controllers\Portal\PortalAuthController::class, 'logout'])->name('portal.logout');

    // Catálogo con precios del cliente
    Route::get('/catalogo', [\App\Http\Controllers\Portal\PortalCatalogoController::class, 'index'])->name('portal.catalogo');
    Route::get('/producto/{producto}', [\App\Http\Controllers\Portal\PortalCatalogoController::class, 'show'])->name('portal.producto');

    // Pedidos B2B
    Route::get('/carrito', [\App\Http\Controllers\Portal\PortalCarritoController::class, 'index'])->name('portal.carrito');
    Route::post('/carrito/confirmar', [\App\Http\Controllers\Portal\PortalCarritoController::class, 'confirmar'])
        ->middleware('throttle:15,1') // QA-D Bloque2: evita spam de pedidos
        ->name('portal.carrito.confirmar');
    Route::get('/pedidos', [\App\Http\Controllers\Portal\PortalPedidosController::class, 'index'])->name('portal.pedidos');
    Route::get('/pedidos/{pedido}', [\App\Http\Controllers\Portal\PortalPedidosController::class, 'show'])->name('portal.pedidos.show');

    // Facturas del cliente
    Route::get('/facturas', [\App\Http\Controllers\Portal\PortalFacturasController::class, 'index'])->name('portal.facturas');
    // H2 · detalle de factura (items + pagos + saldo) para el portal.
    Route::get('/facturas/{factura}', [\App\Http\Controllers\Portal\PortalFacturasController::class, 'show'])->name('portal.facturas.show');
    // Re-audit UX#1 · descarga PDF de la factura desde el portal.
    Route::get('/factura/{factura}/pdf', [\App\Http\Controllers\Portal\PortalFacturasController::class, 'pdf'])
        ->middleware('throttle:30,1')
        ->name('portal.factura.pdf');
});


// Fallback para middleware auth que redirige a route('login') → mandamos al
//   ÚNICO login real (Vue en /app/login). El login de Filament fue borrado
//   para no tener dos puertas de entrada que confundían al equipo.
Route::get('/login', fn () => redirect('/app/login'))->name('login');

// Fix Livewire assets con hash bajo PHP built-in server (dev)
Route::get('/livewire-{hash}/livewire.js', function () {
    return response()->file(public_path('vendor/livewire/livewire.js'), ['Content-Type' => 'application/javascript']);
})->where('hash', '.*');
Route::get('/livewire-{hash}/livewire.min.js.map', function () {
    return response()->file(public_path('vendor/livewire/livewire.js.map'), ['Content-Type' => 'application/json']);
})->where('hash', '.*');

// Auto-login DEV — entra como el usuario 1 sin contraseña.
//
// Las guardas de antes (`APP_ENV=local` + `APP_DEBUG=true` + REMOTE_ADDR local)
// no alcanzaban para subir esto a un servidor:
//   · el `.env` del repo trae APP_ENV=local y APP_DEBUG=true, así que copiarlo
//     al servidor ya pasaba dos de las tres;
//   · detrás de nginx→php-fpm el REMOTE_ADDR es 127.0.0.1 (el proxy, no el
//     visitante), así que la tercera fallaba ABIERTA: admin gratis para
//     cualquiera que supiera la URL.
//
// Ahora pide dos cosas que un servidor real no tiene:
//   1. `DEV_LOGIN=true` explícito, que NO está en `.env.example` ni en el
//      `.env` del repo: hay que escribirlo a mano con intención.
//   2. Que el dominio con que se entra sea local. El Host lo pone el navegador,
//      no el proxy, así que `erp.greatbaby.com` nunca pasa aunque el
//      REMOTE_ADDR sea 127.0.0.1.
if (app()->environment('local') && config('app.debug') === true && env('DEV_LOGIN') === true) {
    Route::get('/dev-login', function (\Illuminate\Http\Request $r) {
        $host = strtolower((string) $r->getHost());
        $esHostLocal = in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true)
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.test');
        abort_unless($esHostLocal, 403, 'dev-login solo desde un dominio local.');

        // REMOTE_ADDR directo (bypasea cualquier TrustProxies que respete
        // X-Forwarded-For). Se mantiene como cinturón además del Host.
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        abort_unless(in_array($ip, ['127.0.0.1', '::1'], true), 403, 'dev-login solo desde localhost');

        \Illuminate\Support\Facades\Auth::loginUsingId(1);

        return redirect('/admin');
    });
}

// Modo TV: pantalla de bodega (fullscreen, auto-refresh). REQUIERE auth ahora.
Route::get('/tv/empaque', [\App\Http\Controllers\Dropi\ModoTvController::class, 'empaque'])
    ->middleware(['web', 'auth'])
    ->name('tv.empaque');

// Foto de empaque (privada): sólo Aracely / Alistador con sesión.
Route::get('/empaques/foto/{registro}', [\App\Http\Controllers\Dropi\EmpaqueFotoController::class, 'ver'])
    ->middleware(['web', 'auth'])
    ->name('empaques.foto');

// Portal público: descarga de factura por token — rate-limit contra abuso.
Route::get('/factura/publica/{token}', [FacturaPdfController::class, 'publica'])
    ->middleware(['web', 'throttle:20,1'])
    ->where('token', '[A-Za-z0-9]+')
    ->name('cartera.factura.publica');

Route::middleware(['web', 'auth'])->group(function () {
    // P5 · manifiesto + plantilla productos: sólo equipo administrativo (Aracely/Gerencia).
    Route::middleware([\App\Http\Middleware\SoloAracely::class])->group(function () {
        Route::get('/dropi/manifiesto/{corte}', [ManifiestoController::class, 'descargar'])
            ->name('dropi.manifiesto.descargar');
        Route::get('/dropi/plantilla/productos', [PlantillaImportProductosController::class, 'descargar'])
            ->name('dropi.plantilla.productos');
    });

    // Recolección del corte en PDF: sin datos del comprador, así que la baja
    //   quien entra a la Vista del Alistador (el controlador lo verifica).
    Route::get('/dropi/recoleccion/{corte}/pdf', [\App\Http\Controllers\Dropi\RecoleccionPdfController::class, 'descargar'])
        ->name('dropi.recoleccion.pdf');

    // Catálogo para clientes que no son dropshippers (2-dic-2026): PDF con precio
    //   sugerido y ZIP de fotos; el controlador verifica «Mis productos en Dropi».
    Route::get('/dropi/catalogo-clientes/pdf', [\App\Http\Controllers\Dropi\CatalogoClientesController::class, 'pdf'])
        ->middleware('throttle:20,1')->name('dropi.catalogo-clientes.pdf');
    Route::get('/dropi/catalogo-clientes/fotos', [\App\Http\Controllers\Dropi\CatalogoClientesController::class, 'fotos'])
        ->middleware('throttle:10,1')->name('dropi.catalogo-clientes.fotos');

    // Una parte del PDF de un lote de «Imprimir guías» (24-nov-2026: son 300 a
    //   800 paquetes, el PDF se arma en segundo plano y sale en partes de 200).
    Route::get('/dropi/guias/lote/{lote}/parte/{parte}', [\App\Http\Controllers\Dropi\GuiasDropiController::class, 'parte'])
        ->whereNumber('parte')
        ->middleware('throttle:30,1')
        ->name('dropi.guias.parte');

    // Varias guías escogidas en un solo PDF, desde «Lo que no salió del corte» (3-dic-2026).
    Route::get('/dropi/guias/varias', \App\Http\Controllers\Dropi\GuiasVariasController::class)
        ->middleware('throttle:20,1')
        ->name('dropi.guias.varias');

    // La foto de un producto de Dropi, reducida y guardada en el ERP (3-dic-2026, FotosDropi).
    Route::get('/dropi/foto/{dropiId}', \App\Http\Controllers\Dropi\FotoProductoController::class)
        ->whereNumber('dropiId')
        ->name('dropi.foto');

    // El sticker de la guía de un pedido desde el ERP, para imprimirlo en la
    //   estación de empaque sin abrir pestañas (25-nov-2026).
    Route::get('/dropi/pedido/{pedido}/sticker', \App\Http\Controllers\Dropi\StickerPedidoController::class)
        ->middleware('throttle:120,1')
        ->name('dropi.pedido.sticker');

    // PDF / Excel de un manifiesto de Dropi guardado en el ERP (24-nov-2026).
    Route::get('/dropi/manifiestos/{manifiesto}/{tipo}', \App\Http\Controllers\Dropi\ManifiestoDropiArchivoController::class)
        ->where('tipo', 'pdf|excel')
        ->name('dropi.manifiestos.archivo');

    // Pedidos del corte en PDF (todos o `?pedido=ID`), abierto o cerrado. El
    //   controlador pide Cortes Dropi + Pedidos Dropi: trae nombres de clientes.
    Route::get('/dropi/corte/{corte}/pedidos/pdf', [\App\Http\Controllers\Dropi\PedidosCortePdfController::class, 'descargar'])
        ->name('dropi.corte.pedidos.pdf');

    // P9 · escáner con throttle para evitar despacho masivo o enumeración de guías.
    Route::post('/dropi/escaner/analizar', [EscanerController::class, 'analizar'])
        ->middleware('throttle:60,1')->name('dropi.escaner.analizar');
    Route::post('/dropi/escaner/despachar', [EscanerController::class, 'despachar'])
        ->middleware('throttle:30,1')->name('dropi.escaner.despachar');
    // 4.6 · escanear guía → facturar el pedido despachado que quedó sin factura.
    Route::post('/dropi/escaner/facturar', [EscanerController::class, 'facturar'])
        ->middleware('throttle:30,1')->name('dropi.escaner.facturar');

    // Re-audit SEG C1 · rate-limit para bloquear enumeración de estados de cuenta.
    Route::get('/cartera/estado-cuenta/{contacto}', [EstadoCuentaController::class, 'pdf'])
        ->middleware('throttle:20,1')
        ->name('cartera.estado-cuenta');
    Route::get('/cartera/plantilla/contactos', [PlantillaContactosController::class, 'descargar'])
        ->name('cartera.plantilla.contactos');
    Route::get('/cartera/factura/{factura}/pdf', [FacturaPdfController::class, 'pdf'])
        ->name('cartera.factura.pdf');
    Route::get('/cartera/pago/{pago}/comprobante/{i}', [\App\Http\Controllers\Cartera\PagoComprobanteController::class, 'ver'])
        ->whereNumber('i')->name('cartera.pago.comprobante');
    Route::get('/gastos/{gasto}/soporte/{i}', [\App\Http\Controllers\App\GastoSoporteController::class, 'ver'])
        ->whereNumber('i')->name('gastos.soporte');
    // El gasto en una hoja para imprimir (16-dic-2026).
    Route::get('/dropi/gastos/{gasto}/pdf', \App\Http\Controllers\Dropi\GastoPdfController::class)->middleware('throttle:60,1')->name('dropi.gasto.pdf');

    Route::get('/catalogo/variante/{variante}/qr', [CodigoBarrasController::class, 'qr'])->name('catalogo.variante.qr');
    Route::get('/catalogo/variante/{variante}/barcode', [CodigoBarrasController::class, 'barcode'])->name('catalogo.variante.barcode');
    Route::get('/catalogo/variante/{variante}/etiqueta', [CodigoBarrasController::class, 'etiqueta'])->name('catalogo.variante.etiqueta');
    Route::get('/catalogo/etiquetas-lote', [EtiquetasMasivasController::class, 'pdf'])->name('catalogo.etiquetas.lote');
    Route::get('/catalogo/etiquetas-opciones/{producto}', [EtiquetasMasivasController::class, 'opciones'])
        ->whereNumber('producto')->name('catalogo.etiquetas.opciones');
    Route::get('/catalogo/etiquetas-dropi/{dropiId}', [EtiquetasMasivasController::class, 'dropi'])
        ->whereNumber('dropiId')->middleware('throttle:30,1')->name('catalogo.etiquetas.dropi');

    // PDF de Compras: los abre quien tiene la sección de esa pantalla, que ya ve esos costos.
    // Cada controlador lo revisa (fix auditor #19: antes los veía cualquier autenticado).
    // Re-audit M2 R3 PATRÓN R (SEG-A6) · throttle en PDFs (DomPDF es CPU-heavy).
    Route::get('/compras/orden/{orden}/pdf', [OrdenCompraPdfController::class, 'pdf'])->middleware('throttle:20,1')->name('compras.orden.pdf');
    Route::get('/compras/orden/{orden}/preliquidacion/pdf', [OrdenCompraPdfController::class, 'preliquidacion'])->middleware('throttle:20,1')->name('compras.orden.preliquidacion.pdf');
    Route::get('/compras/recepcion/{recepcion}/pdf', [RecepcionPdfController::class, 'pdf'])->middleware('throttle:20,1')->name('compras.recepcion.pdf');
    Route::get('/compras/importacion/{importacion}/pdf', [ImportacionPdfController::class, 'pdf'])->middleware('throttle:20,1')->name('compras.importacion.pdf');
    // «Lo que no salió del corte» (1-dic-2026): para pasárselo a Aracely.
    Route::get('/dropi/no-salio/{corte}/pdf', [\App\Http\Controllers\Dropi\NoSalioDelCortePdfController::class, 'pdf'])->whereNumber('corte')->middleware('throttle:20,1')->name('dropi.no-salio.pdf');
    Route::get('/dropi/no-salio/{corte}/excel', [\App\Http\Controllers\Dropi\NoSalioDelCortePdfController::class, 'excel'])->whereNumber('corte')->middleware('throttle:20,1')->name('dropi.no-salio.excel');
    Route::get('/dropi/sin-despachar/pdf', \App\Http\Controllers\Dropi\GuiasSinDespacharPdfController::class)->middleware('throttle:20,1')->name('dropi.sin-despachar.pdf');
    Route::get('/dropi/sin-despachar/excel', \App\Http\Controllers\Dropi\GuiasSinDespacharExcelController::class)->middleware('throttle:20,1')->name('dropi.sin-despachar.excel');
    // Estación de empaque (1-dic-2026): al cerrar la pestaña, el pedido abierto queda libre.
    Route::post('/dropi/empaque/soltar', \App\Http\Controllers\Dropi\SoltarEmpaqueController::class)->middleware('throttle:60,1')->name('dropi.empaque.soltar');
    // La fila de empaque en PDF, en el orden en que van a salir (9-dic-2026, la señora Lahida).
    Route::get('/dropi/empaque/fila/pdf', \App\Http\Controllers\Dropi\FilaEmpaquePdfController::class)->middleware('throttle:20,1')->name('dropi.empaque.fila.pdf');
    // Ventas directas del e-commerce (1-dic-2026): la cotización o el pedido para el cliente.
    Route::get('/dropi/venta-directa/{venta}/pdf', [\App\Http\Controllers\Dropi\VentaDirectaPdfController::class, 'pdf'])->middleware('throttle:20,1')->name('dropi.venta-directa.pdf');

    // Compras: sólo Aracely/Gerencia
    Route::middleware(['auth', \App\Http\Middleware\SoloAracely::class])->group(function () {
        Route::get('/compras/plantilla/oc', [PlantillaImportOCController::class, 'descargar'])->name('compras.plantilla.oc');
        Route::post('/compras/import/oc', [ImportOCController::class, 'importar'])->middleware('throttle:10,1')->name('compras.import.oc');
    });
});
