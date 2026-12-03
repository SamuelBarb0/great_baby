<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Compras\Models\Importacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Marketing\Models\Lanzamiento;
use App\Modules\Solicitudes\Models\ProductoCaracteristica;
use App\Modules\Solicitudes\Models\Solicitud;
use App\Modules\Solicitudes\Models\SolicitudAdjunto;
use App\Modules\Solicitudes\Services\GestionSolicitudes;
use App\Modules\Tareas\Models\Tarea;
use App\Modules\Tareas\Services\GestionTareas;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * «Solicitudes» entre áreas (3-dic-2026, «Requerimientos Marketing V5», 3 y 4):
 * la bandeja de lo que le piden a mi área, lo que mi área pidió y el historial.
 * Las reglas viven en `GestionSolicitudes`.
 */
class SolicitudesController extends Controller implements HasMiddleware
{
    public function __construct(private GestionSolicitudes $solicitudes) {}

    public static function middleware(): array
    {
        return [
            new Middleware(function (Request $r, \Closure $next) {
                abort_unless(app(GestionSolicitudes::class)->puedeEntrar($r->user()), 403);

                return $next($r);
            }),
        ];
    }

    public function index(Request $r): Response
    {
        $u = $r->user();
        $root = $this->solicitudes->esRoot($u);
        $areas = Solicitud::areasDe($u);
        $vista = in_array($r->query('vista'), ['bandeja', 'enviadas', 'historial'], true) ? $r->query('vista') : 'bandeja';

        $base = Solicitud::query()->with(['responsable:id,name', 'creador:id,name'])->withCount('adjuntos');
        $filas = match ($vista) {
            // Lo que le piden a mi área (o a mí), abierto.
            'bandeja' => $base->whereNotIn('estado', Solicitud::CERRADAS)
                ->where(fn ($q) => $q->whereIn('area_responsable', $root ? array_keys(Solicitud::AREAS) : $areas)->orWhere('responsable_id', $u->id))
                ->get(),
            // Lo que yo o mi área pedimos, con lo cerrado del último mes.
            'enviadas' => $base->where(fn ($q) => $q->where('creado_por', $u->id)->orWhereIn('area_solicitante', $areas))
                ->where(fn ($q) => $q->whereNotIn('estado', Solicitud::CERRADAS)->orWhere('finalizada_en', '>=', now()->subDays(30)))
                ->get(),
            'historial' => null,
        };

        $datos = $vista === 'historial'
            ? $this->historial($r, $u, $root, $areas)
            : ['filas' => $this->filas($this->ordenar($filas))];

        $abierta = null;
        if ($id = (int) $r->query('abierta')) {
            $s = Solicitud::with(['responsable:id,name', 'creador:id,name', 'comentarios.autor:id,name', 'adjuntos.autor:id,name',
                'caracteristicas.producto:id,nombre,referencia', 'caracteristicas.autor:id,name', 'caracteristicas.importacion:id,numero', 'tarea:id,titulo,estado'])->find($id);
            if ($s && $this->solicitudes->puedeVer($s, $u)) {
                $abierta = $this->detalle($s, $u);
            }
        }

        $tareas = app(GestionTareas::class);

        return Inertia::render('Solicitudes/Index', [
            'vista' => $vista,
            'datos' => $datos,
            'abierta' => $abierta,
            'mis_areas' => $areas,
            'miembros' => collect(array_keys(Solicitud::AREAS))->mapWithKeys(fn ($a) => [
                $a => Solicitud::miembros($a)->map(fn (User $x) => ['id' => $x->id, 'nombre' => $x->name])->values(),
            ]),
            'puede_crear_tarea' => $tareas->dirige($u),
            'equipo_tareas' => $tareas->dirige($u) ? $tareas->equipo()->map(fn (User $x) => ['id' => $x->id, 'nombre' => $x->name])->values() : [],
            // Desde un contenedor o lanzamiento: el formulario abre ya relacionado.
            'nueva' => $r->boolean('nueva') ? $this->nueva($r) : null,
            'catalogos' => [
                'areas' => Solicitud::AREAS,
                'estados' => Solicitud::ESTADOS,
                'con_motivo' => Solicitud::CON_MOTIVO,
                'prioridades' => Tarea::PRIORIDADES,
                'unidades' => Tarea::UNIDADES,
                'relacionables' => array_map(fn ($x) => $x['label'], Solicitud::RELACIONABLES),
                'categorias' => ProductoCaracteristica::CATEGORIAS,
            ],
        ]);
    }

