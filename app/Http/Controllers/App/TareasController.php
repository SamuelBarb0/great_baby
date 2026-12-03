<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Compras\Models\Importacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Marketing\Models\Lanzamiento;
use App\Modules\Marketing\Models\LanzamientoTarjeta;
use App\Modules\Marketing\Models\MarketingPost;
use App\Modules\Tareas\Models\Tarea;
use App\Modules\Tareas\Models\TareaAdjunto;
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
 * «Tareas» (3-dic-2026, «Requerimientos Marketing V5», punto 2): el tablero de
 * Trello de Leandro dentro del ERP. Cuatro vistas —Mis tareas, Actividades
 * registradas, Seguimiento del equipo e Historial— y una ventana por tarea con
 * su historial, comentarios y adjuntos. Las reglas viven en `GestionTareas`.
 */
class TareasController extends Controller implements HasMiddleware
{
    public function __construct(private GestionTareas $tareas) {}

    public static function middleware(): array
    {
        return [
            new Middleware(function (Request $r, \Closure $next) {
                abort_unless(app(GestionTareas::class)->puedeEntrar($r->user()), 403);

                return $next($r);
            }),
        ];
    }

    public function index(Request $r): Response
    {
        $u = $r->user();
        $dirige = $this->tareas->dirige($u);
        $vista = in_array($r->query('vista'), ['mias', 'actividades', 'equipo', 'historial'], true) ? $r->query('vista') : 'mias';
        if ($vista === 'equipo' && ! $dirige) {
            $vista = 'mias';
        }

        $datos = match ($vista) {
            'mias' => $this->mias($u),
            'actividades' => $this->actividades($u),
            'equipo' => $this->seguimientoEquipo(),
            'historial' => $this->historial($r, $u, $dirige),
        };

        $abierta = null;
        if ($id = (int) $r->query('abierta')) {
            $t = Tarea::with(['responsable:id,name', 'creador:id,name', 'aprobador:id,name', 'comentarios.autor:id,name', 'adjuntos.autor:id,name'])->find($id);
            if ($t && $this->tareas->puedeVer($t, $u)) {
                $abierta = $this->detalle($t, $u);
            }
        }

        return Inertia::render('Tareas/Index', [
            'vista' => $vista,
            'datos' => $datos,
            'abierta' => $abierta,
            'dirige' => $dirige,
            'yo' => $u->id,
            'equipo' => $this->tareas->equipo()->map(fn (User $x) => ['id' => $x->id, 'nombre' => $x->name])->values(),
            'catalogos' => [
                'estados_tarea' => Tarea::ESTADOS_TAREA,
                'estados_actividad' => Tarea::ESTADOS_ACTIVIDAD,
                'unidades' => Tarea::UNIDADES,
                'prioridades' => Tarea::PRIORIDADES,
                'areas' => Tarea::AREAS,
                'relacionables' => array_map(fn ($x) => $x['label'], Tarea::RELACIONABLES),
                'dias_atras_actividad' => $dirige ? null : GestionTareas::DIAS_ATRAS_ACTIVIDAD,
            ],
        ]);
    }

    public function crear(Request $r): RedirectResponse
    {
        $d = $r->validate([
            ...$this->reglasComunes(),
            'responsable_id' => ['required', 'integer', 'exists:users,id'],
            'prioridad' => ['required', Rule::in(array_keys(Tarea::PRIORIDADES))],
            'fecha' => ['required', 'date'],
            'requiere_aprobacion' => ['boolean'],
            ...$this->reglasAdjuntos(),
        ], $this->mensajes());

        return $this->intentar(function () use ($r, $d) {
            $t = $this->tareas->crearTarea($d, $r->user());
            $this->tareas->adjuntar($t, $r->file('archivos', []), $d['enlace'] ?? null, $r->user());

            return redirect()->back()->with('success', "Tarea asignada a {$t->responsable->name}.");
        });
    }

