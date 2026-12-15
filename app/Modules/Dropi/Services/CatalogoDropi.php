<?php

namespace App\Modules\Dropi\Services;

use App\Modules\Dropi\Actions\VincularProductoDropi;
use App\Modules\Dropi\Clients\DropiApiClient;
use App\Modules\Dropi\Clients\DropiWebClient;
use App\Modules\Dropi\Models\DropiPedidoItem;
use App\Modules\Dropi\Models\DropiVinculoProducto;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Dropi\Models\ProductoVariante;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;

/**
 * «Traer productos de Dropi»: lee el catálogo propio por la API oficial y lo
 * enlaza con el del ERP, para que los pedidos que esperaban producto lo tengan.
 *
 * Tres pasos y sólo el último escribe:
 *
 *   1. `actualizar()` lee de Dropi y guarda una FOTO en storage. Es lo lento
 *      (páginas de 40 y Dropi pide esperar ~30 s cada pocas llamadas), por eso
 *      corre en un job o en consola y no en la petición web.
 *   2. `previsualizar()` cruza esa foto con el ERP y dice qué pasaría con cada
 *      llave. No toca nada.
 *   3. `vincular()` hace los vínculos que la vista previa dio por seguros, con
 *      la misma acción que la pantalla «Productos sin vincular», que además
 *      reasigna los ítems de pedidos que esperaban y libera los que ya tienen stock.
 *
 * Lo que NO hace: traer stock (la verdad es el kardex del ERP). Los precios
 * sí se guardan en la ficha desde el 29-nov-2026 (SincronizarPreciosDropi). Crear productos lo hace
 * aparte CrearProductosNuevosDropi, y sólo para las llaves «nuevo» que ya
 * frenan pedidos.
 */
class CatalogoDropi
{
    public const FOTO = 'dropi/catalogo.json';

    /**
     * Índice para BUSCAR (7-dic-2026, video de bodega: buscaban «yj388-68», el
     * SKU de Dropi del carro con engranajes, y «Buscar producto» no lo hallaba).
     *
     * La foto se lee con el filtro de nuestra bodega y Dropi así sólo devuelve
     * lo que tiene stock: 159 productos de 677. Lo que está en cero no sale en
     * la foto y por su SKU de Dropi no se encontraba. Quitar el filtro de la foto
     * cambiaría precios, vínculos y stock de todo lo que la lee; por eso la foto
     * sigue igual y esto es aparte: id, nombre, SKU y llaves de todo lo que Dropi
     * ha mostrado alguna vez. Sólo crece (lo que deja de salir se queda) y sólo
     * lo lee la búsqueda.
     *
     * 9-dic-2026 (Samuel: «volverle a poner los productos que no tienen stock»):
     * cada producto guarda además su `ficha` completa (como la deja `resumir()`)
     * y cuándo se vio. Con eso «Mis productos en Dropi» vuelve a mostrar, con
     * stock 0, lo que no salió en la foto. Ver `sinStockDelIndice()`.
     */
    public const INDICE = 'dropi/catalogo-indice.json';

    /** Contador del menú de /admin («Productos de Dropi»), guardado un minuto. */
    public const CACHE_BADGE = 'dropi:catalogo:badge';

    /** Tope de páginas: 40 × 50 = 2.000 productos. Si se llega, algo está mal. */
    private const MAX_PAGINAS = 50;

    /*
     * Ritmo con Dropi (medido el 6-nov): ~5 llamadas seguidas y responde 429
     * «Too Many Attempts» pidiendo 30 s. El cliente reintenta 3 veces, que con
     * la ventana ya gastada no alcanza; esto es una lectura de fondo, así que
     * va despacio a propósito.
     */
    private const PAUSA_ENTRE_PAGINAS_S = 6;
    private const ESPERA_SI_LIMITA_S = 30;
    private const INTENTOS_POR_PAGINA = 5;

    public function __construct(protected DropiWebClient $cliente) {}

