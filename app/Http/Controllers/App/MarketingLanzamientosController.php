<?php

namespace App\Http\Controllers\App;

use App\Auth\Permisos;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Compras\Models\Importacion;
use App\Modules\Marketing\Models\Lanzamiento;
use App\Modules\Marketing\Models\LanzamientoAdjunto;
use App\Modules\Marketing\Models\LanzamientoComentario;
use App\Modules\Marketing\Models\LanzamientoItem;
use App\Modules\Marketing\Models\LanzamientoTarjeta;
use App\Modules\Marketing\Models\LanzamientoVinculo;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Solicitudes\Models\Solicitud;
use App\Modules\Tareas\Models\Tarea;
use App\Modules\Marketing\Services\PlantillaLanzamiento;
use App\Modules\Marketing\Services\TableroLanzamiento;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Tablero de lanzamiento por contenedor («TABLERO GREAT BABY.pdf»): la lista de
 * contenedores con su avance y el tablero de 5 listas de cada uno. Las reglas
 * viven en `TableroLanzamiento`; aquí solo se traduce a la pantalla.
 */
class MarketingLanzamientosController extends Controller implements HasMiddleware
{
    public function __construct(private TableroLanzamiento $tablero) {}

    public static function middleware(): array
    {
        return [
            new Middleware(function (Request $r, \Closure $next) {
                abort_unless(Permisos::puede($r->user(), 'marketing_lanzamientos'), 403);
                return $next($r);
            }),
        ];
    }

    public function index(Request $r): Response
    {
        $importaciones = Importacion::query()
            ->latest('id')
            ->limit(100)
            ->get(['id', 'numero', 'contenedor', 'estado', 'eta']);

        $lanzamientos = Lanzamiento::whereIn('importacion_id', $importaciones->pluck('id'))
            ->withCount([
                'tarjetas',
                'tarjetas as finalizadas_count' => fn ($q) => $q->where('lista', 'finalizado'),
                'tarjetas as bloqueadas_count' => fn ($q) => $q->where('lista', 'bloqueado'),
                'tarjetas as por_aprobar_count' => fn ($q) => $q->where('lista', 'pendiente_aprobacion'),
            ])
            ->get()->keyBy('importacion_id');
        $avance = $this->tablero->avance($lanzamientos->pluck('id')->all());

        return Inertia::render('Marketing/Lanzamientos/Index', [
            'pendientes' => $this->pendientes($r->user()),
            'contenedores' => $importaciones->map(function (Importacion $i) use ($lanzamientos, $avance) {
                $l = $lanzamientos[$i->id] ?? null;

                return [
                    'importacion_id' => $i->id,
                    'numero' => $i->numero,
                    'contenedor' => $i->contenedor,
                    'estado' => $i->estado?->value,
                    'eta' => $i->eta?->toDateString(),
                    'lanzamiento' => $l ? [
                        'id' => $l->id,
                        'total' => $l->tarjetas_count,
                        'finalizadas' => $l->finalizadas_count,
                        'bloqueadas' => $l->bloqueadas_count,
                        'por_aprobar' => $l->por_aprobar_count,
                        'avance' => $avance[$l->id] ?? ['hechos' => 0, 'total' => 0, 'porcentaje' => 0],
                        'finalizado_en' => $l->finalizado_en?->toDateString(),
                    ] : null,
                ];
            }),
        ]);
    }

    /** Lo que Marketing necesita saber del contenedor, sin entrar a Compras. */
    private function desdeCompras(Lanzamiento $lanzamiento, ?User $u): ?array
    {
        $imp = $lanzamiento->importacion;
        if (! $imp) {
            return null;
        }
        $resumen = app(\App\Modules\Compras\Services\SeguimientoContenedor::class)->resumen($imp);
        $ordenes = $imp->ordenes()->with('items:id,orden_id,cantidad,cantidad_recibida')->get();

        return [
            'importacion_id' => $imp->id,
            'etapa' => $resumen['etapa_label'],
            'llegada_estimada' => $resumen['llegada_estimada'],
            'unidades' => (float) $ordenes->sum(fn ($o) => $o->items->sum('cantidad')),
            'recibidas' => (float) $ordenes->sum(fn ($o) => $o->items->sum('cantidad_recibida')),
            'puede_contenedor' => Permisos::puede($u, 'compras_importacion'),
            'puede_productos' => \App\Modules\Marketing\Models\MarketingCreativo::puedeGestionar($u),
        ];
    }