    public function crear(Request $r): RedirectResponse
    {
        $d = $r->validate([
            'asunto' => ['required', 'string', 'max:160'],
            'descripcion' => ['nullable', 'string', 'max:5000'],
            'area_solicitante' => ['required', Rule::in(array_keys(Solicitud::AREAS))],
            'area_responsable' => ['required', Rule::in(array_keys(Solicitud::AREAS))],
            'responsable_id' => ['nullable', 'integer', 'exists:users,id'],
            'fecha_requerida' => ['nullable', 'date'],
            'prioridad' => ['required', Rule::in(array_keys(Tarea::PRIORIDADES))],
            'unidad' => ['required', Rule::in(array_keys(Tarea::UNIDADES))],
            'relacionado_tipo' => ['nullable', Rule::in(array_keys(Solicitud::RELACIONABLES))],
            'relacionado_id' => ['nullable', 'integer', 'required_with:relacionado_tipo'],
            ...$this->reglasAdjuntos(),
        ], $this->mensajes());

        return $this->intentar(function () use ($r, $d) {
            $s = $this->solicitudes->crear($d, $r->user());
            $this->solicitudes->adjuntar($s, $r->file('archivos', []), $d['enlace'] ?? null, $r->user());

            return redirect()->back()->with('success', "Solicitud {$s->numero} enviada a ".Solicitud::AREAS[$s->area_responsable].'.');
        });
    }

    public function mover(Request $r, Solicitud $solicitud): RedirectResponse
    {
        $d = $r->validate([
            'estado' => ['required', Rule::in(array_keys(Solicitud::ESTADOS))],
            'motivo' => ['nullable', 'string', 'max:3000'],
            'respuesta' => ['nullable', 'string', 'max:5000'],
        ]);

        return $this->intentar(function () use ($r, $solicitud, $d) {
            $s = $this->solicitudes->mover($solicitud, $d['estado'], $r->user(), $d['motivo'] ?? null, $d['respuesta'] ?? null);

            return redirect()->back()->with('success', 'Quedó «'.Solicitud::ESTADOS[$s->estado].'».');
        });
    }

    public function asignar(Request $r, Solicitud $solicitud): RedirectResponse
    {
        $d = $r->validate(['responsable_id' => ['required', 'integer']]);

        return $this->intentar(function () use ($r, $solicitud, $d) {
            $this->solicitudes->asignar($solicitud, (int) $d['responsable_id'], $r->user());

            return redirect()->back()->with('success', 'Responsable asignado.');
        });
    }

    public function comentar(Request $r, Solicitud $solicitud): RedirectResponse
    {
        $d = $r->validate(['cuerpo' => ['required', 'string', 'max:3000']]);

        return $this->intentar(function () use ($r, $solicitud, $d) {
            $this->solicitudes->comentar($solicitud, $d['cuerpo'], $r->user());

            return redirect()->back();
        });
    }

    public function adjuntar(Request $r, Solicitud $solicitud): RedirectResponse
    {
        $d = $r->validate($this->reglasAdjuntos(true), $this->mensajes());

        return $this->intentar(function () use ($r, $solicitud, $d) {
            $n = $this->solicitudes->adjuntar($solicitud, $r->file('archivos', []), $d['enlace'] ?? null, $r->user());

            return redirect()->back()->with('success', $n === 1 ? 'Adjunto guardado.' : "{$n} adjuntos guardados.");
        });
    }