    /**
     * Lee el catálogo propio de Dropi y guarda la foto.
     *
     * @return array{productos: int, leido_at: string}
     */
    public function actualizar(): array
    {
        if (! $this->cliente instanceof DropiApiClient) {
            throw new \RuntimeException('Traer productos de Dropi necesita la API oficial: ponga DROPI_DRIVER=api y DROPI_API_KEY en el .env.');
        }

        $bodega = config('dropi.api.bodega_id');
        $dueno = config('dropi.api.proveedor_id');
        if (! $bodega) {
            throw new \RuntimeException('Falta DROPI_BODEGA_ID en el .env: es la bodega de Great Baby en Dropi.');
        }

        $productos = [];
        $porPagina = 40;
        for ($pagina = 0; $pagina < self::MAX_PAGINAS; $pagina++) {
            if ($pagina > 0) {
                Sleep::for(self::PAUSA_ENTRE_PAGINAS_S)->seconds();
            }
            $lote = $this->pagina($pagina * $porPagina, $porPagina, (int) $bodega);
            foreach ($lote as $p) {
                // Otro proveedor en la misma bodega: no es nuestro catálogo.
                if ($dueno && (int) ($p['user']['id'] ?? 0) !== (int) $dueno) {
                    continue;
                }
                $productos[(int) $p['id']] = self::resumir($p);
            }
            if (count($lote) < $porPagina) {
                break;
            }
        }

        $foto = ['leido_at' => now()->toIso8601String(), 'productos' => array_values($productos)];
        Storage::disk('local')->put(self::FOTO, json_encode($foto, JSON_UNESCAPED_UNICODE));
        \Illuminate\Support\Facades\Cache::forget(self::CACHE_BADGE);

        // Lo leído también queda para buscar. Si el índice falla, la foto ya quedó.
        try {
            $this->sumarAlIndice($foto['productos']);
        } catch (\Throwable $e) {
            report($e);
        }

        // 29-nov-2026 · los precios de Dropi sí pasan a la ficha (Samuel), y con
        // ellos el costo que estaba en cero. El stock sigue sin traerse.
        $precios = app(\App\Modules\Dropi\Actions\SincronizarPreciosDropi::class)->handle($foto);

        return ['productos' => count($productos), 'leido_at' => $foto['leido_at'], 'precios' => $precios];
    }

    /**
     * Lee TODO el catálogo propio de Dropi, sin el filtro de bodega (también lo
     * que está en cero), y lo suma al índice de búsqueda. No toca la foto ni los
     * precios. Es lento (≈17 páginas): corre en consola, `dropi:indice-catalogo`.
     *
     * @return array{leidos: int, indice: int}
     */
    public function actualizarIndiceCompleto(): array
    {
        if (! $this->cliente instanceof DropiApiClient) {
            throw new \RuntimeException('Leer Dropi necesita la API oficial: ponga DROPI_DRIVER=api y DROPI_API_KEY en el .env.');
        }
        $dueno = config('dropi.api.proveedor_id');

        $productos = [];
        $porPagina = 40;
        for ($pagina = 0; $pagina < self::MAX_PAGINAS; $pagina++) {
            if ($pagina > 0) {
                Sleep::for(self::PAUSA_ENTRE_PAGINAS_S)->seconds();
            }
            $lote = $this->pagina($pagina * $porPagina, $porPagina, null);
            foreach ($lote as $p) {
                if ($dueno && (int) ($p['user']['id'] ?? 0) !== (int) $dueno) {
                    continue;
                }
                $productos[(int) $p['id']] = self::resumir($p);
            }
            if (count($lote) < $porPagina) {
                break;
            }
        }

        return ['leidos' => count($productos), 'indice' => $this->sumarAlIndice(array_values($productos), completo: true)];
    }

    /**
     * Lo último creado en Dropi: UNA página sin filtro de bodega (salen primero
     * los ids más nuevos), sumada al índice. La foto no trae lo que está en cero,
     * y un producto recién creado nace así: GB-019 y BICI-001 no llegaban al ERP,
     * y sin ficha no se les podía hacer la compra (14-dic-2026).
     *
     * @return int productos propios en la página
     */
    public function leerRecientes(): int
    {
        if (! $this->cliente instanceof DropiApiClient) {
            throw new \RuntimeException('Leer Dropi necesita la API oficial: ponga DROPI_DRIVER=api y DROPI_API_KEY en el .env.');
        }
        $dueno = config('dropi.api.proveedor_id');

        // Va justo después de la lectura por bodega: el mismo ritmo entre páginas.
        Sleep::for(self::PAUSA_ENTRE_PAGINAS_S)->seconds();
        $productos = collect($this->pagina(0, 40, null))
            ->filter(fn ($p) => ! $dueno || (int) ($p['user']['id'] ?? 0) === (int) $dueno)
            ->map(fn ($p) => self::resumir($p))->values()->all();
        $this->sumarAlIndice($productos);

        return count($productos);
    }

    /**
     * El índice de búsqueda: [id => {id, nombre, sku, llaves: [llave…]}]. Vacío si
     * no existe o no se puede leer: la búsqueda sigue con la foto, como antes.
     *
     * @return array<int, array{id: int, nombre: string, sku: ?string, llaves: list<string>}>
     */
    public function indice(): array
    {
        $datos = $this->leerIndice();

        return is_array($datos['productos'] ?? null) ? $datos['productos'] : [];
    }

    /** El archivo del índice tal cual, o [] si no existe o está dañado. */
    private function leerIndice(): array
    {
        if (! Storage::disk('local')->exists(self::INDICE)) {
            return [];
        }
        $datos = json_decode((string) Storage::disk('local')->get(self::INDICE), true);

        return is_array($datos) ? $datos : [];
    }

