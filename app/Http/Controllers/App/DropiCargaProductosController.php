<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Modules\Dropi\Actions\EjecutarOperacionDropi;
use App\Modules\Dropi\Clients\DropiWebClient;
use App\Modules\Dropi\Models\DropiCargaOperacion as Op;
use App\Modules\Dropi\Models\DropiCargaProducto as Carga;
use App\Modules\Dropi\Services\LeerExcelProductosDropi;
use App\Modules\Dropi\Services\PlanificarCargaDropi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Crear productos y cargar su stock en Dropi desde el ERP, por Excel o de a
 * uno. Reemplaza las plantillas «Carga masiva» / «Actualización masiva» de
 * Dropi, que fallaban sin decir qué fila ni por qué.
 *
 * Flujo: subir Excel (o elegir un producto) → vista previa editable →
 * confirmar → la pantalla procesa por tandas (cada operación se verifica
 * releyendo Dropi) → resultado fila por fila. Por tandas y no en una cola
 * porque en Hostinger el worker solo atiende la cola de SIIGO; si se cierra la
 * página, al volver sigue donde iba.
 */
class DropiCargaProductosController extends Controller implements HasMiddleware
{
    /** Tope de productos por llamada a procesar(); el corte real es por tiempo. */
    private const TANDA_MAX = 10;

    private const SEGUNDOS_POR_TANDA = 10;

    public static function middleware(): array
    {
        return [
            new Middleware(function (Request $r, \Closure $next) {
                abort_unless($r->user()?->puede('dropi_productos'), 403, 'No tienes permiso para cambiar productos en Dropi.');

                return $next($r);
            }),
        ];
    }

    public function __construct(
        protected DropiWebClient $dropi,
        protected PlanificarCargaDropi $planificador,
    ) {}

    public function index(): Response
    {
        return Inertia::render('Dropi/CargaProductos/Index', [
            'cargas' => Carga::query()->with('user:id,name')->withCount([
                'operaciones',
                'operaciones as ok_count' => fn ($q) => $q->where('estado', Op::OK),
                'operaciones as error_count' => fn ($q) => $q->where('estado', Op::ERROR),
            ])->latest('id')->limit(30)->get()->map(fn (Carga $c) => [
                'id' => $c->id,
                'numero' => $c->numero,
                'origen' => $c->origen,
                'archivo' => $c->archivo_nombre,
                'concepto' => $c->concepto,
                'estado' => $c->estado,
                'operaciones' => $c->operaciones_count,
                'ok' => $c->ok_count,
                'errores' => $c->error_count,
                'usuario' => $c->user?->name,
                'fecha' => $c->created_at?->timezone('America/Bogota')->format('d/m/Y H:i'),
            ]),
        ]);
    }

    /** Sube el Excel del cliente, lo cruza con el catálogo vivo y deja el borrador. */
    public function previsualizar(Request $request, LeerExcelProductosDropi $lector): RedirectResponse
    {
        $data = $request->validate([
            'archivo' => ['required', 'file', 'max:10240', function ($attr, $file, $fail) {
                if (! in_array(strtolower($file->getClientOriginalExtension()), ['xls', 'xlsx'], true)) {
                    $fail('El archivo debe ser .xls o .xlsx.');
                }
            }],
            'modo' => ['required', Rule::in(['reemplazar', 'sumar'])],
            'concepto' => ['required', 'string', 'min:5', 'max:100'],
        ], [], ['concepto' => 'concepto']);

        try {
            $filas = $lector->leer($data['archivo']->getRealPath());
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['archivo' => $e->getMessage()]);
        }

        // No se lee Dropi aquí (~1 min con todo el catálogo, y en Hostinger la
        // petición se corta): la carga queda «leyendo» y la pantalla pide el
        // catálogo de a una página (leer()).
        $carga = $this->nuevaCarga('excel', $data['concepto'], $data['modo'], $data['archivo']->getClientOriginalName(), [], [
            'estado' => Carga::LEYENDO,
            'filas_excel' => $filas,
            'lectura' => ['privados' => false, 'inicio' => 0, 'leidos' => 0],
        ]);