    public function registrarActividad(Request $r): RedirectResponse
    {
        $d = $r->validate([
            ...$this->reglasComunes(),
            'area' => ['required', Rule::in(array_keys(Tarea::AREAS))],
            'estado' => ['required', Rule::in(array_keys(Tarea::ESTADOS_ACTIVIDAD))],
            'fecha' => ['nullable', 'date'],
            ...$this->reglasAdjuntos(),
        ], $this->mensajes());

        return $this->intentar(function () use ($r, $d) {
            $t = $this->tareas->registrarActividad($d, $r->user());
            $this->tareas->adjuntar($t, $r->file('archivos', []), $d['enlace'] ?? null, $r->user());

            return redirect()->back()->with('success', 'Actividad registrada.');
        });
    }

    public function actualizar(Request $r, Tarea $tarea): RedirectResponse
    {
        $d = $r->validate([
            'titulo' => ['sometimes', 'required', 'string', 'max:160'],
            'detalle' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'responsable_id' => ['sometimes', 'required', 'integer', 'exists:users,id'],
            'unidad' => ['sometimes', 'required', Rule::in(array_keys(Tarea::UNIDADES))],
            'area' => ['sometimes', 'required', Rule::in(array_keys(Tarea::AREAS))],
            'prioridad' => ['sometimes', 'required', Rule::in(array_keys(Tarea::PRIORIDADES))],
            'fecha' => ['sometimes', 'required', 'date'],
            'requiere_aprobacion' => ['sometimes', 'boolean'],
            'relacionado_tipo' => ['sometimes', 'nullable', Rule::in(array_keys(Tarea::RELACIONABLES))],
            'relacionado_id' => ['sometimes', 'nullable', 'integer', 'required_with:relacionado_tipo'],
        ], $this->mensajes());

        return $this->intentar(function () use ($r, $tarea, $d) {
            $this->tareas->editar($tarea, $d, $r->user());

            return redirect()->back()->with('success', 'Cambios guardados.');
        });
    }

    public function mover(Request $r, Tarea $tarea): RedirectResponse
    {
        $d = $r->validate([
            'estado' => ['required', 'string', 'max:30'],
            'motivo' => ['nullable', 'string', 'max:2000'],
            'necesita' => ['nullable', 'string', 'max:2000'],
        ]);

        return $this->intentar(function () use ($r, $tarea, $d) {
            $t = $this->tareas->mover($tarea, $d['estado'], $r->user(), $d);

            return redirect()->back()->with('success', 'Quedó en «'.$t->estadoLabel().'».');
        });
    }

    public function aprobar(Request $r, Tarea $tarea): RedirectResponse
    {
        return $this->intentar(function () use ($r, $tarea) {
            $this->tareas->aprobar($tarea, $r->user());

            return redirect()->back()->with('success', 'Tarea aprobada.');
        });
    }

    public function devolver(Request $r, Tarea $tarea): RedirectResponse
    {
        $d = $r->validate(['observaciones' => ['required', 'string', 'max:2000']], ['observaciones.required' => 'Diga qué hay que ajustar.']);

        return $this->intentar(function () use ($r, $tarea, $d) {
            $this->tareas->devolver($tarea, $d['observaciones'], $r->user());

            return redirect()->back()->with('success', 'La tarea volvió a «En proceso» con sus observaciones.');
        });
    }

    public function comentar(Request $r, Tarea $tarea): RedirectResponse
    {
        $d = $r->validate(['cuerpo' => ['required', 'string', 'max:3000']]);

        return $this->intentar(function () use ($r, $tarea, $d) {
            $this->tareas->comentar($tarea, $d['cuerpo'], $r->user());

            return redirect()->back();
        });
    }