    /**
     * Suma productos (como los deja `resumir()`) al índice: el que ya estaba se
     * actualiza, el que no vino se queda. Con `$completo` (la lectura sin filtro
     * de bodega) queda anotado cuándo se vio el catálogo entero.
     *
     * `nuevo` marca lo que apareció en Dropi después de una lectura completa: lo
     * que ya existía entonces (cientos de productos viejos en cero) no lo es.
     *
     * @param  list<array>  $productos
     * @return int productos en el índice
     */
    private function sumarAlIndice(array $productos, bool $completo = false): int
    {
        $datos = $this->leerIndice();
        $indice = is_array($datos['productos'] ?? null) ? $datos['productos'] : [];
        $ahora = now()->toIso8601String();
        foreach ($productos as $p) {
            $indice[(int) $p['id']] = [
                'id' => (int) $p['id'],
                'nombre' => (string) $p['nombre'],
                'sku' => $p['sku'] ?? null,
                'llaves' => array_values(array_column($p['llaves'] ?? [], 'llave')),
                'ficha' => $p,
                'visto_at' => $ahora,
                'nuevo' => isset($indice[(int) $p['id']])
                    ? (bool) ($indice[(int) $p['id']]['nuevo'] ?? false)
                    : isset($datos['completo_at']),
            ];
        }
        Storage::disk('local')->put(self::INDICE, json_encode([
            'actualizado_at' => $ahora,
            'completo_at' => $completo ? $ahora : ($datos['completo_at'] ?? null),
            'productos' => $indice,
        ], JSON_UNESCAPED_UNICODE));

        return count($indice);
    }

    /**
     * Alguien pidió la ficha de un producto viejo que está en cero: desde ya
     * cuenta como los recién creados, que son los que llegan a «Crear en el ERP»
     * (14-dic-2026, «¿Por qué no sale?»). False si Dropi no lo mostró en la última
     * lectura completa: está archivado o ya no existe.
     */
    public function pedirFicha(int $dropiId): bool
    {
        $datos = $this->leerIndice();
        $e = $datos['productos'][$dropiId] ?? null;
        if (! is_array($e['ficha']['llaves'] ?? null) || ! self::siguePublicado($e, $datos['completo_at'] ?? null)) {
            return false;
        }
        if (empty($e['nuevo'])) {
            $datos['productos'][$dropiId]['nuevo'] = true;
            Storage::disk('local')->put(self::INDICE, json_encode($datos, JSON_UNESCAPED_UNICODE));
        }

        return true;
    }

    /** ¿Dropi lo mostró en la última lectura completa o después? Lo archivado deja de salir. */
    public static function siguePublicado(array $entrada, ?string $completoAt): bool
    {
        return ! $completoAt || (isset($entrada['visto_at'])
            && \Illuminate\Support\Carbon::parse($entrada['visto_at'])->gte(\Illuminate\Support\Carbon::parse($completoAt)));
    }

    /**
     * Lo que Dropi tiene con ese texto en el nombre, la referencia o el id, esté
     * o no en cero. Si la referencia o el id son exactos, sólo esos.
     *
     * @return list<array{id: int, nombre: string, sku: ?string, llaves: list<string>, en_cero: bool, stock: array<string, int>, privado: bool, publicado: bool, variaciones: array<string, ?string>}>
     */
    public function buscar(string $texto): array
    {
        $t = mb_strtolower(trim($texto));
        if (mb_strlen($t) < 2) {
            return [];
        }
        $datos = $this->leerIndice();
        $foto = collect($this->foto()['productos'] ?? [])->keyBy('id');
        $todos = collect($datos['productos'] ?? [])->map(fn ($e) => [
            'id' => (int) $e['id'], 'nombre' => (string) $e['nombre'], 'sku' => $e['sku'] ?? null,
            'llaves' => $e['ficha']['llaves'] ?? array_map(fn ($ll) => ['llave' => $ll], $e['llaves'] ?? []),
            'privado' => (bool) ($e['ficha']['privado'] ?? false),
            'publicado' => self::siguePublicado($e, $datos['completo_at'] ?? null),
            'en_foto' => false,
        ])->keyBy('id')->replace($foto->map(fn ($p) => [
            'id' => (int) $p['id'], 'nombre' => (string) $p['nombre'], 'sku' => $p['sku'] ?? null,
            'llaves' => $p['llaves'], 'privado' => (bool) ($p['privado'] ?? false), 'publicado' => true, 'en_foto' => true,
        ]));

        $exactos = $todos->filter(fn ($p) => mb_strtolower(trim((string) $p['sku'])) === $t || (string) $p['id'] === $t);
        $coinciden = $exactos->isNotEmpty() ? $exactos
            : (mb_strlen($t) < 3 ? collect() : $todos->filter(fn ($p) => str_contains(mb_strtolower($p['nombre'] . ' ' . $p['sku']), $t)));

        return $coinciden->map(function (array $p) {
            $stock = [];
            $variaciones = [];
            foreach ($p['llaves'] as $ll) {
                // Fuera de la foto es porque nuestra bodega lo tiene en cero.
                $stock[$ll['llave']] = $p['en_foto'] ? (int) ($ll['stock'] ?? 0) : 0;
                $variaciones[$ll['llave']] = $ll['variacion'] ?? null;
            }

            return [
                'id' => $p['id'], 'nombre' => $p['nombre'], 'sku' => $p['sku'], 'llaves' => array_keys($stock),
                'en_cero' => array_sum($stock) <= 0, 'stock' => $stock, 'privado' => $p['privado'],
                'publicado' => $p['publicado'], 'variaciones' => $variaciones,
            ];
        })->values()->all();
    }