    /** Para los contenedores que existían antes del tablero. */
    public function crear(Request $r): RedirectResponse
    {
        $data = $r->validate(['importacion_id' => ['required', 'integer', 'exists:compras_importaciones,id']]);
        $l = $this->tablero->crearPara(Importacion::findOrFail($data['importacion_id']), $r->user());

        return redirect("/app/marketing/lanzamientos/{$l->id}")->with('success', 'Tablero de lanzamiento creado.');
    }

    public function show(Request $r, Lanzamiento $lanzamiento): Response
    {
        // Los contenedores que ya venían andando también quedan al día.
        if ($lanzamiento->importacion) {
            $this->tablero->alDiaConCompras($lanzamiento->importacion);
        }
        $lanzamiento->load([
            'importacion:id,numero,contenedor,estado,eta',
            'tarjetas.items.autor:id,name',
            'tarjetas.responsable:id,name',
            'tarjetas.bloqueoResponsable:id,name',
            'tarjetas.aprobador:id,name',
            'tarjetas.comentarios.autor:id,name',
            'tarjetas.adjuntos.autor:id,name',
            'tarjetas.vinculos',
        ]);
        $u = $r->user();
        $hoy = now()->startOfDay();
        $vinculados = $this->vinculados($lanzamiento->tarjetas->flatMap->vinculos);

        return Inertia::render('Marketing/Lanzamientos/Show', [
            'lanzamiento' => [
                'id' => $lanzamiento->id,
                'numero' => $lanzamiento->importacion?->numero,
                'contenedor' => $lanzamiento->importacion?->contenedor,
                'eta' => $lanzamiento->importacion?->eta?->toDateString(),
                'finalizado_en' => $lanzamiento->finalizado_en?->toDateString(),
                'avance' => $this->tablero->avance([$lanzamiento->id])[$lanzamiento->id] ?? ['hechos' => 0, 'total' => 0, 'porcentaje' => 0],
            ],
            'tarjetas' => $lanzamiento->tarjetas->map(function (LanzamientoTarjeta $t) use ($u, $hoy, $vinculados) {
                $plantilla = PlantillaLanzamiento::de($t->clave);

                return [
                    'id' => $t->id,
                    'numero' => $t->numero,
                    'clave' => $t->clave,
                    'titulo' => $t->titulo,
                    'area' => $t->area,
                    'area_label' => LanzamientoTarjeta::AREAS[$t->area] ?? $t->area,
                    'objetivo' => $plantilla['objetivo'] ?? null,
                    'entregable' => $plantilla['entregable'] ?? null,
                    'lista' => $t->lista,
                    'requiere_aprobacion' => $t->requiere_aprobacion,
                    'prioridad' => $t->prioridad,
                    'unidad' => $t->unidad,
                    'unidad_label' => Tarea::UNIDADES[$t->unidad] ?? $t->unidad,
                    'intervienen' => $t->intervienen ?? [],
                    'intervienen_label' => $this->tablero->nombresDeAreas($t->intervienen),
                    'adjuntos' => $t->adjuntos->map(fn (LanzamientoAdjunto $a) => [
                        'id' => $a->id, 'nombre' => $a->nombre, 'es_enlace' => (bool) $a->enlace,
                        'tamano' => $a->tamano, 'autor' => $a->autor?->name, 'en' => $a->created_at?->format('Y-m-d H:i'),
                    ])->values(),
                    'vinculos' => $t->vinculos->map(fn (LanzamientoVinculo $v) => [
                        'id' => $v->id, 'tipo' => $v->tipo,
                        ...($vinculados["{$v->tipo}:{$v->vinculo_id}"] ?? ['etiqueta' => "#{$v->vinculo_id} (ya no existe)", 'url' => null, 'estado' => null]),
                    ])->values(),
                    'responsable' => $t->responsable ? ['id' => $t->responsable->id, 'nombre' => $t->responsable->name] : null,
                    'vence_en' => $t->vence_en?->toDateString(),
                    'vencida' => $t->vence_en && $t->lista !== 'finalizado' && $t->vence_en->lt($hoy),
                    'bloqueo' => $t->lista === 'bloqueado' ? [
                        'motivo' => $t->bloqueo_motivo,
                        'responsable' => $t->bloqueoResponsable?->name,
                        'accion' => $t->bloqueo_accion,
                    ] : null,
                    'aprobada' => $t->aprobada_en ? ['por' => $t->aprobador?->name, 'en' => $t->aprobada_en->format('Y-m-d H:i')] : null,
                    'finalizada_en' => $t->finalizada_en?->toDateString(),
                    'items' => $t->items->map(fn (LanzamientoItem $i) => [
                        'id' => $i->id,
                        'texto' => $i->texto,
                        'grupo' => $i->grupo,
                        'hecho' => $i->hecho_en !== null,
                        'por' => $i->autor?->name,
                        'en' => $i->hecho_en?->format('Y-m-d H:i'),
                    ]),
                    'comentarios' => $t->comentarios->map(fn (LanzamientoComentario $c) => [
                        'id' => $c->id,
                        'tipo' => $c->tipo,
                        'cuerpo' => $c->cuerpo,
                        'autor' => $c->autor?->name,
                        'en' => $c->created_at?->format('Y-m-d H:i'),
                    ]),
                    'puede_trabajar' => $this->tablero->puedeTrabajar($u, $t),
                ];
            }),
            'listas' => LanzamientoTarjeta::LISTAS,
            'puede_aprobar' => $this->tablero->puedeAprobar($u),
            'compras' => $this->desdeCompras($lanzamiento, $u),
            'paso' => app(\App\Modules\Marketing\Services\PasoDeMarketing::class)->deLanzamiento($lanzamiento, $u),
            'usuarios' => $this->usuariosDelTablero(),
            'solicitudes' => $this->solicitudesDelContenedor($lanzamiento, $u),
            'catalogos' => [
                'prioridades' => Tarea::PRIORIDADES,
                'unidades' => Tarea::UNIDADES,
                'areas' => Solicitud::AREAS,
            ],
        ]);
    }