    public function adjuntar(Request $r, Tarea $tarea): RedirectResponse
    {
        $d = $r->validate($this->reglasAdjuntos(true), $this->mensajes());

        return $this->intentar(function () use ($r, $tarea, $d) {
            $n = $this->tareas->adjuntar($tarea, $r->file('archivos', []), $d['enlace'] ?? null, $r->user());

            return redirect()->back()->with('success', $n === 1 ? 'Adjunto guardado.' : "{$n} adjuntos guardados.");
        });
    }

    /** Abre el archivo en el navegador; con ?descargar=1 lo baja. */
    public function verAdjunto(Request $r, TareaAdjunto $adjunto): StreamedResponse|RedirectResponse
    {
        abort_unless($adjunto->tarea && $this->tareas->puedeVer($adjunto->tarea, $r->user()), 403);
        if ($adjunto->enlace) {
            return redirect()->away($adjunto->enlace);
        }
        abort_unless($adjunto->path && Storage::disk(TareaAdjunto::DISCO)->exists($adjunto->path), 404);

        return $r->boolean('descargar')
            ? Storage::disk(TareaAdjunto::DISCO)->download($adjunto->path, $adjunto->nombre)
            : Storage::disk(TareaAdjunto::DISCO)->response($adjunto->path, $adjunto->nombre);
    }