    /**
     * Lo del índice que no salió en la foto, con stock 0 en cada llave: la foto
     * va filtrada por nuestra bodega y Dropi así deja fuera lo que está en cero.
     *
     * Sólo cuenta lo que trae `ficha` (lo indexado antes del 9-dic no la tiene
     * hasta la próxima `dropi:indice-catalogo`) y lo que se vio en la última
     * lectura completa o después: lo que se archivó en Dropi deja de salir ahí
     * y así no vuelve a aparecer aunque el índice lo guarde para buscar.
     *
     * @param  array<int, array>  $enFoto  productos de la foto
     * @param  bool  $soloNuevos  sólo lo creado en Dropi después de una lectura completa
     * @return list<array> como los deja `resumir()`
     */
    private function sinStockDelIndice(array $enFoto, bool $soloNuevos = false): array
    {
        $datos = $this->leerIndice();
        $desde = isset($datos['completo_at']) ? \Illuminate\Support\Carbon::parse($datos['completo_at']) : null;
        $yaEstan = array_flip(array_map(fn ($p) => (int) $p['id'], $enFoto));

        $faltan = [];
        foreach (($datos['productos'] ?? []) as $id => $e) {
            $ficha = $e['ficha'] ?? null;
            if (! is_array($ficha) || ! is_array($ficha['llaves'] ?? null) || isset($yaEstan[(int) $id])) {
                continue;
            }
            if ($soloNuevos && empty($e['nuevo'])) {
                continue;
            }
            if ($desde && (! isset($e['visto_at']) || \Illuminate\Support\Carbon::parse($e['visto_at'])->lt($desde))) {
                continue;
            }
            $ficha['llaves'] = array_map(fn ($ll) => array_merge($ll, ['stock' => 0]), $ficha['llaves']);
            $faltan[] = $ficha;
        }

        return $faltan;
    }