    public function caracteristica(Request $r, Solicitud $solicitud): RedirectResponse
    {
        $d = $r->validate([
            'producto_id' => ['required', 'integer'],
            'categoria' => ['required', Rule::in(array_keys(ProductoCaracteristica::CATEGORIAS))],
            'texto' => ['required', 'string', 'max:3000'],
        ], ['producto_id.required' => 'Elija la referencia.', 'texto.required' => 'Escriba la característica.']);

        return $this->intentar(function () use ($r, $solicitud, $d) {
            $this->solicitudes->registrarCaracteristica($solicitud, $d, $r->user());

            return redirect()->back()->with('success', 'Quedó en la ficha del producto para Marketing.');
        });
    }

    public function crearTarea(Request $r, Solicitud $solicitud): RedirectResponse
    {
        $d = $r->validate([
            'responsable_id' => ['required', 'integer', 'exists:users,id'],
            'fecha' => ['required', 'date'],
        ], ['fecha.required' => 'Ponga la fecha de entrega.']);

        return $this->intentar(function () use ($r, $solicitud, $d) {
            $t = $this->solicitudes->crearTarea($solicitud, $d, $r->user());

            return redirect()->back()->with('success', "Tarea #{$t->id} creada para {$t->responsable->name}.");
        });
    }

    public function verAdjunto(Request $r, SolicitudAdjunto $adjunto): StreamedResponse|RedirectResponse
    {
        abort_unless($adjunto->solicitud && $this->solicitudes->puedeVer($adjunto->solicitud, $r->user()), 403);
        if ($adjunto->enlace) {
            return redirect()->away($adjunto->enlace);
        }
        abort_unless($adjunto->path && Storage::disk(SolicitudAdjunto::DISCO)->exists($adjunto->path), 404);

        return $r->boolean('descargar')
            ? Storage::disk(SolicitudAdjunto::DISCO)->download($adjunto->path, $adjunto->nombre)
            : Storage::disk(SolicitudAdjunto::DISCO)->response($adjunto->path, $adjunto->nombre);
    }

    /** Buscador del relacionado y de la referencia de una característica. */
    public function relacionables(Request $r): JsonResponse
    {
        $d = $r->validate([
            'tipo' => ['required', Rule::in(array_keys(Solicitud::RELACIONABLES))],
            'q' => ['nullable', 'string', 'max:80'],
        ]);
        $q = trim((string) ($d['q'] ?? ''));
        $como = '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%';

        $filas = match ($d['tipo']) {
            'producto' => Producto::query()
                ->when($q !== '', fn (Builder $b) => $b->where(fn ($w) => $w->where('nombre', 'like', $como)->orWhere('referencia', 'like', $como)))
                ->orderBy('nombre')->limit(20)->get(['id', 'nombre', 'referencia']),
            'contenedor' => Importacion::query()
                ->when($q !== '', fn (Builder $b) => $b->where(fn ($w) => $w->where('numero', 'like', $como)->orWhere('contenedor', 'like', $como)))
                ->latest('id')->limit(20)->get(['id', 'numero', 'contenedor']),
            'lanzamiento' => Lanzamiento::query()->with('importacion:id,numero,contenedor')
                ->when($q !== '', fn (Builder $b) => $b->whereHas('importacion', fn ($w) => $w->where('numero', 'like', $como)->orWhere('contenedor', 'like', $como)))
                ->latest('id')->limit(20)->get(),
            'tarea' => Tarea::query()->where('tipo', Tarea::TAREA)
                ->when($q !== '', fn (Builder $b) => $b->where('titulo', 'like', $como))
                ->latest('id')->limit(20)->get(['id', 'titulo']),
        };

        return response()->json($filas->map(fn ($m) => [
            'id' => $m->getKey(),
            'etiqueta' => Solicitud::describirRelacionado($d['tipo'], $m)['etiqueta'] ?? "#{$m->getKey()}",
        ])->values());
    }

    // ─── vistas ───