    /** El buscador de «Relacionado con». */
    public function relacionables(Request $r): JsonResponse
    {
        $d = $r->validate([
            'tipo' => ['required', Rule::in(array_keys(Tarea::RELACIONABLES))],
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
            'post' => MarketingPost::query()
                ->when($q !== '', fn (Builder $b) => $b->where('titulo', 'like', $como))
                ->latest('fecha_publicacion')->limit(20)->get(['id', 'titulo', 'fecha_publicacion']),
            'solicitud' => \App\Modules\Solicitudes\Models\Solicitud::query()
                ->when($q !== '', fn (Builder $b) => $b->where(fn ($w) => $w->where('numero', 'like', $como)->orWhere('asunto', 'like', $como)))
                ->latest('id')->limit(20)->get(['id', 'numero', 'asunto']),
        };

        return response()->json($filas->map(fn ($m) => [
            'id' => $m->getKey(),
            'etiqueta' => Tarea::describirRelacionado($d['tipo'], $m)['etiqueta'] ?? "#{$m->getKey()}",
        ])->values());
    }

    // ─── vistas ───

    /** Lo que tengo asignado: abiertas primero, y lo que finalicé en la última semana. */
    private function mias(User $u): array
    {
        $tareas = Tarea::query()->where('tipo', Tarea::TAREA)->where('responsable_id', $u->id)
            ->where(fn ($q) => $q->where('estado', '!=', 'finalizado')->orWhere('finalizada_en', '>=', now()->subDays(7)))
            ->with(['responsable:id,name', 'creador:id,name'])->withCount(['adjuntos'])
            ->get();

        // Las tarjetas de Lanzamientos a mi nombre también son trabajo asignado.
        $tarjetas = LanzamientoTarjeta::query()
            ->where('responsable_id', $u->id)->where('lista', '!=', 'finalizado')
            ->with('lanzamiento.importacion:id,numero,contenedor')
            ->orderByRaw('vence_en is null')->orderBy('vence_en')->limit(30)->get()
            ->map(fn (LanzamientoTarjeta $t) => [
                'id' => $t->id,
                'titulo' => "{$t->numero}. {$t->titulo}",
                'contenedor' => $t->lanzamiento?->importacion?->numero,
                'lista' => $t->lista,
                'vence_en' => $t->vence_en?->toDateString(),
                'vencida' => $t->vence_en && $t->vence_en->lt(now()->startOfDay()),
                'url' => "/app/marketing/lanzamientos/{$t->lanzamiento_id}?tarjeta={$t->id}",
            ])->values();

        return [
            'tareas' => $this->filas($this->ordenar($tareas)),
            'tarjetas' => $tarjetas,
        ];
    }

    private function actividades(User $u): array
    {
        $acts = Tarea::query()->where('tipo', Tarea::ACTIVIDAD)->where('responsable_id', $u->id)
            ->where('fecha', '>=', now()->subDays(60)->toDateString())
            ->with(['responsable:id,name', 'creador:id,name'])->withCount('adjuntos')
            ->orderByDesc('fecha')->orderByDesc('id')->get();

        return ['actividades' => $this->filas($acts)];
    }

    /** La vista del director: cada integrante con lo que tiene abierto y lo que anotó esta semana. */
    private function seguimientoEquipo(): array
    {
        $equipo = $this->tareas->equipo();
        $abiertas = Tarea::query()->where('tipo', Tarea::TAREA)->where('estado', '!=', 'finalizado')
            ->with(['responsable:id,name', 'creador:id,name'])->withCount('adjuntos')->get();
        $semana = Tarea::query()->where('tipo', Tarea::ACTIVIDAD)->where('fecha', '>=', now()->subDays(6)->toDateString())
            ->with(['responsable:id,name', 'creador:id,name'])->withCount('adjuntos')
            ->orderByDesc('fecha')->orderByDesc('id')->get();
        $finalizadasSemana = Tarea::query()->where('tipo', Tarea::TAREA)->where('estado', 'finalizado')
            ->where('finalizada_en', '>=', now()->subDays(6)->startOfDay())
            ->selectRaw('responsable_id, count(*) as n')->groupBy('responsable_id')->pluck('n', 'responsable_id');

        $personas = $equipo->map(function (User $p) use ($abiertas, $semana, $finalizadasSemana) {
            $suyas = $abiertas->where('responsable_id', $p->id);

            return [
                'id' => $p->id,
                'nombre' => $p->name,
                'conteo' => [
                    'por_hacer' => $suyas->where('estado', 'por_hacer')->count(),
                    'en_proceso' => $suyas->where('estado', 'en_proceso')->count(),
                    'pendiente_aprobacion' => $suyas->where('estado', 'pendiente_aprobacion')->count(),
                    'bloqueado' => $suyas->where('estado', 'bloqueado')->count(),
                    'vencidas' => $suyas->filter(fn (Tarea $t) => $t->vencida())->count(),
                    'finalizadas_semana' => (int) ($finalizadasSemana[$p->id] ?? 0),
                    'actividades_semana' => $semana->where('responsable_id', $p->id)->count(),
                ],
                'tareas' => $this->filas($this->ordenar($suyas)),
                'actividades' => $this->filas($semana->where('responsable_id', $p->id)->values()),
            ];
        })->values();

        return [
            'por_aprobar' => $this->filas($abiertas->where('estado', 'pendiente_aprobacion')->sortBy('updated_at')->values()),
            'bloqueadas' => $this->filas($abiertas->where('estado', 'bloqueado')->values()),
            'vencidas' => $this->filas($abiertas->filter(fn (Tarea $t) => $t->vencida() && $t->estado !== 'bloqueado')->sortBy('fecha')->values()),
            'personas' => $personas,
        ];
    }

    private function historial(Request $r, User $u, bool $dirige): array
    {
        $f = $r->validate([
            'persona' => ['nullable', 'integer'],
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date'],
            'unidad' => ['nullable', Rule::in(array_keys(Tarea::UNIDADES))],
            'estado' => ['nullable', 'string', 'max:30'],
            'tipo' => ['nullable', Rule::in([Tarea::TAREA, Tarea::ACTIVIDAD])],
            'q' => ['nullable', 'string', 'max:80'],
        ]);

        $q = Tarea::query()->with(['responsable:id,name', 'creador:id,name'])->withCount('adjuntos')
            // Cada quien ve lo suyo; quien dirige, a todo el equipo.
            ->when(! $dirige, fn ($b) => $b->where(fn ($w) => $w->where('responsable_id', $u->id)->orWhere('creado_por', $u->id)))
            ->when($dirige && ! empty($f['persona']), fn ($b) => $b->where('responsable_id', $f['persona']))
            ->when(! empty($f['desde']), fn ($b) => $b->where('fecha', '>=', $f['desde']))
            ->when(! empty($f['hasta']), fn ($b) => $b->where('fecha', '<=', $f['hasta']))
            ->when(! empty($f['unidad']), fn ($b) => $b->where('unidad', $f['unidad']))
            ->when(! empty($f['estado']), fn ($b) => $b->where('estado', $f['estado']))
            ->when(! empty($f['tipo']), fn ($b) => $b->where('tipo', $f['tipo']))
            ->when(! empty($f['q']), fn ($b) => $b->where(fn ($w) => $w->where('titulo', 'like', '%'.$f['q'].'%')->orWhere('detalle', 'like', '%'.$f['q'].'%')))
            ->orderByDesc('fecha')->orderByDesc('id');

        $pagina = $q->paginate(50)->withQueryString();

        return [
            'filtros' => array_merge(['persona' => null, 'desde' => null, 'hasta' => null, 'unidad' => null, 'estado' => null, 'tipo' => null, 'q' => null], $f),
            'filas' => $this->filas(collect($pagina->items())),
            'paginacion' => [
                'actual' => $pagina->currentPage(),
                'ultima' => $pagina->lastPage(),
                'total' => $pagina->total(),
                'anterior' => $pagina->previousPageUrl(),
                'siguiente' => $pagina->nextPageUrl(),
            ],
        ];
    }

    // ─── forma de cada fila ───

    /** Vencidas primero, después por prioridad y fecha de entrega. */
    private function ordenar(Collection $tareas): Collection
    {
        $peso = ['urgente' => 0, 'alta' => 1, 'normal' => 2];

        return $tareas->sortBy([
            fn (Tarea $a, Tarea $b) => ($a->estado === 'finalizado') <=> ($b->estado === 'finalizado'),
            fn (Tarea $a, Tarea $b) => $b->vencida() <=> $a->vencida(),
            fn (Tarea $a, Tarea $b) => ($peso[$a->prioridad] ?? 9) <=> ($peso[$b->prioridad] ?? 9),
            fn (Tarea $a, Tarea $b) => ($a->fecha?->timestamp ?? PHP_INT_MAX) <=> ($b->fecha?->timestamp ?? PHP_INT_MAX),
        ])->values();
    }

    private function filas(Collection $tareas): array
    {
        $relacionados = $this->relacionadosDe($tareas);

        return $tareas->map(fn (Tarea $t) => $this->fila($t, $relacionados["{$t->relacionado_tipo}:{$t->relacionado_id}"] ?? null))->values()->all();
    }

    private function fila(Tarea $t, ?array $relacionado): array
    {
        return [
            'id' => $t->id,
            'tipo' => $t->tipo,
            'titulo' => $t->titulo,
            'responsable' => $t->responsable ? ['id' => $t->responsable->id, 'nombre' => $t->responsable->name] : null,
            'asignada_por' => $t->esActividad() ? null : $t->creador?->name,
            'unidad' => $t->unidad,
            'unidad_label' => Tarea::UNIDADES[$t->unidad] ?? $t->unidad,
            'area_label' => $t->area ? (Tarea::AREAS[$t->area] ?? $t->area) : null,
            'prioridad' => $t->prioridad,
            'estado' => $t->estado,
            'estado_label' => $t->estadoLabel(),
            'fecha' => $t->fecha?->toDateString(),
            'vencida' => $t->vencida(),
            'requiere_aprobacion' => $t->requiere_aprobacion,
            'bloqueo' => $t->estado === 'bloqueado' ? ['motivo' => $t->bloqueo_motivo, 'necesita' => $t->bloqueo_necesita] : null,
            'relacionado' => $relacionado,
            'adjuntos' => (int) ($t->adjuntos_count ?? 0),
        ];
    }

    /** Los registros relacionados de una lista, con una consulta por tipo. */
    private function relacionadosDe(Collection $tareas): array
    {
        $out = [];
        foreach ($tareas->whereNotNull('relacionado_tipo')->groupBy('relacionado_tipo') as $tipo => $grupo) {
            $modelo = Tarea::RELACIONABLES[$tipo]['modelo'] ?? null;
            if (! $modelo) {
                continue;
            }
            $consulta = $modelo::query()->whereKey($grupo->pluck('relacionado_id')->unique()->all());
            if ($tipo === 'lanzamiento') {
                $consulta->with('importacion:id,numero');
            }
            foreach ($consulta->get() as $m) {
                $out["{$tipo}:{$m->getKey()}"] = Tarea::describirRelacionado($tipo, $m);
            }
        }

        return $out;
    }

    private function detalle(Tarea $t, User $u): array
    {
        return [
            ...$this->fila($t, Tarea::describirRelacionado($t->relacionado_tipo, $t->relacionado())),
            'detalle' => $t->detalle,
            'area' => $t->area,
            'relacionado_tipo' => $t->relacionado_tipo,
            'relacionado_id' => $t->relacionado_id,
            'creada' => $t->created_at?->format('Y-m-d H:i'),
            'creador' => $t->creador?->name,
            'aprobada' => $t->aprobada_en ? ['por' => $t->aprobador?->name, 'en' => $t->aprobada_en->format('Y-m-d H:i')] : null,
            'puede_trabajar' => $this->tareas->puedeTrabajar($t, $u),
            'puede_editar' => $this->tareas->puedeEditar($t, $u),
            'comentarios' => $t->comentarios->map(fn ($c) => [
                'id' => $c->id, 'tipo' => $c->tipo, 'cuerpo' => $c->cuerpo,
                'autor' => $c->autor?->name ?? 'Sistema', 'en' => $c->created_at?->format('Y-m-d H:i'),
            ])->values(),
            'adjuntos_lista' => $t->adjuntos->map(fn (TareaAdjunto $a) => [
                'id' => $a->id, 'nombre' => $a->nombre, 'es_enlace' => (bool) $a->enlace,
                'tamano' => $a->tamano, 'autor' => $a->autor?->name, 'en' => $a->created_at?->format('Y-m-d H:i'),
            ])->values(),
        ];
    }

    // ─── validación ───

    private function reglasComunes(): array
    {
        return [
            'titulo' => ['required', 'string', 'max:160'],
            'detalle' => ['nullable', 'string', 'max:5000'],
            'unidad' => ['required', Rule::in(array_keys(Tarea::UNIDADES))],
            'relacionado_tipo' => ['nullable', Rule::in(array_keys(Tarea::RELACIONABLES))],
            'relacionado_id' => ['nullable', 'integer', 'required_with:relacionado_tipo'],
        ];
    }

    private function reglasAdjuntos(bool $obligatorio = false): array
    {
        return [
            'enlace' => ['nullable', 'url', 'max:1000', ...($obligatorio ? ['required_without:archivos'] : [])],
            'archivos' => ['nullable', 'array', 'max:10', ...($obligatorio ? ['required_without:enlace'] : [])],
            'archivos.*' => ['file', 'max:'.TareaAdjunto::MAX_KB, 'mimes:'.TareaAdjunto::MIMES],
        ];
    }

    private function mensajes(): array
    {
        return [
            'titulo.required' => 'Escriba el nombre.',
            'unidad.required' => 'Elija la unidad de negocio.',
            'responsable_id.required' => 'Elija el responsable.',
            'fecha.required' => 'Ponga la fecha de entrega.',
            'area.required' => 'Elija el área o proceso.',
            'relacionado_id.required_with' => 'Elija el registro relacionado.',
            'archivos.*.max' => 'Cada archivo puede pesar hasta '.(TareaAdjunto::MAX_KB / 1024).' MB. Lo más pesado súbalo como enlace (Drive, Dropbox).',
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