    /** Etiqueta, enlace y estado de lo ligado a las tarjetas, en dos consultas. */
    private function vinculados($vinculos): array
    {
        $out = [];
        foreach ($vinculos->groupBy('tipo') as $tipo => $grupo) {
            $modelo = LanzamientoVinculo::TIPOS[$tipo]['modelo'] ?? null;
            if (! $modelo) {
                continue;
            }
            foreach ($modelo::whereKey($grupo->pluck('vinculo_id')->unique()->all())->get() as $m) {
                $out["{$tipo}:{$m->getKey()}"] = [
                    ...$this->tablero->describirVinculo($tipo, $m),
                    'estado' => $tipo === 'solicitud' ? (Solicitud::ESTADOS[$m->estado] ?? $m->estado) : null,
                ];
            }
        }

        return $out;
    }

    /**
     * Lo que pide atención en los lanzamientos vigentes: vencido, por vencer
     * (3 días), bloqueado o esperando aprobación.
     */
    private function pendientes(User $u): array
    {
        $hoy = now()->startOfDay();
        $limite = $hoy->copy()->addDays(3);

        return LanzamientoTarjeta::query()
            ->with(['lanzamiento.importacion:id,numero,contenedor', 'responsable:id,name'])
            ->whereHas('lanzamiento', fn ($q) => $q->whereNull('finalizado_en'))
            ->where('lista', '!=', 'finalizado')
            ->where(fn ($q) => $q->whereIn('lista', ['bloqueado', 'pendiente_aprobacion'])->orWhereDate('vence_en', '<=', $limite))
            ->get()
            ->map(function (LanzamientoTarjeta $t) use ($hoy, $u) {
                $motivo = match (true) {
                    $t->lista === 'bloqueado' => 'bloqueada',
                    $t->lista === 'pendiente_aprobacion' => 'por_aprobar',
                    $t->vence_en->lt($hoy) => 'vencida',
                    default => 'por_vencer',
                };

                return [
                    'id' => $t->id,
                    'titulo' => $t->titulo,
                    'motivo' => $motivo,
                    'lista' => LanzamientoTarjeta::LISTAS[$t->lista] ?? $t->lista,
                    'contenedor' => trim(($t->lanzamiento->importacion?->numero ?? '').($t->lanzamiento->importacion?->contenedor ? " · {$t->lanzamiento->importacion->contenedor}" : '')),
                    'responsable' => $t->responsable?->name,
                    'unidad' => $t->unidad,
                    'prioridad' => $t->prioridad,
                    'vence_en' => $t->vence_en?->toDateString(),
                    'bloqueo' => $t->lista === 'bloqueado' ? $t->bloqueo_motivo : null,
                    'mia' => $this->tablero->puedeTrabajar($u, $t),
                    'url' => "/app/marketing/lanzamientos/{$t->lanzamiento_id}?tarjeta={$t->id}",
                ];
            })
            ->sortBy(fn ($p) => [array_search($p['motivo'], ['vencida', 'bloqueada', 'por_aprobar', 'por_vencer'], true), $p['vence_en'] ?? '9999'])
            ->values()->all();
    }