    /** El formulario que llega ya relacionado, p. ej. desde un lanzamiento. */
    private function nueva(Request $r): array
    {
        $tipo = in_array($r->query('relacionado_tipo'), array_keys(Solicitud::RELACIONABLES), true) ? $r->query('relacionado_tipo') : null;
        $id = $tipo ? ($r->integer('relacionado_id') ?: null) : null;
        $modelo = $tipo && $id ? Solicitud::RELACIONABLES[$tipo]['modelo']::find($id) : null;

        return [
            'relacionado_tipo' => $modelo ? $tipo : null,
            'relacionado_id' => $modelo ? $id : null,
            'etiqueta' => Solicitud::describirRelacionado($tipo, $modelo)['etiqueta'] ?? null,
            'area_responsable' => array_key_exists((string) $r->query('para'), Solicitud::AREAS) ? $r->query('para') : null,
        ];
    }

    private function historial(Request $r, User $u, bool $root, array $areas): array
    {
        $f = $r->validate([
            'estado' => ['nullable', Rule::in(array_keys(Solicitud::ESTADOS))],
            'area' => ['nullable', Rule::in(array_keys(Solicitud::AREAS))],
            'q' => ['nullable', 'string', 'max:80'],
        ]);
        $q = Solicitud::query()->with(['responsable:id,name', 'creador:id,name'])->withCount('adjuntos')
            ->when(! $root, fn (Builder $b) => $b->where(fn ($w) => $w->where('creado_por', $u->id)->orWhere('responsable_id', $u->id)
                ->orWhereIn('area_responsable', $areas)->orWhereIn('area_solicitante', $areas)))
            ->when(! empty($f['estado']), fn ($b) => $b->where('estado', $f['estado']))
            ->when(! empty($f['area']), fn ($b) => $b->where(fn ($w) => $w->where('area_responsable', $f['area'])->orWhere('area_solicitante', $f['area'])))
            ->when(! empty($f['q']), fn ($b) => $b->where(fn ($w) => $w->where('numero', 'like', '%'.$f['q'].'%')->orWhere('asunto', 'like', '%'.$f['q'].'%')))
            ->latest('id');
        $pagina = $q->paginate(50)->withQueryString();

        return [
            'filtros' => array_merge(['estado' => null, 'area' => null, 'q' => null], $f),
            'filas' => $this->filas(collect($pagina->items())),
            'paginacion' => [
                'actual' => $pagina->currentPage(), 'ultima' => $pagina->lastPage(), 'total' => $pagina->total(),
                'anterior' => $pagina->previousPageUrl(), 'siguiente' => $pagina->nextPageUrl(),
            ],
        ];
    }

    /** Vencidas y urgentes primero; después por fecha requerida y antigüedad. */
    private function ordenar(Collection $s): Collection
    {
        $peso = ['urgente' => 0, 'alta' => 1, 'normal' => 2];

        return $s->sortBy([
            fn (Solicitud $a, Solicitud $b) => $b->vencida() <=> $a->vencida(),
            fn (Solicitud $a, Solicitud $b) => ($peso[$a->prioridad] ?? 9) <=> ($peso[$b->prioridad] ?? 9),
            fn (Solicitud $a, Solicitud $b) => ($a->fecha_requerida?->timestamp ?? PHP_INT_MAX) <=> ($b->fecha_requerida?->timestamp ?? PHP_INT_MAX),
            fn (Solicitud $a, Solicitud $b) => $a->id <=> $b->id,
        ])->values();
    }

    private function filas(Collection $solicitudes): array
    {
        $rel = [];
        foreach ($solicitudes->whereNotNull('relacionado_tipo')->groupBy('relacionado_tipo') as $tipo => $grupo) {
            $modelo = Solicitud::RELACIONABLES[$tipo]['modelo'] ?? null;
            if (! $modelo) {
                continue;
            }
            $consulta = $modelo::query()->whereKey($grupo->pluck('relacionado_id')->unique()->all());
            if ($tipo === 'lanzamiento') {
                $consulta->with('importacion:id,numero');
            }
            foreach ($consulta->get() as $m) {
                $rel["{$tipo}:{$m->getKey()}"] = Solicitud::describirRelacionado($tipo, $m);
            }
        }

        return $solicitudes->map(fn (Solicitud $s) => $this->fila($s, $rel["{$s->relacionado_tipo}:{$s->relacionado_id}"] ?? null))->values()->all();
    }