        return redirect()->route('app.dropi.carga-productos.show', $carga);
    }

    /**
     * La plantilla para crear y cargar productos en Dropi (4-dic-2026): como la
     * carga masiva de Dropi, pero la que este ERP sabe leer. La primera hoja va
     * vacía (es la que se sube); los ejemplos y las categorías, en hojas aparte.
     */
    public function plantilla(): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $libro = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $hoja = $libro->getActiveSheet()->setTitle('Productos');
        $hoja->fromArray(LeerExcelProductosDropi::PLANTILLA, null, 'A1');
        $hoja->getStyle('A1:N1')->getFont()->setBold(true);
        $hoja->freezePane('A2');
        foreach (range('A', 'N') as $col) {
            $hoja->getColumnDimension($col)->setWidth(in_array($col, ['B', 'C'], true) ? 32 : 16);
        }

        // La guía en palabras sencillas (4-dic-2026, Samuel: «que sea muy fácil de
        //   entender», explicado en el mismo Excel, con el producto con colores).
        $guia = $libro->createSheet()->setTitle('Cómo se llena');
        $this->escribirGuia($guia);

        $cats = $libro->createSheet()->setTitle('Categorías');
        $lista = Cache::get('dropi.web.categorias', []);
        $cats->fromArray([['Categorías de Dropi']], null, 'A1');
        $cats->getStyle('A1')->getFont()->setBold(true);
        $cats->fromArray($lista
            ? array_map(fn ($c) => [$c['name']], $lista)
            : [['(Todavía no se han leído de Dropi: aparecen después de la primera carga.)']], null, 'A2');
        $cats->getColumnDimension('A')->setWidth(45);

        // Los racks que existen en el ERP, para copiar el código tal cual.
        $racks = $libro->createSheet()->setTitle('Racks');
        $racks->fromArray([['RACK (código)', 'Dónde queda', 'Bodega']], null, 'A1');
        $racks->getStyle('A1:C1')->getFont()->setBold(true);
        $posiciones = \App\Modules\Dropi\Models\InventarioUbicacion::query()
            ->with('bodega:id,nombre')
            ->whereNotNull('bodega_id')
            ->where(fn ($q) => $q->where('activa', true)->orWhereNull('activa'))
            ->orderBy('codigo')
            ->get();
        $racks->fromArray($posiciones->isNotEmpty()
            ? $posiciones->map(fn ($u) => [$u->codigo, $u->posicion() ?: $u->nombre, $u->bodega?->nombre])->all()
            : [['(Todavía no hay racks creados en el ERP: se crean en Inventario › Ubicaciones.)']], null, 'A2');
        $racks->getColumnDimension('A')->setWidth(20);
        $racks->getColumnDimension('B')->setWidth(40);
        $racks->getColumnDimension('C')->setWidth(35);

        $libro->setActiveSheetIndex(0);

        return response()->streamDownload(function () use ($libro) {
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($libro))->save('php://output');
        }, 'plantilla-productos-dropi.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /**
     * La hoja «Cómo se llena», para quien nunca la ha visto (4-dic-2026, Samuel:
     * «explícalo muy bien, para dummies, de todos los puntos»). Cada renglón dice
     * su tipo y el estilo sale de ahí: agregar un renglón no descuadra nada.
     */
    private function escribirGuia(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $guia): void
    {
        $P = LeerExcelProductosDropi::PLANTILLA;
        $vacia = array_fill(0, count($P), '');
        $ej = fn (array $valores) => ['ejemplo', array_replace($vacia, $valores)];

        $renglones = [
            ['titulo', ['📦 CÓMO LLENAR ESTA PLANTILLA (paso a paso, sin enredos)']],
            ['texto', ['Esta plantilla sirve para dos cosas: CREAR productos nuevos en Dropi y ACTUALIZAR el stock de los que ya están.']],
            ['texto', ['Se llena la PRIMERA hoja («Productos»). Esta hoja es solo la guía: no se sube.']],
            ['texto', ['Tranquilo: antes de mandar nada a Dropi, el sistema le muestra cómo va a quedar todo. Si algo está mal, se corrige ahí.']],
            ['vacio', []],

            ['seccion', ['PASO 1 · Una fila = un producto (o un color de un producto)']],
            ['texto', ['Piense en cada fila como una ficha. Si el producto NO tiene colores, va en UNA fila.']],
            ['texto', ['Si el producto SÍ tiene colores, va UNA fila POR CADA COLOR, todas con el MISMO código (ver el paso 4).']],
            ['vacio', []],

            ['seccion', ['PASO 2 · Qué escribir en cada columna']],
            ['encabezado', ['Columna', '¿Hay que llenarla?', 'Qué escribir (con ejemplo)']],
            ['columna', ['REFERENCIA', '✅ Siempre', 'El código del producto. Ej: CEP-001. Es como la cédula del producto: si ya existe en Dropi, el sistema lo reconoce.']],
            ['columna', ['NOMBRE', '✅ Siempre', 'Cómo se llama, tal como se verá en Dropi. Ej: Cepillo dental infantil.']],
            ['columna', ['DESCRIPCION', '⬜ Opcional', 'Una frase corta del producto. Ej: Cerdas suaves. Si no tiene, déjela vacía.']],
            ['columna', ['VARIACION', '🎨 Solo si tiene colores', 'El color de esa fila. Ej: ROJO. Si el producto no tiene colores, déjela vacía.']],
            ['columna', ['CANT', '✅ Siempre', 'Cuántas unidades hay. Ej: 24. Si tiene colores: cuántas hay de ESE color.']],
            ['columna', ['PRECIO PROVEEDOR', '🆕 Si el producto es nuevo', 'Lo que paga el dropshipper por cada unidad. Ej: 9000 (sin puntos ni signo $).']],
            ['columna', ['PRECIO SUGERIDO', '🆕 Si el producto es nuevo', 'A cuánto se recomienda venderlo al cliente final. Ej: 19900. Tiene que ser MAYOR que el precio al proveedor.']],
            ['columna', ['COSTO', '⬜ Opcional', 'Cuánto nos costó a nosotros cada unidad. Ej: 5200. Sirve para el inventario del ERP.']],
            ['columna', ['PESO KG', '👍 Recomendado', 'Cuánto pesa con su caja, en KILOS. Ej: 0.2 (son 200 gramos). Dropi lo usa para cobrar el envío.']],
            ['columna', ['LARGO CM', '👍 Recomendado', 'Lo largo de la caja en CENTÍMETROS. Ej: 18.']],
            ['columna', ['ANCHO CM', '👍 Recomendado', 'Lo ancho de la caja en CENTÍMETROS. Ej: 5.']],
            ['columna', ['ALTO CM', '👍 Recomendado', 'Lo alto de la caja en CENTÍMETROS. Ej: 3.']],
            ['columna', ['CATEGORIA', '⬜ Opcional', 'La sección de Dropi donde va. Ej: Juguetería. Cópiela de la hoja «Categorías». No importan las tildes ni las mayúsculas.']],
            ['columna', ['RACK', '📍 Recomendado', 'En qué rack de la bodega se guarda. Ej: R12-S1-N1 (Rack 12, Sección 1, Nivel 1). Algunos terminan en -D o -I (lado Derecho o Izquierdo), ej: R3-S2-N1-D. Cópielo de la hoja «Racks». Si tiene colores, cada color puede ir en un rack distinto.']],
            ['nota', ['El RACK no va a Dropi (Dropi no tiene racks): queda en el ERP y sale en la hoja de recolección del corte, para que la bodega sepa de dónde sacarlo.']],
            ['nota', ['¿No sabe el peso o las medidas? Déjelos vacíos: al subir el Excel se pone un peso y unas medidas generales para todos.']],
            ['vacio', []],

            ['seccion', ['PASO 3 · Ejemplo: producto NUEVO SIN colores (una sola fila)']],
            ['encabezado', $P],
            $ej([0 => 'CEP-001', 1 => 'Cepillo dental infantil', 2 => 'Cerdas suaves', 4 => 24, 5 => 9000, 6 => 19900, 7 => 5200, 8 => 0.2, 9 => 18, 10 => 5, 11 => 3, 12 => 'Bebé', 13 => 'R3-S2-N1-D']),
            ['resultado', ['✔ Resultado: en Dropi se crea «Cepillo dental infantil» con 24 unidades, y en el ERP quedan guardadas en el rack R3-S2-N1-D.']],
            ['vacio', []],

            ['seccion', ['PASO 4 · Ejemplo: producto NUEVO CON colores (una fila por color)']],
            ['texto', ['1) Escriba el MISMO código (REFERENCIA) en todas las filas. Así el sistema sabe que es UN solo producto.']],
            ['texto', ['2) En VARIACION ponga el color de cada fila, y en CANT cuántas hay de ese color.']],
            ['texto', ['3) El nombre, los precios, el peso, las medidas y la categoría se escriben SOLO en la PRIMERA fila. En las demás, déjelos vacíos.']],
            ['texto', ['4) El RACK sí se escribe en CADA fila, porque cada color puede estar guardado en un rack distinto.']],
            ['encabezado', $P],
            $ej([0 => 'CUAT-002', 1 => 'Cuatrimoto montable con control', 2 => 'Batería recargable', 3 => 'ROJO', 4 => 4, 5 => 320000, 6 => 459900, 7 => 250000, 8 => 12, 9 => 90, 10 => 50, 11 => 55, 12 => 'Juguetería', 13 => 'R12-S1-N1']),
            $ej([0 => 'CUAT-002', 3 => 'AZUL', 4 => 6, 13 => 'R12-S1-N1']),
            $ej([0 => 'CUAT-002', 3 => 'ROSADO', 4 => 2, 13 => 'R12-S1-N2']),
            ['resultado', ['✔ Resultado: en Dropi se crea UN producto, «Cuatrimoto montable con control», con 3 colores: Rojo 4, Azul 6 y Rosado 2 (12 en total).']],
            ['resultado', ['✔ Y en el ERP: 10 quedan en el rack R12-S1-N1 (las rojas y las azules) y 2 en el R12-S1-N2 (las rosadas).']],
            ['vacio', []],

            ['seccion', ['PASO 5 · Ejemplo: solo ACTUALIZAR el stock de productos que YA están en Dropi']],
            ['texto', ['Solo hacen falta 3 cosas: REFERENCIA, NOMBRE y CANT (y el color, si tiene colores). Todo lo demás se deja vacío (el RACK, si quiere decir dónde queda).']],
            ['encabezado', $P],
            $ej([0 => '8899-303', 1 => 'Patito Juan', 4 => 332, 13 => 'R6-S2-N1-D']),
            $ej([0 => 'DROP2606-59', 1 => 'Guitarra infantil animalitos', 3 => 'ROSADO', 4 => 108]),
            $ej([0 => 'DROP2606-59', 3 => 'AZUL', 4 => 100]),
            ['vacio', []],

            ['seccion', ['PASO 6 · ¿El número del Excel SE SUMA o REEMPLAZA lo que hay?']],
            ['texto', ['Al subir el Excel, el sistema le pregunta. Imagine una caja de juguetes que tiene 10:']],
            ['resultado', ['➕ SUMAR («El Excel trae lo que entra»): el Excel dice 5 → la caja queda con 15. Úselo cuando LLEGA mercancía nueva.']],
            ['resultado', ['🔄 REEMPLAZAR («El Excel dice cuánto debe quedar»): el Excel dice 5 → la caja queda con 5. Úselo cuando ACABA DE CONTAR la bodega.']],
            ['texto', ['Regla fácil: ¿llegó mercancía? SUMAR. ¿Contó la bodega? REEMPLAZAR.']],
            ['texto', ['Nada se borra: Dropi guarda cada entrada y salida. Los productos que NO estén en el Excel no se tocan.']],
            ['vacio', []],

            ['seccion', ['PASO 7 · Lo que se pone UNA SOLA VEZ, al subir el Excel (no va en la plantilla)']],
            ['texto', ['• Un nombre para la carga, que queda en el historial de Dropi. Ej: «Conteo 6 de diciembre».']],
            ['texto', ['• Si se van a CREAR productos: la garantía (días y un texto corto, ej: «Se cambia con video del empaque»).']],
            ['texto', ['• El peso, las medidas y la categoría generales, solo para los productos que no los traigan en el Excel.']],
            ['vacio', []],

            ['seccion', ['PASO 8 · Subirlo']],
            ['texto', ['1) Guarde el Excel. 2) En el ERP entre a «Productos y stock en Dropi». 3) En «Cargar un Excel» escoja el archivo.']],
            ['texto', ['4) Escoja SUMAR o REEMPLAZAR y escriba el nombre de la carga. 5) Toque «Ver vista previa».']],
            ['texto', ['6) Revise lo que dice el sistema. Lo que esté «listo» se puede mandar; lo que esté «a revisar» le dice qué falta. 7) Confirme.']],
            ['nota', ['Para que las unidades queden EN el rack, marque «Registrar el ingreso al inventario del ERP» y escoja la bodega donde están esos racks. Si no lo marca, el ERP solo anota en qué rack vive cada producto.']],
            ['nota', ['Si escribe un rack que no existe, ese producto queda «a revisar»: el sistema no inventa racks. Corrija el código (hoja «Racks») o déjelo vacío.']],
            ['vacio', []],

            ['alerta', ['⚠ OJO: los ejemplos de esta hoja son solo para guiarse. NO los copie a la hoja «Productos»: crearían esos productos en Dropi de verdad.']],
        ];

        $fila = 1;
        foreach ($renglones as [$tipo, $valores]) {
            if ($valores) {
                $guia->fromArray([$valores], null, "A{$fila}", true);
            }
            $estilo = $guia->getStyle("A{$fila}:N{$fila}");
            match ($tipo) {
                'titulo' => $guia->getStyle("A{$fila}")->getFont()->setBold(true)->setSize(16),
                'seccion' => $guia->getStyle("A{$fila}")->getFont()->setBold(true)->setSize(13)->getColor()->setRGB('1F4E3D'),
                'encabezado' => $estilo->getFont()->setBold(true),
                'columna' => $guia->getStyle("A{$fila}")->getFont()->setBold(true),
                'ejemplo' => $estilo->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB('FFF2CC'),
                'resultado' => $guia->getStyle("A{$fila}")->getFont()->setBold(true)->getColor()->setRGB('127A4A'),
                'nota' => $guia->getStyle("A{$fila}")->getFont()->setItalic(true),
                'alerta' => $guia->getStyle("A{$fila}")->getFont()->setBold(true)->getColor()->setRGB('B3261E'),
                default => null,
            };
            $fila++;
        }

        $guia->getColumnDimension('A')->setWidth(22);
        $guia->getColumnDimension('B')->setWidth(30);
        $guia->getColumnDimension('C')->setWidth(95);
        foreach (range('D', 'N') as $col) {
            $guia->getColumnDimension($col)->setWidth(14);
        }
    }

    /** Un producto suelto que ya existe en Dropi: cambiar el stock de sus variaciones. */
    public function individual(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'dropi_producto_id' => ['required', 'integer', 'min:1'],
            'concepto' => ['required', 'string', 'min:5', 'max:100'],
        ]);
        $producto = $this->dropi->producto((int) $data['dropi_producto_id']);
        $op = ['fila' => 1, 'ref_excel' => $producto['sku'] ?? null, 'nombre_excel' => $producto['name'], 'variaciones_excel' => null, 'cantidad_excel' => null]
            + $this->planificador->planFila(['fila' => 1, 'ref' => null, 'nombre' => null, 'cantidad' => null, 'variaciones' => null], $producto, (int) config('dropi.web.bodega_id'), 'elegido a mano');

        $carga = $this->nuevaCarga('individual', $data['concepto'], 'reemplazar', null, [$op]);

        return redirect()->route('app.dropi.carga-productos.show', $carga);
    }

    /**
     * «Subir stock en consignación» desde la tarjeta de «Mis productos en Dropi»
     * (audio de Ara, 11-dic-2026): la carga de ese producto, en modo «lo que
     * entra» y marcada de consignación, para escribir cuánto sube de cada color.
     */
    public function consignacion(int $dropiProducto): RedirectResponse
    {
        $producto = $this->dropi->producto($dropiProducto);
        $op = ['fila' => 1, 'ref_excel' => $producto['sku'] ?? null, 'nombre_excel' => $producto['name'], 'variaciones_excel' => null, 'cantidad_excel' => null]
            + $this->planificador->planFila(['fila' => 1, 'ref' => null, 'nombre' => null, 'cantidad' => null, 'variaciones' => null], $producto, (int) config('dropi.web.bodega_id'), 'stock en consignación');
        $op['motivo'] = 'Escribe cuántas unidades de consignación suben de cada variación.';

        $carga = $this->nuevaCarga('individual', mb_substr('Stock en consignación · '.$producto['name'], 0, 100), 'sumar', null, [$op], ['consignacion' => true]);

        return redirect()->route('app.dropi.carga-productos.show', $carga);
    }

    /** Un producto nuevo de a uno: se llena en la vista previa. */
    public function individualCrear(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'concepto' => ['required', 'string', 'min:5', 'max:100'],
            'nombre' => ['required', 'string', 'min:3', 'max:200'],
            'sku' => ['nullable', 'string', 'max:100'],
        ]);
        $op = [
            'fila' => 1, 'ref_excel' => $data['sku'] ?? null, 'nombre_excel' => $data['nombre'], 'variaciones_excel' => null, 'cantidad_excel' => null,
            'tipo' => Op::CREAR, 'estado' => Op::REVISAR, 'motivo' => 'Falta el precio y el precio sugerido.',
            'detalle' => ['nombre' => $data['nombre'], 'sku' => $data['sku'] ?? '', 'descripcion' => '', 'precio' => null, 'sugerido' => null, 'cantidad' => 0, 'variaciones' => []],
        ];

        $carga = $this->nuevaCarga('individual', $data['concepto'], 'reemplazar', null, [$op]);

        return redirect()->route('app.dropi.carga-productos.show', $carga);
    }

    /**
     * «Crear en Dropi» un producto que ya existe en el ERP (23-nov-2026, la
     * clienta: «cuando se crea el producto, sea en el ERP o en Dropi, que
     * queden conectados»). Abre la misma carga individual, con el nombre y la
     * referencia del ERP como SKU: al crearse en Dropi, EjecutarOperacionDropi
     * le guarda el id de Dropi a la ficha del ERP y quedan vinculados.
     */
    public function desdeErp(\App\Modules\Dropi\Models\Producto $producto): RedirectResponse
    {
        if ($producto->dropi_sku) {
            throw ValidationException::withMessages(['producto' => "«{$producto->nombre}» ya está conectado con Dropi (id {$producto->dropi_sku})."]);
        }
        if ($producto->solo_erp) {
            throw ValidationException::withMessages(['producto' => "«{$producto->nombre}» está marcado «Sólo ERP». Para venderlo por Dropi, quítele la marca en «Buscar producto»."]);
        }
        $op = [
            'fila' => 1, 'ref_excel' => $producto->referencia, 'nombre_excel' => $producto->nombre, 'variaciones_excel' => null, 'cantidad_excel' => null,
            'tipo' => Op::CREAR, 'estado' => Op::REVISAR, 'motivo' => 'Falta el precio y el precio sugerido.',
            'detalle' => ['nombre' => $producto->nombre, 'sku' => $producto->referencia, 'descripcion' => (string) ($producto->descripcion ?? ''),
                'precio' => null, 'sugerido' => null, 'cantidad' => 0, 'variaciones' => []],
        ];

        $carga = $this->nuevaCarga('individual', "Producto del ERP {$producto->referencia}", 'reemplazar', null, [$op]);

        return redirect()->route('app.dropi.carga-productos.show', $carga);
    }

    /** Buscador de productos de Dropi (catálogo con caché corta) para el modo individual. */
    public function buscar(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }
        $bodega = (int) config('dropi.web.bodega_id');
        $palabras = PlanificarCargaDropi::palabras($q);
        $norm = PlanificarCargaDropi::norm($q);

        // Por id: lectura directa. Por texto: la búsqueda de Dropi (una petición
        // corta por lista) y aquí se afina por SKU o por todas las palabras.
        $candidatos = ctype_digit($q)
            ? array_filter([rescue(fn () => DropiWebClient::resumirProducto($this->dropi->producto((int) $q)), null, false)])
            : $this->dropi->buscarProductos($q, 30);

        $hits = collect($candidatos)->filter(function (array $p) use ($q, $palabras, $norm) {
            if ((string) $p['id'] === $q) {
                return true;
            }
            $skus = array_filter(array_merge([$p['sku'] ?? ''], array_column($p['variations'] ?? [], 'sku')));
            foreach ($skus as $s) {
                if ($norm !== '' && str_contains(PlanificarCargaDropi::norm($s), $norm)) {
                    return true;
                }
            }
            $nombre = PlanificarCargaDropi::palabras((string) $p['name']);

            return $palabras && ! array_diff($palabras, $nombre);
        })->take(15)->map(fn (array $p) => [
            'id' => (int) $p['id'],
            'nombre' => $p['name'],
            'sku' => $p['sku'] ?? null,
            'tipo' => $p['type'],
            'privado' => (bool) ($p['privated_product'] ?? false),
            'stock' => array_sum(array_column(PlanificarCargaDropi::lineasDe($p, $bodega), 'stock_plan')),
        ])->values();

        return response()->json($hits);
    }

    /**
     * Lee UNA página del catálogo de Dropi (~3 s) y la guarda. La pantalla lo
     * llama en bucle; con la última página cruza el Excel y deja el borrador.
     */
    public function leer(Carga $carga): JsonResponse
    {
        abort_unless($carga->estado === Carga::LEYENDO, 422, 'Esta carga ya terminó de leer Dropi.');

        $lock = Cache::lock("dropi.carga.{$carga->id}", 120);
        if (! $lock->get()) {
            return response()->json(['ocupado' => true] + $this->avanceLectura($carga));
        }
        try {
            $l = $carga->lectura ?? ['privados' => false, 'inicio' => 0, 'leidos' => 0];
            $pagina = $this->dropi->catalogoPagina((bool) $l['privados'], (int) $l['inicio']);

            $archivo = self::archivoCatalogo($carga);
            $disco = Storage::disk('local');
            $acumulado = $disco->exists($archivo) ? (json_decode($disco->get($archivo), true) ?: []) : [];
            foreach ($pagina as $p) {
                $acumulado[(string) $p['id']] = $p;
            }
            $disco->put($archivo, json_encode($acumulado, JSON_UNESCAPED_UNICODE));

            if (count($pagina) === DropiWebClient::PAGINA_CATALOGO) {
                $l['inicio'] += DropiWebClient::PAGINA_CATALOGO;
            } elseif (! $l['privados']) {
                $l = ['privados' => true, 'inicio' => 0] + $l;
            } else {
                $l['fin'] = true;
            }
            $l['leidos'] = count($acumulado);
            $carga->forceFill(['lectura' => $l])->save();

            if (! empty($l['fin'])) {
                $this->terminarLectura($carga, array_values($acumulado));
                $disco->delete($archivo);
            }
        } finally {
            $lock->release();
        }

        return response()->json($this->avanceLectura($carga->refresh()));
    }

    public function show(Carga $carga): Response
    {
        $carga->load(['operaciones', 'user:id,name', 'cargaInventario']);
        $ops = $carga->operaciones;

        return Inertia::render('Dropi/CargaProductos/Show', [
            'carga' => [
                'id' => $carga->id,
                'numero' => $carga->numero,
                'origen' => $carga->origen,
                'archivo' => $carga->archivo_nombre,
                'modo' => $carga->modo,
                'concepto' => $carga->concepto,
                'estado' => $carga->estado,
                'editable' => $carga->editable(),
                'lectura' => $carga->estado === Carga::LEYENDO ? $this->avanceLectura($carga) : null,
                'filas_excel' => count($carga->filas_excel ?? []),
                'bodega' => $carga->bodega_dropi_id,
                'defaults' => $carga->defaults_crear ?? self::defaultsVacios(),
                'ingreso_erp' => $carga->ingreso_erp ?? ['activo' => false],
                'consignacion' => (bool) $carga->consignacion,
                'carga_inventario' => $carga->cargaInventario ? [
                    'id' => $carga->cargaInventario->id,
                    'numero' => $carga->cargaInventario->numero,
                    'total_valor' => (float) $carga->cargaInventario->total_valor,
                    'total_unidades' => (float) $carga->cargaInventario->total_unidades,
                    'url' => "/app/inventario/cargas/{$carga->cargaInventario->id}",
                ] : null,
                'usuario' => $carga->user?->name,
                'fecha' => $carga->created_at?->timezone('America/Bogota')->format('d/m/Y H:i'),
                'confirmado' => $carga->confirmado_at?->timezone('America/Bogota')->format('d/m/Y H:i'),
                'terminado' => $carga->terminado_at?->timezone('America/Bogota')->format('d/m/Y H:i'),
            ],
            'operaciones' => $ops->map(fn (Op $o) => [
                'id' => $o->id,
                'fila' => $o->fila,
                'ref' => $o->ref_excel,
                'nombre' => $o->nombre_excel,
                'variaciones' => $o->variaciones_excel,
                'cantidad' => $o->cantidad_excel,
                'tipo' => $o->tipo,
                'estado' => $o->estado,
                'motivo' => $o->motivo,
                'dropi_id' => $o->dropi_producto_id,
                'dropi_nombre' => $o->dropi_nombre,
                'detalle' => $o->detalle,
                'candidato' => $o->candidato,
                'error' => $o->error,
                'razon' => $o->razon,
                'razon_efectiva' => EjecutarOperacionDropi::razon($carga, $o),
                'razon_enviada' => $o->razon_enviada,
            ])->values(),
            'resumen' => $ops->countBy(fn (Op $o) => $o->estado)->all() + ['crear_listos' => $ops->where('tipo', Op::CREAR)->where('estado', Op::LISTO)->count()],
            'categorias' => $carga->editable() ? $this->categorias($carga) : [],
            // La cuenta que se muestra es la que de verdad usa la carga de
            // Dropi (sus hojas del PUC), no la del motivo en el ERP.
            'motivos' => $carga->editable() ? array_map(fn (array $m) => ['cuenta' => \App\Modules\Dropi\Support\CuentasDropi::contrapartidaCarga(
                \App\Modules\Inventario\Enums\MotivoCargaInventario::from($m['value'])
            )] + $m, \App\Modules\Inventario\Enums\MotivoCargaInventario::opciones(dropi: true)) : [],
            'bodegas_erp' => $carga->editable() ? self::bodegasErp() : [],
        ]);
    }

    /** Edita una fila del borrador: cantidades, datos del producto nuevo, elegir producto, omitir. */
    public function actualizarOperacion(Request $request, Carga $carga, Op $op): RedirectResponse
    {
        abort_unless($op->carga_id === $carga->id, 404);
        abort_unless($carga->editable(), 422, 'La carga ya se confirmó: no se puede cambiar.');

        $data = $request->validate([
            'accion' => ['required', Rule::in(['guardar', 'omitir', 'reactivar', 'usar_producto', 'crear_nuevo'])],
            'dropi_producto_id' => ['nullable', 'integer', 'min:1'],
            'lineas' => ['nullable', 'array'],
            'lineas.*.cantidad' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'detalle' => ['nullable', 'array'],
            'detalle.nombre' => ['nullable', 'string', 'max:200'],
            'detalle.sku' => ['nullable', 'string', 'max:100'],
            'detalle.descripcion' => ['nullable', 'string', 'max:2000'],
            'detalle.precio' => ['nullable', 'numeric', 'min:0'],
            'detalle.sugerido' => ['nullable', 'numeric', 'min:0'],
            'detalle.cantidad' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'detalle.variaciones' => ['nullable', 'array', 'max:50'],
            'detalle.variaciones.*.valor' => ['required_with:detalle.variaciones', 'string', 'max:60'],
            'detalle.variaciones.*.sku' => ['nullable', 'string', 'max:100'],
            'detalle.variaciones.*.cantidad' => ['nullable', 'integer', 'min:0', 'max:1000000'],
        ]);
        $bodega = (int) $carga->bodega_dropi_id;

        switch ($data['accion']) {
            case 'omitir':
                $op->forceFill(['estado' => Op::OMITIDO])->save();
                break;

            case 'reactivar':
                $op->forceFill(['estado' => Op::REVISAR])->save();
                $this->recalcular($op);
                break;

            case 'usar_producto':
                $id = (int) ($data['dropi_producto_id'] ?? $op->candidato['id'] ?? 0);
                abort_if($id <= 0, 422, 'Falta el id del producto de Dropi.');
                $producto = $this->dropi->producto($id);
                $plan = $this->planificador->planFila([
                    'fila' => $op->fila, 'ref' => $op->ref_excel, 'nombre' => $op->nombre_excel,
                    'cantidad' => $op->cantidad_excel, 'variaciones' => $op->variaciones_excel,
                ], $producto, $bodega, 'elegido a mano');
                $op->forceFill($plan + ['candidato' => null, 'error' => null])->save();
                break;

            case 'crear_nuevo':
                $nombre = mb_convert_case(trim((string) $op->nombre_excel), MB_CASE_TITLE);
                [$tipo, $colores] = PlanificarCargaDropi::colores($op->variaciones_excel, (float) $op->cantidad_excel);
                $variaciones = $tipo === 'ok' && count($colores) > 1
                    ? array_map(fn ($c, $k) => ['valor' => mb_convert_case($c[1], MB_CASE_TITLE), 'sku' => "{$op->ref_excel}-{$k}", 'cantidad' => (float) $c[0]], $colores, array_keys($colores))
                    : [];
                $op->forceFill([
                    'tipo' => Op::CREAR, 'dropi_producto_id' => null, 'dropi_nombre' => null, 'candidato' => null,
                    'detalle' => ['nombre' => $nombre, 'sku' => (string) $op->ref_excel, 'descripcion' => '', 'precio' => null, 'sugerido' => null, 'cantidad' => (float) $op->cantidad_excel, 'variaciones' => $variaciones],
                ])->save();
                $this->recalcular($op);
                break;

            default: // guardar
                $detalle = $op->detalle;
                if ($op->tipo === Op::ACTUALIZAR) {
                    foreach ($detalle['lineas'] as $i => &$l) {
                        if (array_key_exists($i, $data['lineas'] ?? [])) {
                            $c = $data['lineas'][$i]['cantidad'] ?? null;
                            $l['cantidad'] = $c === null ? null : (int) $c;
                        }
                    }
                    unset($l);
                } else {
                    $d = $data['detalle'] ?? [];
                    $detalle = array_merge($detalle, array_intersect_key($d, array_flip(['nombre', 'sku', 'descripcion', 'precio', 'sugerido', 'cantidad'])));
                    if (array_key_exists('variaciones', $d)) {
                        $detalle['variaciones'] = array_values(array_map(fn ($v) => [
                            'valor' => trim($v['valor']), 'sku' => $v['sku'] ?? '', 'cantidad' => (int) ($v['cantidad'] ?? 0),
                        ], $d['variaciones'] ?? []));
                    }
                }
                $op->forceFill(['detalle' => $detalle])->save();
                $this->recalcular($op);
        }

        return back();
    }

    /**
     * La razón de una fila, editable SIEMPRE (también después de mandarla): es
     * el porqué que documenta el equipo en el ERP. Vacía = el concepto de la
     * carga. Lo ya mandado a Dropi queda con el texto de ese momento
     * (razon_enviada): Dropi no deja editar su historial de stock.
     */
    public function guardarRazon(Request $request, Carga $carga, Op $op): RedirectResponse
    {
        abort_unless($op->carga_id === $carga->id, 404);
        $data = $request->validate(['razon' => ['nullable', 'string', 'max:200']]);
        $razon = trim((string) ($data['razon'] ?? ''));
        $op->forceFill(['razon' => $razon === '' ? null : $razon])->save();

        return back();
    }

    /** El resultado de la carga en Excel: qué se actualizó, qué se creó y qué no, con su razón. */
    public function exportar(Carga $carga): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $libro = app(\App\Modules\Dropi\Services\ExportarCargaDropi::class)->libro($carga->load(['operaciones', 'cargaInventario']));
        $nombre = "carga-dropi-{$carga->numero}.xlsx";

        return response()->streamDownload(function () use ($libro) {
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($libro))->save('php://output');
        }, $nombre, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    public function guardarCarga(Request $request, Carga $carga): RedirectResponse
    {
        abort_unless($carga->editable(), 422, 'La carga ya se confirmó: no se puede cambiar.');
        $data = $request->validate([
            'concepto' => ['required', 'string', 'min:5', 'max:100'],
            'modo' => ['required', Rule::in(['reemplazar', 'sumar'])],
            'defaults.categoria_id' => ['nullable', 'integer'],
            'defaults.peso' => ['nullable', 'numeric', 'min:0'],
            'defaults.largo' => ['nullable', 'numeric', 'min:0'],
            'defaults.ancho' => ['nullable', 'numeric', 'min:0'],
            'defaults.alto' => ['nullable', 'numeric', 'min:0'],
            'defaults.privado' => ['boolean'],
            'defaults.garantia_dias' => ['nullable', 'integer', 'min:10', 'max:365'],
            'defaults.garantia_texto' => ['nullable', 'string', 'max:200'],
            'consignacion' => ['boolean'],
            'ingreso_erp.activo' => ['boolean'],
            'ingreso_erp.motivo' => ['nullable', Rule::enum(\App\Modules\Inventario\Enums\MotivoCargaInventario::class)],
            'ingreso_erp.observacion' => ['nullable', 'string', 'max:1000'],
            'ingreso_erp.soporte' => ['nullable', 'string', 'max:60'],
            'ingreso_erp.tercero_id' => ['nullable', 'integer', 'exists:contactos,id'],
            'ingreso_erp.ubicacion_id' => ['nullable', 'integer', 'exists:inventario_ubicaciones,id'],
            'ingreso_erp.origen_ubicacion_id' => ['nullable', 'integer', 'exists:inventario_ubicaciones,id'],
        ]);
        $def = $data['defaults'] ?? [];
        $categoria = collect($this->categorias($carga))->firstWhere('id', (int) ($def['categoria_id'] ?? 0));

        $ing = $data['ingreso_erp'] ?? [];
        // De consignación (11-dic-2026): no está en la bodega, así que no entra al ERP.
        $consignacion = (bool) ($data['consignacion'] ?? false);
        $carga->forceFill([
            'consignacion' => $consignacion,
            'ingreso_erp' => [
                'activo' => ! $consignacion && (bool) ($ing['activo'] ?? false),
                'motivo' => $ing['motivo'] ?? null,
                'observacion' => isset($ing['observacion']) ? trim($ing['observacion']) : null,
                'soporte' => isset($ing['soporte']) ? (trim($ing['soporte']) ?: null) : null,
                'tercero_id' => isset($ing['tercero_id']) ? (int) $ing['tercero_id'] : null,
                'ubicacion_id' => isset($ing['ubicacion_id']) ? (int) $ing['ubicacion_id'] : null,
                // Traslado desde Great Baby: la bodega de donde sale.
                'origen_ubicacion_id' => isset($ing['origen_ubicacion_id']) ? (int) $ing['origen_ubicacion_id'] : null,
            ],
            'concepto' => $data['concepto'],
            'modo' => $data['modo'],
            'defaults_crear' => [
                'categoria' => $categoria,
                'peso' => $def['peso'] ?? null,
                'largo' => $def['largo'] ?? null,
                'ancho' => $def['ancho'] ?? null,
                'alto' => $def['alto'] ?? null,
                'privado' => (bool) ($def['privado'] ?? false),
                'garantia_dias' => (int) ($def['garantia_dias'] ?? 10),
                'garantia_texto' => $def['garantia_texto'] ?? null,
            ],
        ])->save();

        return back();
    }

    /** Cierra el borrador. Lo que quedó en «revisar» no se manda. */
    public function confirmar(Carga $carga): RedirectResponse
    {
        abort_unless($carga->editable(), 422, 'La carga ya se confirmó.');
        $listas = $carga->operaciones()->where('estado', Op::LISTO)->get();
        if ($listas->isEmpty()) {
            throw ValidationException::withMessages(['confirmar' => 'No hay ninguna fila lista para mandar a Dropi.']);
        }
        if ($listas->where('tipo', Op::CREAR)->isNotEmpty() && ($falta = self::faltaEnDefaults($carga->defaults_crear, $listas->where('tipo', Op::CREAR)))) {
            throw ValidationException::withMessages(['confirmar' => "Para crear productos falta: {$falta}."]);
        }

        // Primero la misma mercancía entra al inventario del ERP (CI- con su
        // asiento); si eso falla no se manda nada a Dropi.
        $ingreso = $carga->ingreso_erp ?? [];
        if ($carga->consignacion && ! empty($ingreso['activo'])) {
            throw ValidationException::withMessages(['confirmar' => 'Una carga de consignación no entra al inventario del ERP: esas unidades las tiene la distribuidora.']);
        }
        if (! empty($ingreso['activo']) && empty($ingreso['hecho_at'])) {
            if ($falta = self::faltaEnIngreso($carga)) {
                throw ValidationException::withMessages(['confirmar' => "Para registrar el ingreso al inventario del ERP falta: {$falta}."]);
            }
            try {
                app(\App\Modules\Dropi\Actions\RegistrarIngresoErpDesdeCarga::class)->handle($carga);
            } catch (\Throwable $e) {
                report($e);
                throw ValidationException::withMessages(['confirmar' => 'No se pudo registrar el ingreso al inventario del ERP, así que no se mandó nada a Dropi: '.$e->getMessage()]);
            }
        } elseif (empty($ingreso['activo'])) {
            // Sin ingreso al ERP el stock no se mueve, pero el producto sí
            //   anota en qué rack vive (los que ya existen en el ERP).
            $dropiPorFila = $carga->operaciones()->whereNotNull('dropi_producto_id')->pluck('dropi_producto_id', 'fila')->all();
            foreach ($carga->filas_excel ?? [] as $f) {
                if (empty($f['racks'])) {
                    continue;
                }
                $producto = \App\Modules\Dropi\Models\Producto::buscarPorReferencia(trim((string) $f['ref']))
                    ?? (isset($dropiPorFila[$f['fila']]) ? \App\Modules\Dropi\Models\Producto::where('dropi_sku', (string) $dropiPorFila[$f['fila']])->first() : null);
                $producto?->forceFill(['posicion_bodega' => mb_substr(implode(', ', array_keys($f['racks'])), 0, 60)])->save();
            }
        }

        $carga->forceFill(['estado' => Carga::PROCESANDO, 'confirmado_at' => now()])->save();

        return back();
    }

    /** Qué le falta al ingreso al ERP para poder registrarse. */
    private static function faltaEnIngreso(Carga $carga): ?string
    {
        $i = $carga->ingreso_erp ?? [];
        $falta = [];
        if ($carga->modo !== 'sumar') {
            $falta[] = 'el modo «lo que entra» (si el Excel dice cuánto debe quedar no es un ingreso: es un ajuste de conteo)';
        }
        $motivo = isset($i['motivo']) ? \App\Modules\Inventario\Enums\MotivoCargaInventario::tryFrom($i['motivo']) : null;
        if (! $motivo) {
            $falta[] = 'el motivo';
        } elseif ($motivo->requiereTercero() && empty($i['tercero_id'])) {
            $falta[] = $motivo === \App\Modules\Inventario\Enums\MotivoCargaInventario::Compra ? 'el proveedor' : 'el socio';
        }
        if (mb_strlen(trim((string) ($i['observacion'] ?? ''))) < 5) {
            $falta[] = 'la observación (de dónde viene la mercancía)';
        }
        if (empty($i['ubicacion_id'])) {
            $falta[] = 'la bodega del ERP';
        }
        if (! empty($i['ubicacion_id'])) {
            // Cada RACK del Excel tiene que colgar de la bodega elegida.
            $posiciones = LeerExcelProductosDropi::posicionesErp();
            $ajenos = collect($carga->filas_excel ?? [])->flatMap(fn ($f) => array_keys($f['racks'] ?? []))->unique()
                ->reject(fn ($rack) => $posiciones->get($rack, collect())->contains('bodega_id', (int) $i['ubicacion_id']));
            if ($ajenos->isNotEmpty()) {
                $falta[] = 'que los racks ' . $ajenos->implode(', ') . ' sean de la bodega elegida (no están en ella)';
            }
        }
        if ($motivo === \App\Modules\Inventario\Enums\MotivoCargaInventario::TrasladoGreatBaby) {
            if (empty($i['origen_ubicacion_id'])) {
                $falta[] = 'la bodega de Great Baby de donde sale';
            } elseif ((int) $i['origen_ubicacion_id'] === (int) ($i['ubicacion_id'] ?? 0)) {
                $falta[] = 'una bodega de origen distinta a la de Dropi';
            }
        }

        return $falta ? implode(', ', $falta) : null;
    }

    /**
     * Bodegas del ERP para el ingreso, con las sedes de Great Baby primero
     * (mismo criterio que la carga de inventario: el catálogo de SIIGO trae
     * bodegas de otras empresas y la primera alfabética era ajena).
     */
    private static function bodegasErp(): array
    {
        $sede = fn ($b) => $b->bodega_id === null && $b->responsable_user_id !== null;

        return \App\Modules\Dropi\Models\InventarioUbicacion::query()
            ->where(fn ($q) => $q->where('activa', true)->orWhereNull('activa'))
            ->orderBy('nombre')
            ->get(['id', 'nombre', 'codigo', 'bodega_id', 'pasillo', 'estante', 'nivel', 'responsable_user_id'])
            ->filter(fn ($b) => $b->esBodega())
            ->sortBy([
                fn ($a, $b) => ($sede($b) ? 1 : 0) <=> ($sede($a) ? 1 : 0),
                fn ($a, $b) => strcasecmp($a->nombre, $b->nombre),
            ])
            ->values()
            ->map(fn ($b) => ['id' => $b->id, 'label' => "{$b->nombre} ({$b->codigo})", 'sede' => $sede($b)])
            ->all();
    }

    /** Procesa la siguiente tanda. La pantalla lo llama en bucle hasta que no queden. */
    public function procesar(Carga $carga, EjecutarOperacionDropi $ejecutar): JsonResponse
    {
        abort_unless($carga->estado === Carga::PROCESANDO, 422, 'La carga no está en proceso.');

        $lock = Cache::lock("dropi.carga.{$carga->id}", 120);
        if (! $lock->get()) {
            return response()->json(['ocupado' => true] + $this->avance($carga));
        }
        try {
            // Por tiempo y no por cantidad: cada producto son 3-5 llamadas a
            // Dropi (~2-6 s); se para al pasar el presupuesto y la pantalla
            // vuelve a llamar. Siempre se hace al menos uno.
            $desde = microtime(true);
            foreach ($carga->operaciones()->where('estado', Op::LISTO)->limit(self::TANDA_MAX)->get() as $op) {
                $ejecutar->handle($op);
                if (microtime(true) - $desde > self::SEGUNDOS_POR_TANDA) {
                    break;
                }
            }
            if (! $carga->operaciones()->where('estado', Op::LISTO)->exists()) {
                $carga->forceFill(['estado' => Carga::TERMINADO, 'terminado_at' => now()])->save();
            }
        } finally {
            $lock->release();
        }

        return response()->json($this->avance($carga->refresh()));
    }

    /** Vuelve a dejar en cola las que fallaron (por ejemplo, si se cayó la sesión de Dropi). */
    public function reintentar(Carga $carga): RedirectResponse
    {
        abort_unless($carga->estado === Carga::TERMINADO, 422, 'Solo se reintenta una carga terminada.');
        $n = $carga->operaciones()->where('estado', Op::ERROR)->update(['estado' => Op::LISTO, 'error' => null]);
        if ($n > 0) {
            $carga->forceFill(['estado' => Carga::PROCESANDO, 'terminado_at' => null])->save();
        }

        return back();
    }

    // ───────────────────────── internos ─────────────────────────

    private function nuevaCarga(string $origen, string $concepto, string $modo, ?string $archivo, array $ops, array $extra = []): Carga
    {
        return DB::transaction(function () use ($origen, $concepto, $modo, $archivo, $ops, $extra) {
            $carga = Carga::create($extra + [
                'numero' => Carga::siguienteNumero(),
                'origen' => $origen,
                'archivo_nombre' => $archivo,
                'modo' => $modo,
                'concepto' => $concepto,
                'bodega_dropi_id' => (int) config('dropi.web.bodega_id'),
                'defaults_crear' => self::defaultsVacios(),
                'estado' => Carga::BORRADOR,
                'user_id' => auth()->id(),
            ]);
            foreach ($ops as $op) {
                $carga->operaciones()->create($op + ['candidato' => $op['candidato'] ?? null]);
            }

            return $carga;
        });
    }

    /** Lista / revisar según lo que tenga la fila. Lo omitido no se toca. */
    private function recalcular(Op $op): void
    {
        if ($op->estado === Op::OMITIDO) {
            return;
        }
        $d = $op->detalle;
        $falta = [];
        if ($op->tipo === Op::ACTUALIZAR) {
            if (! $op->dropi_producto_id) {
                $falta[] = 'elegir el producto de Dropi';
            } elseif (! collect($d['lineas'] ?? [])->contains(fn ($l) => $l['cantidad'] !== null)) {
                $falta[] = 'escribir la cantidad de al menos una variación';
            }
        } else {
            if (trim((string) ($d['nombre'] ?? '')) === '') {
                $falta[] = 'el nombre';
            }
            if ((float) ($d['precio'] ?? 0) <= 0 || (float) ($d['sugerido'] ?? 0) <= 0) {
                $falta[] = 'el precio y el precio sugerido';
            }
            $valores = array_map(fn ($v) => mb_strtoupper(trim($v['valor'] ?? '')), $d['variaciones'] ?? []);
            if (in_array('', $valores, true) || count($valores) !== count(array_unique($valores))) {
                $falta[] = 'colores sin nombre o repetidos';
            }
            if (count($valores) === 1) {
                $falta[] = 'un producto con un solo color va sin variaciones (quita el color)';
            }
            if (! empty($d['categoria_nombre']) && empty($d['categoria']['id'])) {
                $falta[] = "una categoría de Dropi («{$d['categoria_nombre']}» no está allá)";
            }
        }
        $op->forceFill([
            'estado' => $falta ? Op::REVISAR : Op::LISTO,
            'motivo' => $falta ? 'Falta ' . implode(', ', $falta) . '.' : null,
        ])->save();
    }

    private function avance(Carga $carga): array
    {
        $c = $carga->operaciones()->selectRaw('estado, COUNT(*) n')->groupBy('estado')->pluck('n', 'estado');

        return [
            'estado' => $carga->estado,
            'pendientes' => (int) ($c[Op::LISTO] ?? 0),
            'ok' => (int) ($c[Op::OK] ?? 0),
            'errores' => (int) ($c[Op::ERROR] ?? 0),
        ];
    }

    /** Con la última página: cruza el Excel con el catálogo y deja el borrador editable. */
    private function terminarLectura(Carga $carga, array $catalogo): void
    {
        $ops = $this->planificador->planificar($carga->filas_excel ?? [], $catalogo, (int) $carga->bodega_dropi_id);
        $categorias = self::categoriasDe($catalogo);
        Cache::put('dropi.web.categorias', $categorias, now()->addDay());

        // La CATEGORIA de la plantilla viene por nombre: se busca entre las de
        //   Dropi. Si no está, el producto no se crea a ciegas: queda a revisar.
        foreach ($ops as &$op) {
            $nombreCat = $op['detalle']['categoria_nombre'] ?? null;
            if (($op['tipo'] ?? null) !== Op::CREAR || ! $nombreCat) {
                continue;
            }
            $cat = self::categoriaPorNombre($categorias, $nombreCat);
            $op['detalle']['categoria'] = $cat;
            if (! $cat) {
                $op['estado'] = Op::REVISAR;
                $op['motivo'] = trim(($op['motivo'] ?? '') . " La categoría «{$nombreCat}» no está en Dropi: escríbela como sale allá o déjala vacía para usar la de la carga.");
            }
        }
        unset($op);

        // El RACK de la plantilla tiene que ser una posición que ya exista en el
        //   ERP: un error de dedo no crea un rack falso, queda a revisar.
        $racksPorFila = collect($carga->filas_excel ?? [])->mapWithKeys(fn ($f) => [$f['fila'] => array_keys($f['racks'] ?? [])])->filter();
        if ($racksPorFila->isNotEmpty()) {
            $existen = LeerExcelProductosDropi::posicionesErp()->keys()->all();
            foreach ($ops as &$op) {
                $faltan = array_diff($racksPorFila[$op['fila']] ?? [], $existen);
                if ($faltan) {
                    $op['estado'] = Op::REVISAR;
                    $op['motivo'] = trim(($op['motivo'] ?? '') . ' El rack ' . implode(', ', $faltan) . ' no existe en el ERP: escríbelo como en Inventario › Ubicaciones (ej. R12-S1-N1) o déjalo vacío.');
                }
            }
            unset($op);
        }

        DB::transaction(function () use ($carga, $ops, $categorias) {
            foreach ($ops as $op) {
                $carga->operaciones()->create($op + ['candidato' => $op['candidato'] ?? null]);
            }
            $carga->forceFill([
                'estado' => Carga::BORRADOR,
                'lectura' => ($carga->lectura ?? []) + ['categorias' => $categorias],
            ])->save();
        });
    }

    private function avanceLectura(Carga $carga): array
    {
        $l = $carga->lectura ?? [];

        return [
            'estado' => $carga->estado,
            'leidos' => (int) ($l['leidos'] ?? 0),
            'privados' => (bool) ($l['privados'] ?? false),
        ];
    }

    private static function archivoCatalogo(Carga $carga): string
    {
        return "dropi-cargas/catalogo-{$carga->id}.json";
    }

    /**
     * Categorías que ya usan los productos de la cuenta (Dropi no expone la
     * lista suelta): las de la lectura de esta carga, o las últimas vistas;
     * si nunca se leyó el catálogo, una página de cada lista (~6 s).
     */
    private function categorias(Carga $carga): array
    {
        if (! empty($carga->lectura['categorias'])) {
            return $carga->lectura['categorias'];
        }

        return Cache::remember('dropi.web.categorias', now()->addDay(), fn () => self::categoriasDe(array_merge(
            $this->dropi->catalogoPagina(false, 0),
            $this->dropi->catalogoPagina(true, 0),
        )));
    }

    private static function categoriasDe(array $catalogo): array
    {
        return collect($catalogo)->flatMap(fn ($p) => $p['categories'] ?? [])
            ->unique('id')->sortBy('name')
            ->map(fn ($c) => ['id' => (int) $c['id'], 'name' => $c['name'], 'parent_category' => (int) ($c['parent_category'] ?? 0)])
            ->values()->all();
    }

    private static function defaultsVacios(): array
    {
        return ['categoria' => null, 'peso' => null, 'largo' => null, 'ancho' => null, 'alto' => null, 'privado' => false, 'garantia_dias' => 10, 'garantia_texto' => null];
    }

    /** La categoría de Dropi con ese nombre, sin importar mayúsculas ni tildes. */
    public static function categoriaPorNombre(array $categorias, string $nombre): ?array
    {
        $n = PlanificarCargaDropi::norm($nombre);

        return collect($categorias)->first(fn ($c) => PlanificarCargaDropi::norm((string) $c['name']) === $n);
    }

    /**
     * Lo que le falta a la carga para crear productos. Lo que cada fila trae de
     * la plantilla (categoría, peso, medidas) no se pide en los datos de la carga.
     *
     * @param  iterable<Op>|null  $crear  las filas a crear que se van a mandar
     */
    private static function faltaEnDefaults(?array $d, ?iterable $crear = null): ?string
    {
        $crear = collect($crear ?? [null]);
        $cubre = fn (string $k) => $crear->every(fn ($op) => $op !== null && ! empty($op->detalle[$k]));

        $falta = [];
        if (empty($d['categoria']['id']) && ! $cubre('categoria')) {
            $falta[] = 'la categoría';
        }
        foreach (['peso' => 'el peso', 'largo' => 'el largo', 'ancho' => 'el ancho', 'alto' => 'el alto'] as $k => $txt) {
            if ((float) ($d[$k] ?? 0) <= 0 && ! $cubre($k)) {
                $falta[] = $txt;
            }
        }
        if (trim((string) ($d['garantia_texto'] ?? '')) === '') {
            $falta[] = 'el texto de las garantías';
        }

        return $falta ? implode(', ', $falta) : null;
    }
}