    /**
     * Las solicitudes del contenedor y del lanzamiento (4.2): la que nace sola
     * al registrar el contenedor y las que el equipo haya abierto después.
     */
    private function solicitudesDelContenedor(Lanzamiento $l, User $u): ?array
    {
        $gestion = app(\App\Modules\Solicitudes\Services\GestionSolicitudes::class);
        if (! $gestion->puedeEntrar($u)) {
            return null;
        }

        return $this->tablero->solicitudesDe($l)
            ->filter(fn ($s) => $gestion->puedeVer($s, $u))
            ->map(fn ($s) => [
                'id' => $s->id,
                'numero' => $s->numero,
                'asunto' => $s->asunto,
                'para' => \App\Modules\Solicitudes\Models\Solicitud::AREAS[$s->area_responsable] ?? $s->area_responsable,
                'estado' => $s->estado,
                'estado_label' => \App\Modules\Solicitudes\Models\Solicitud::ESTADOS[$s->estado] ?? $s->estado,
                'vencida' => $s->vencida(),
            ])->values()->all();
    }

    public function mover(Request $r, LanzamientoTarjeta $tarjeta): RedirectResponse
    {
        $data = $r->validate([
            'lista' => ['required', 'string'],
            'motivo' => ['nullable', 'string', 'max:1000'],
            'responsable_id' => ['nullable', 'integer', 'exists:users,id'],
            'accion' => ['nullable', 'string', 'max:1000'],
        ]);

        return $this->intentar(fn () => $this->tablero->mover($tarjeta, $data['lista'], $r->user(), $data),
            'Tarjeta movida a '.(LanzamientoTarjeta::LISTAS[$data['lista']] ?? $data['lista']).'.');
    }

    public function aprobar(Request $r, LanzamientoTarjeta $tarjeta): RedirectResponse
    {
        return $this->intentar(fn () => $this->tablero->aprobar($tarjeta, $r->user()), "«{$tarjeta->titulo}» aprobada.");
    }

    public function devolver(Request $r, LanzamientoTarjeta $tarjeta): RedirectResponse
    {
        $data = $r->validate(['cambios' => ['required', 'string', 'max:1000']]);

        return $this->intentar(fn () => $this->tablero->devolver($tarjeta, $r->user(), $data['cambios']), 'Tarjeta devuelta a En proceso.');
    }

    public function actualizar(Request $r, LanzamientoTarjeta $tarjeta): RedirectResponse
    {
        $data = $r->validate([
            'responsable_id' => ['nullable', 'integer', 'exists:users,id'],
            'vence_en' => ['nullable', 'date'],
            'prioridad' => ['sometimes', Rule::in(array_keys(Tarea::PRIORIDADES))],
            'unidad' => ['sometimes', Rule::in(array_keys(Tarea::UNIDADES))],
            'intervienen' => ['sometimes', 'nullable', 'array'],
            'intervienen.*' => [Rule::in(array_keys(Solicitud::AREAS))],
        ]);

        return $this->intentar(fn () => $this->tablero->actualizar($tarjeta, $r->user(), $data), 'Tarjeta actualizada.');
    }

    public function adjuntar(Request $r, LanzamientoTarjeta $tarjeta): RedirectResponse
    {
        $data = $r->validate([
            'enlace' => ['nullable', 'url', 'max:1000', 'required_without:archivos'],
            'archivos' => ['nullable', 'array', 'max:10', 'required_without:enlace'],
            'archivos.*' => ['file', 'max:'.LanzamientoAdjunto::MAX_KB, 'mimes:'.LanzamientoAdjunto::MIMES],
        ], [
            'archivos.*.max' => 'Cada archivo puede pesar hasta '.(LanzamientoAdjunto::MAX_KB / 1024).' MB. Lo más pesado súbalo como enlace.',
            'archivos.*.mimes' => 'Ese tipo de archivo no se acepta.',
            'enlace.url' => 'El enlace debe empezar por http:// o https://.',
            'enlace.required_without' => 'Suba un archivo o pegue un enlace.',
            'archivos.required_without' => 'Suba un archivo o pegue un enlace.',
        ]);

        return $this->intentar(fn () => $this->tablero->adjuntar($tarjeta, $r->user(), $r->file('archivos', []), $data['enlace'] ?? null), 'Adjunto guardado.');
    }