    /**
     * Lo creado hace poco en Dropi que todavía está en cero: no sale en la foto,
     * pero sí tiene que poder crearse en el ERP. Si el índice falla, nada.
     *
     * @return list<array> como los deja `resumir()`
     */
    public function nuevosSinStock(): array
    {
        $foto = $this->foto();
        if (! $foto) {
            return [];
        }

        try {
            return $this->sinStockDelIndice($foto['productos'], soloNuevos: true);
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * Anota en la foto y en el índice que unos productos quedaron ocultos
     * (privados) o visibles en Dropi, para que «Mis productos en Dropi» lo
     * muestre ya y no hasta la próxima lectura (10-dic-2026).
     *
     * @param  list<int>  $ids
     */
    public static function anotarPrivado(array $ids, bool $privado): void
    {
        $ids = array_flip(array_map('intval', $ids));
        $disco = Storage::disk('local');

        if ($disco->exists(self::FOTO)) {
            $foto = json_decode((string) $disco->get(self::FOTO), true);
            if (is_array($foto['productos'] ?? null)) {
                foreach ($foto['productos'] as &$p) {
                    if (isset($ids[(int) $p['id']])) {
                        $p['privado'] = $privado;
                    }
                }
                unset($p);
                $disco->put(self::FOTO, json_encode($foto, JSON_UNESCAPED_UNICODE));
            }
        }

        if ($disco->exists(self::INDICE)) {
            $datos = json_decode((string) $disco->get(self::INDICE), true);
            if (is_array($datos['productos'] ?? null)) {
                foreach ($datos['productos'] as $id => &$e) {
                    if (isset($ids[(int) $id]) && is_array($e['ficha'] ?? null)) {
                        $e['ficha']['privado'] = $privado;
                    }
                }
                unset($e);
                $disco->put(self::INDICE, json_encode($datos, JSON_UNESCAPED_UNICODE));
            }
        }
    }

    /** Una página, esperando lo que Dropi pida si responde «Too Many Attempts». Sin bodega, todo el catálogo. */
    private function pagina(int $desde, int $porPagina, ?int $bodega): array
    {
        for ($intento = 1; ; $intento++) {
            try {
                return $this->cliente->productosCrudos($desde, $porPagina, $bodega ? ['warehouse_id' => $bodega] : []);
            } catch (\Throwable $e) {
                // 429 «Too Many Attempts», o Dropi que tarda más de 30 s en una
                // página pesada (visto el 6-nov: cURL 28 con 73 KB recibidos).
                // Las dos se pasan esperando; cualquier otra cosa es un error de verdad.
                $limitado = $e instanceof \RuntimeException
                    && (str_contains($e->getMessage(), 'Too Many Attempts') || str_contains($e->getMessage(), 'HTTP 429'));
                $lento = $e instanceof \Illuminate\Http\Client\ConnectionException;
                if (! ($limitado || $lento) || $intento >= self::INTENTOS_POR_PAGINA) {
                    throw $e;
                }
                Sleep::for(self::ESPERA_SI_LIMITA_S)->seconds();
            }
        }
    }

    /** @return array{leido_at: string, productos: array<int, array>}|null */
    public function foto(): ?array
    {
        if (! Storage::disk('local')->exists(self::FOTO)) {
            return null;
        }

        return json_decode(Storage::disk('local')->get(self::FOTO), true) ?: null;
    }

    /**
     * Qué pasaría con cada llave de la foto. Estados:
     *   · vinculado — ya tiene vínculo; no se toca.
     *   · enlazar   — hay destino seguro en el ERP; `vincular()` lo hace.
     *   · revisar   — hay algo parecido pero no es seguro; se hace a mano.
     *   · nuevo     — no existe en el ERP (si frena pedidos, lo crea CrearProductosNuevosDropi).
     *   · sin_catalogo — llave que traen pedidos sin producto pero que no está
     *                    en el catálogo activo de Dropi (archivados, borrados).
     *
     * Cada fila dice cuántos pedidos ACTIVOS esperan esa llave sin producto.
     *
     * @return array{filas: array<int, array>, resumen: array<string, int>, leido_at: ?string}
     */
    public function previsualizar(): array
    {
        // Sin lectura de Dropi igual se listan las llaves que esperan en pedidos
        // (grupo «fuera del catálogo»): es lo que hacía «Productos sin vincular»,
        // que se quitó, y no puede depender de que alguien haya leído Dropi antes.
        $foto = $this->foto();
        $productos = array_merge($foto['productos'] ?? [], $this->nuevosSinStock());

        // SKUs que Dropi repite en varios productos: por SKU no se puede decidir.
        $conteoSku = [];
        foreach ($productos as $p) {
            if ($p['sku_valido']) {
                $k = self::norm($p['sku']);
                $conteoSku[$k] = ($conteoSku[$k] ?? 0) + 1;
            }
        }

        $refs = Producto::query()->get(['id', 'referencia', 'nombre', 'desglose_stock'])
            ->keyBy(fn ($p) => self::norm($p->referencia));
        $porNombre = Producto::query()->get(['id', 'referencia', 'nombre'])->groupBy(fn ($p) => self::norm($p->nombre));
        $vinculos = DropiVinculoProducto::query()->with(['variante.producto', 'producto'])->get()->keyBy('sku_dropi');
        $porVariacion = ProductoVariante::query()->whereNotNull('dropi_variacion_id')->get()->keyBy('dropi_variacion_id');

        $esperando = self::pedidosEsperando();
        $recetas = CombosDropi::recetas(collect($productos)->flatMap(fn ($p) => array_column($p['llaves'], 'llave'))->all());

        $filas = [];
        foreach ($productos as $p) {
            $erp = $p['sku_valido'] && ($conteoSku[self::norm($p['sku'])] ?? 0) === 1
                ? $refs->get(self::norm($p['sku']))
                : null;
            $repetido = $p['sku_valido'] && ($conteoSku[self::norm($p['sku'])] ?? 0) > 1;

            foreach ($p['llaves'] as $ll) {
                $fila = [
                    'dropi_id' => $p['id'],
                    'nombre' => $p['nombre'],
                    'tipo' => $p['tipo'],
                    'sku' => $p['sku'],
                    'llave' => $ll['llave'],
                    'variacion' => $ll['variacion'],
                    'stock_dropi' => $ll['stock'],
                    'precio_dropi' => $ll['precio'],
                    'estado' => 'nuevo',
                    'destino' => null,        // ['tipo' => 'variante'|'producto', 'id' => int]
                    'destino_label' => null,
                    'motivo' => null,
                    'pedidos_esperando' => $esperando[$ll['llave']]['pedidos'] ?? 0,
                ];

                $v = $vinculos->get($ll['llave']);
                if (isset($recetas[$ll['llave']])) {
                    // Combo armado con piezas (5-dic-2026): no se enlaza a un solo producto.
                    $fila['estado'] = 'vinculado';
                    $fila['destino_label'] = 'Combo: ' . collect($recetas[$ll['llave']])->map(fn ($r) => $r['cantidad'] . '× ' . $r['nombre'])->implode(' + ');
                } elseif ($v) {
                    $fila['estado'] = 'vinculado';
                    $fila['destino_label'] = $v->variante_id
                        ? trim(($v->variante?->producto?->referencia ?? '') . ' · ' . ($v->variante?->codigo_barras ?? ''))
                        : ($v->producto?->referencia ?? '') . ' · sin variantes';
                } elseif ($ll['variacion_id'] && ($var = $porVariacion->get((string) $ll['variacion_id']))) {
                    $fila['estado'] = 'enlazar';
                    $fila['destino'] = ['tipo' => 'variante', 'id' => $var->id];
                    $fila['destino_label'] = $var->codigo_barras;
                    $fila['motivo'] = 'misma variación de Dropi';
                } elseif ($erp && ! $erp->desglose_stock) {
                    $fila['estado'] = 'enlazar';
                    $fila['destino'] = ['tipo' => 'producto', 'id' => $erp->id];
                    $fila['destino_label'] = $erp->referencia . ' · sin variantes';
                    $fila['motivo'] = 'misma referencia';
                } elseif ($erp) {
                    $fila['estado'] = 'revisar';
                    $fila['destino_label'] = $erp->referencia;
                    $fila['motivo'] = 'el producto del ERP lleva el stock por variante: elegir la variante a mano';
                } elseif ($repetido) {
                    $fila['estado'] = 'revisar';
                    $fila['motivo'] = "Dropi usa el SKU «{$p['sku']}» en varios productos";
                } elseif (($candidatos = $porNombre->get(self::norm($p['nombre']))) && $candidatos->count() === 1) {
                    // Mismo nombre, otra referencia: se sugiere, no se enlaza solo.
                    $fila['estado'] = 'revisar';
                    $fila['destino_label'] = $candidatos->first()->referencia;
                    $fila['motivo'] = 'mismo nombre, otra referencia';
                }

                $filas[] = $fila;
            }
        }

        // Llaves que esperan en pedidos y no salieron del catálogo: también se
        // vinculan desde aquí, para no tener que ir a «Productos sin vincular».
        $enCatalogo = array_flip(array_column($filas, 'llave'));
        foreach (self::llavesSinProducto() as $it) {
            if (isset($enCatalogo[$it['llave']])) {
                continue;
            }
            $filas[] = [
                'dropi_id' => null, 'nombre' => $it['nombre'] ?? $it['llave'], 'tipo' => '', 'sku' => null,
                'llave' => $it['llave'], 'variacion' => $it['variacion'], 'stock_dropi' => null, 'precio_dropi' => null,
                'estado' => 'sin_catalogo', 'destino' => null, 'destino_label' => null,
                'motivo' => $foto
                    ? 'llega en pedidos pero no está en el catálogo activo de Dropi'
                    : 'llega en pedidos; lea Dropi para cruzarlo con el catálogo',
                'pedidos_esperando' => $esperando[$it['llave']]['pedidos'] ?? 0,
            ];
        }

        $resumen = ['vinculado' => 0, 'enlazar' => 0, 'revisar' => 0, 'nuevo' => 0, 'sin_catalogo' => 0];
        foreach ($filas as $f) {
            $resumen[$f['estado']]++;
        }
        $resumen['productos'] = count($productos);
        $resumen['llaves'] = count($filas);
        $resumen['con_pedidos'] = count(array_filter($filas, fn ($f) => $f['pedidos_esperando'] > 0 && $f['estado'] !== 'vinculado'));

        return ['filas' => $filas, 'resumen' => $resumen, 'leido_at' => $foto['leido_at'] ?? null];
    }

    /**
     * Hace los vínculos que la vista previa dio por seguros (estado «enlazar»).
     *
     * @return array{vinculos: int, items: int, pedidos_liberados: int, errores: array<int, string>}
     */
    public function vincular(?int $userId): array
    {
        $accion = VincularProductoDropi::make();
        $out = ['vinculos' => 0, 'items' => 0, 'pedidos_liberados' => 0, 'errores' => []];

        foreach ($this->previsualizar()['filas'] as $f) {
            if ($f['estado'] !== 'enlazar') {
                continue;
            }
            $nombres = ['producto_nombre' => mb_substr($f['nombre'], 0, 150), 'variacion' => $f['variacion'] ? mb_substr($f['variacion'], 0, 80) : null];
            try {
                $r = $f['destino']['tipo'] === 'producto'
                    ? $accion->aProducto($f['llave'], $f['destino']['id'], $userId, $nombres)
                    : $accion->handle($f['llave'], $f['destino']['id'], $userId, $nombres);
                $out['vinculos']++;
                $out['items'] += $r['items'];
                $out['pedidos_liberados'] += $r['pedidos_liberados'];
            } catch (\Throwable $e) {
                $out['errores'][] = "{$f['llave']} ({$f['nombre']}): {$e->getMessage()}";
            }
        }
        \Illuminate\Support\Facades\Cache::forget(self::CACHE_BADGE);

        return $out;
    }

    /**
     * Vincula UNA llave a mano, desde la pantalla «Productos de Dropi».
     * `$destino` = `v:<id>` (variante) o `p:<id>` (producto agregado).
     *
     * @return array{items: int, pedidos_liberados: int}
     */
    public function vincularLlave(string $llave, string $destino, ?int $userId): array
    {
        [$tipo, $id] = array_pad(explode(':', $destino, 2), 2, null);
        if (! in_array($tipo, ['v', 'p'], true) || ! ctype_digit((string) $id)) {
            throw new \InvalidArgumentException('Destino no válido.');
        }

        // Nombre y variación de Dropi para la lista de vínculos: de la foto si
        // la llave está en el catálogo; si no, VincularProductoDropi lo toma del pedido.
        $nombres = [];
        foreach ($this->foto()['productos'] ?? [] as $p) {
            foreach ($p['llaves'] as $ll) {
                if ($ll['llave'] === $llave) {
                    $nombres = ['producto_nombre' => mb_substr($p['nombre'], 0, 150), 'variacion' => $ll['variacion'] ? mb_substr($ll['variacion'], 0, 80) : null];
                    break 2;
                }
            }
        }

        $accion = VincularProductoDropi::make();
        $r = $tipo === 'p'
            ? $accion->aProducto($llave, (int) $id, $userId, $nombres)
            : $accion->handle($llave, (int) $id, $userId, $nombres);
        \Illuminate\Support\Facades\Cache::forget(self::CACHE_BADGE);

        return $r;
    }

    /** Estados en que un pedido todavía no sale de bodega: ahí sí estorba no tener producto. */
    private const ESTADOS_ACTIVOS = ['pending', 'pendiente_inventario'];

    /** @return array<string, array{pedidos: int}> llave → pedidos activos esperando producto */
    private static function pedidosEsperando(): array
    {
        return DropiPedidoItem::query()
            ->whereNull('variante_id')->whereNull('producto_id')->whereNotNull('sku_dropi')
            ->whereHas('pedido', fn ($q) => $q->whereIn('estado', self::ESTADOS_ACTIVOS))
            ->selectRaw('sku_dropi, COUNT(DISTINCT pedido_id) as pedidos')
            ->groupBy('sku_dropi')
            ->get()
            ->mapWithKeys(fn ($r) => [$r->sku_dropi => ['pedidos' => (int) $r->pedidos]])
            ->all();
    }

    /** @return array<int, array{llave: string, nombre: ?string, variacion: ?string}> */
    private static function llavesSinProducto(): array
    {
        return DropiPedidoItem::query()
            ->whereNull('variante_id')->whereNull('producto_id')->whereNotNull('sku_dropi')
            ->selectRaw('sku_dropi, MAX(producto_nombre) as nombre, MAX(variacion) as variacion')
            ->groupBy('sku_dropi')
            ->get()
            ->map(fn ($r) => ['llave' => $r->sku_dropi, 'nombre' => $r->nombre, 'variacion' => $r->variacion])
            ->all();
    }

    /**
     * «Mis productos en Dropi»: el catálogo tal cual está en Dropi, producto por
     * producto, con cada variación y si ya está vinculada al ERP. Lee la foto y,
     * con stock 0, lo que el índice tiene y la foto no (ver `sinStockDelIndice()`).
     *
     * @return array{leido_at: ?string, productos: array<int, array>}
     */
    public function misProductos(): array
    {
        $foto = $this->foto();
        if (! $foto) {
            return ['leido_at' => null, 'productos' => []];
        }

        // Si el índice falla, la pantalla sigue con la foto, como antes del 9-dic.
        try {
            $foto['productos'] = array_merge($foto['productos'], $this->sinStockDelIndice($foto['productos']));
        } catch (\Throwable $e) {
            report($e);
        }

        $vinculos = DropiVinculoProducto::query()->with(['variante.producto', 'producto'])->get()->keyBy('sku_dropi');
        // Combos (5-dic-2026): una llave con receta ya sabe qué sacar del ERP.
        $recetas = CombosDropi::recetas(collect($foto['productos'])->flatMap(fn ($p) => array_column($p['llaves'], 'llave'))->all());

        $productos = array_map(function (array $p) use ($vinculos, $recetas) {
            $variaciones = array_map(function (array $ll) use ($vinculos, $recetas) {
                $v = $vinculos->get($ll['llave']);

                return $ll + [
                    'combo' => $recetas[$ll['llave']] ?? [],
                    'vinculado' => (bool) $v || isset($recetas[$ll['llave']]),
                    'erp' => $v ? ($v->variante_id
                        ? trim(($v->variante?->producto?->referencia ?? '') . ' · ' . ($v->variante?->codigo_barras ?? ''))
                        : ($v->producto?->referencia ?? '') . ' · ' . ($v->producto?->nombre ?? '')) : null,
                    // Para el selector de etiquetas de «Mis productos en Dropi».
                    'producto_erp' => $v ? ($v->variante?->producto_id ?? $v->producto_id) : null,
                    // Punto 5 de la reunión del 9-dic: el producto del ERP es por consignación.
                    'consignacion' => (bool) ($v?->variante?->producto?->consignacion ?? $v?->producto?->consignacion ?? false),
                    // Saldo en consignación (11-dic-2026): la llave del ERP de esta variación.
                    'llave_erp' => $v ? ($v->variante_id ? 'v:'.$v->variante_id : ($v->producto_id ? 'p:'.$v->producto_id : null)) : null,
                ];
            }, $p['llaves']);

            $precios = array_filter(array_column($variaciones, 'precio'), fn ($x) => $x !== null);
            $vinculadas = count(array_filter($variaciones, fn ($v) => $v['vinculado']));

            return [
                'id' => $p['id'],
                'nombre' => $p['nombre'],
                'tipo' => $p['tipo'],
                'sku' => $p['sku'],
                'privado' => $p['privado'],
                'consignacion' => in_array(true, array_column($variaciones, 'consignacion'), true),
                'categorias' => $p['categorias'] ?? [],
                'descripcion' => $p['descripcion'] ?? null,
                'stock' => array_sum(array_column($variaciones, 'stock')),
                'precio_min' => $precios ? min($precios) : null,
                'precio_max' => $precios ? max($precios) : null,
                'vinculo' => $vinculadas === 0 ? 'no' : ($vinculadas === count($variaciones) ? 'si' : 'parcial'),
                'variaciones' => $variaciones,
            ];
        }, $foto['productos']);

        usort($productos, fn ($a, $b) => strcasecmp($a['nombre'], $b['nombre']));

        return ['leido_at' => $foto['leido_at'], 'productos' => $productos];
    }

    /**
     * Los colores (o diseños, o tallas) que Dropi tiene de los productos que el
     * ERP maneja sin variantes, para escogerlos en una venta directa
     * (15-dic-2026). Sólo los que tienen al menos dos.
     *
     * No entran los combos ni las presentaciones de varias unidades («X 2
     * CAJAS»): no son un color, cambian cuánto sale del inventario.
     *
     * @return array<int, list<string>> id del producto del ERP → variaciones
     */
    public function variacionesPorProducto(): array
    {
        $porProducto = [];
        foreach ($this->misProductos()['productos'] as $p) {
            foreach ($p['variaciones'] as $v) {
                $nombre = trim((string) ($v['variacion'] ?? ''));
                // `llave_erp` «p:…» = vinculada al producto entero, no a una variante.
                if ($nombre === '' || $v['combo'] || ! str_starts_with((string) $v['llave_erp'], 'p:')
                    || DropiVinculoProducto::detectarUnidades($nombre) > 1) {
                    continue;
                }
                $porProducto[(int) $v['producto_erp']][mb_strtoupper($nombre)] ??= $nombre;
            }
        }

        return array_map('array_values', array_filter($porProducto, fn ($v) => count($v) > 1));
    }

    /** Lo que se guarda de cada producto de Dropi: lo justo para decidir y mostrar. */
    public static function resumir(array $p): array
    {
        $sku = trim((string) ($p['sku'] ?? ''));
        $variaciones = $p['variations'] ?? [];
        $llaves = [];

        if ($variaciones) {
            foreach ($variaciones as $v) {
                $llaves[] = [
                    'llave' => MapearPedidoDropiWeb::claveVinculo($v['id'] ?? null, null, null),
                    'variacion_id' => (int) $v['id'],
                    'variacion' => collect($v['attribute_values'] ?? [])->pluck('value')->filter()->implode(' / ') ?: null,
                    'precio' => isset($v['sale_price']) ? (float) $v['sale_price'] : null,
                    'precio_sugerido' => isset($v['suggested_price']) ? (float) $v['suggested_price'] : null,
                    'stock' => (int) collect($v['warehouse_product_variation'] ?? [])->sum('stock'),
                ];
            }
        } else {
            $llaves[] = [
                'llave' => MapearPedidoDropiWeb::claveVinculo(null, $sku, $p['id'] ?? null),
                'variacion_id' => null,
                'variacion' => null,
                'precio' => isset($p['sale_price']) ? (float) $p['sale_price'] : null,
                'precio_sugerido' => isset($p['suggested_price']) ? (float) $p['suggested_price'] : null,
                'stock' => (int) collect($p['warehouse_product'] ?? [])->sum('stock'),
            ];
        }

        $descripcion = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) ($p['description'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        return [
            'id' => (int) $p['id'],
            'nombre' => trim((string) ($p['name'] ?? '')),
            'tipo' => (string) ($p['type'] ?? ''),
            'sku' => $sku !== '' ? $sku : null,
            'sku_valido' => MapearPedidoDropiWeb::skuValido($sku),
            'privado' => (bool) ($p['privated_product'] ?? false),
            'categorias' => collect($p['categories'] ?? [])->pluck('name')->filter()->values()->all(),
            'descripcion' => $descripcion !== '' ? mb_substr($descripcion, 0, 400) : null,
            // La foto principal en el CDN de Dropi (2-dic-2026: el catálogo PDF
            //   para clientes); el listado sólo trae la principal.
            'foto' => self::fotoPrincipal($p['gallery'] ?? []),
            'llaves' => $llaves,
        ];
    }

    /** Ruta en el CDN de Dropi de la foto marcada como principal, o la primera. */
    public static function fotoPrincipal(array $galeria): ?string
    {
        $g = collect($galeria)->filter(fn ($f) => trim((string) ($f['urlS3'] ?? '')) !== '');
        $f = $g->firstWhere('main', true) ?? $g->first();

        return $f ? trim((string) $f['urlS3']) : null;
    }

    private static function norm(?string $s): string
    {
        $s = \Illuminate\Support\Str::ascii((string) $s);

        return mb_strtoupper(preg_replace('/\s+/', ' ', trim($s)));
    }
}