    private function fila(Solicitud $s, ?array $relacionado): array
    {
        return [
            'id' => $s->id,
            'numero' => $s->numero,
            'asunto' => $s->asunto,
            'de' => Solicitud::AREAS[$s->area_solicitante] ?? $s->area_solicitante,
            'para' => Solicitud::AREAS[$s->area_responsable] ?? $s->area_responsable,
            'area_responsable' => $s->area_responsable,
            'responsable' => $s->responsable ? ['id' => $s->responsable->id, 'nombre' => $s->responsable->name] : null,
            'creador' => $s->creador?->name ?? 'Sistema',
            'estado' => $s->estado,
            'estado_label' => Solicitud::ESTADOS[$s->estado] ?? $s->estado,
            'motivo' => $s->motivo,
            'prioridad' => $s->prioridad,
            'unidad_label' => Tarea::UNIDADES[$s->unidad] ?? $s->unidad,
            'fecha_requerida' => $s->fecha_requerida?->toDateString(),
            'vencida' => $s->vencida(),
            'relacionado' => $relacionado,
            'adjuntos' => (int) ($s->adjuntos_count ?? 0),
            'creada' => $s->created_at?->format('Y-m-d'),
        ];
    }

    private function detalle(Solicitud $s, User $u): array
    {
        return [
            ...$this->fila($s, Solicitud::describirRelacionado($s->relacionado_tipo, $s->relacionado())),
            'descripcion' => $s->descripcion,
            'respuesta' => $s->respuesta,
            'creada_en' => $s->created_at?->format('Y-m-d H:i'),
            'tarea' => $s->tarea ? ['id' => $s->tarea->id, 'titulo' => $s->tarea->titulo, 'url' => "/app/tareas?abierta={$s->tarea->id}"] : null,
            'puede_atender' => $this->solicitudes->puedeAtender($s, $u),
            'es_contenedor' => (bool) $s->importacionId(),
            'comentarios' => $s->comentarios->map(fn ($c) => [
                'id' => $c->id, 'tipo' => $c->tipo, 'cuerpo' => $c->cuerpo,
                'autor' => $c->autor?->name ?? 'Sistema', 'en' => $c->created_at?->format('Y-m-d H:i'),
            ])->values(),
            'adjuntos_lista' => $s->adjuntos->map(fn (SolicitudAdjunto $a) => [
                'id' => $a->id, 'nombre' => $a->nombre, 'es_enlace' => (bool) $a->enlace,
                'tamano' => $a->tamano, 'autor' => $a->autor?->name, 'en' => $a->created_at?->format('Y-m-d H:i'),
            ])->values(),
            'caracteristicas' => $s->caracteristicas->map(fn (ProductoCaracteristica $c) => $c->paraVista())->values(),
        ];
    }

    private function reglasAdjuntos(bool $obligatorio = false): array
    {
        return [
            'enlace' => ['nullable', 'url', 'max:1000', ...($obligatorio ? ['required_without:archivos'] : [])],
            'archivos' => ['nullable', 'array', 'max:10', ...($obligatorio ? ['required_without:enlace'] : [])],
            'archivos.*' => ['file', 'max:'.SolicitudAdjunto::MAX_KB, 'mimes:'.SolicitudAdjunto::MIMES],
        ];
    }

    private function mensajes(): array
    {
        return [
            'asunto.required' => 'Escriba el asunto.',
            'area_responsable.required' => 'Elija el área que debe atenderla.',
            'relacionado_id.required_with' => 'Elija el registro relacionado.',
            'archivos.*.max' => 'Cada archivo puede pesar hasta '.(SolicitudAdjunto::MAX_KB / 1024).' MB. Lo más pesado súbalo como enlace.',
            'archivos.*.mimes' => 'Ese tipo de archivo no se acepta.',
            'enlace.url' => 'El enlace debe empezar por http:// o https://.',
            'enlace.required_without' => 'Suba un archivo o pegue un enlace.',
            'archivos.required_without' => 'Suba un archivo o pegue un enlace.',
        ];
    }

    private function intentar(\Closure $hacer): RedirectResponse
    {
        try {
            return $hacer();
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }
}