    public function verAdjunto(Request $r, LanzamientoAdjunto $adjunto): StreamedResponse|RedirectResponse
    {
        if ($adjunto->enlace) {
            return redirect()->away($adjunto->enlace);
        }
        abort_unless($adjunto->path && Storage::disk(LanzamientoAdjunto::DISCO)->exists($adjunto->path), 404);

        return $r->boolean('descargar')
            ? Storage::disk(LanzamientoAdjunto::DISCO)->download($adjunto->path, $adjunto->nombre)
            : Storage::disk(LanzamientoAdjunto::DISCO)->response($adjunto->path, $adjunto->nombre);
    }

    public function vincular(Request $r, LanzamientoTarjeta $tarjeta): RedirectResponse
    {
        $data = $r->validate([
            'tipo' => ['required', Rule::in(array_keys(LanzamientoVinculo::TIPOS))],
            'vinculo_id' => ['required', 'integer'],
        ], ['vinculo_id.required' => 'Elija qué ligar.']);

        return $this->intentar(fn () => $this->tablero->vincular($tarjeta, $r->user(), $data['tipo'], (int) $data['vinculo_id']), 'Quedó ligado a la tarjeta.');
    }

    public function desvincular(Request $r, LanzamientoVinculo $vinculo): RedirectResponse
    {
        return $this->intentar(fn () => $this->tablero->desvincular($vinculo, $r->user()));
    }

    /** Buscador para ligar: cualquier referencia, o las solicitudes de este contenedor. */
    public function vinculables(Request $r, LanzamientoTarjeta $tarjeta): JsonResponse
    {
        $d = $r->validate([
            'tipo' => ['required', Rule::in(array_keys(LanzamientoVinculo::TIPOS))],
            'q' => ['nullable', 'string', 'max:80'],
        ]);
        $q = trim((string) ($d['q'] ?? ''));
        $como = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $q).'%';

        $filas = $d['tipo'] === 'producto'
            ? Producto::query()
                ->when($q !== '', fn ($b) => $b->where(fn ($w) => $w->where('nombre', 'like', $como)->orWhere('referencia', 'like', $como)))
                ->orderBy('nombre')->limit(20)->get(['id', 'nombre', 'referencia'])
            : $this->tablero->solicitudesDe($tarjeta->lanzamiento)
                ->filter(fn ($s) => $q === '' || str_contains(mb_strtolower("{$s->numero} {$s->asunto}"), mb_strtolower($q)))
                ->take(20);

        return response()->json($filas->map(fn ($m) => [
            'id' => $m->getKey(),
            'etiqueta' => $this->tablero->describirVinculo($d['tipo'], $m)['etiqueta'],
        ])->values());
    }

    public function marcar(Request $r, LanzamientoItem $item): RedirectResponse
    {
        $data = $r->validate(['hecho' => ['required', 'boolean']]);

        return $this->intentar(fn () => $this->tablero->marcarItem($item, (bool) $data['hecho'], $r->user()));
    }

    public function comentar(Request $r, LanzamientoTarjeta $tarjeta): RedirectResponse
    {
        $data = $r->validate(['cuerpo' => ['required', 'string', 'max:2000']]);

        return $this->intentar(fn () => $this->tablero->comentar($tarjeta, $r->user(), $data['cuerpo']), 'Comentario agregado.');
    }

    // ───────────────────────── internos ─────────────────────────

    private function intentar(\Closure $accion, ?string $ok = null): RedirectResponse
    {
        try {
            $accion();
        } catch (AuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return $ok ? back()->with('success', $ok) : back();
    }

    /** Quienes pueden ser responsables de una tarjeta o de resolver un bloqueo. */
    private function usuariosDelTablero(): array
    {
        $roles = \Spatie\Permission\Models\Role::whereIn('name', ['Aracely', 'Gerencia', 'Marketing', 'Gerente', 'AdminBodega'])
            ->where('guard_name', 'web')->pluck('name')->all();

        return $roles
            ? User::role($roles)->orderBy('name')->get(['id', 'name'])->map(fn (User $u) => ['id' => $u->id, 'nombre' => $u->name])->all()
            : [];
    }
}
