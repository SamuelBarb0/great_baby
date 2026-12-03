<?php

namespace App\Modules\Tareas\Services;

use App\Auth\Permisos;
use App\Models\NotificacionErp;
use App\Models\User;
use App\Modules\Tareas\Models\Tarea;
use App\Modules\Tareas\Models\TareaAdjunto;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Las reglas de las tareas del equipo («Requerimientos Marketing V5», 2.6):
 *
 *  - El director (permiso «tareas_equipo») crea y asigna tareas, cambia fechas y
 *    prioridades, aprueba y reabre.
 *  - El responsable actualiza el estado, comenta y adjunta evidencias.
 *  - Lo que el colaborador anota por su cuenta queda como «actividad», nunca
 *    como tarea asignada.
 *  - Bloquear exige motivo y qué se necesita para seguir.
 *  - Una tarea que requiere aprobación no se finaliza sin ella.
 *  - Cada cambio deja su rastro con usuario, fecha y hora.
 *
 * Lo que no se puede hacer se rechaza con InvalidArgumentException, cuyo
 * mensaje es el que ve la persona.
 */
class GestionTareas
{
    /** Cuántos días hacia atrás puede anotar una actividad quien no dirige. */
    public const DIAS_ATRAS_ACTIVIDAD = 7;

    public function dirige(?User $u): bool
    {
        return Permisos::puede($u, 'tareas_equipo');
    }

    public function puedeEntrar(?User $u): bool
    {
        return Permisos::puede($u, 'tareas') || $this->dirige($u);
    }

    public function puedeVer(Tarea $t, ?User $u): bool
    {
        return $u && ($this->dirige($u) || $t->responsable_id === $u->id || $t->creado_por === $u->id);
    }

    /** Cambiar el estado, comentar y adjuntar: el responsable o quien dirige. */
    public function puedeTrabajar(Tarea $t, ?User $u): bool
    {
        return $u && ($this->dirige($u) || $t->responsable_id === $u->id);
    }

    /** Nombre, detalle, responsable, fecha y prioridad: quien dirige; una actividad, también quien la anotó. */
    public function puedeEditar(Tarea $t, ?User $u): bool
    {
        return $u && ($this->dirige($u) || ($t->esActividad() && $t->creado_por === $u->id));
    }

    /**
     * A quién se le puede asignar una tarea: el equipo que entra a Tareas.
     *
     * Aracely y Gerencia entran siempre (son root), así que también cuentan,
     * tengan o no la casilla: con los permisos sembrados la tienen, y sin
     * sembrar la matriz de respaldo no los nombra.
     */
    public function equipo(): Collection
    {
        $roots = \Spatie\Permission\Models\Role::whereIn('name', ['Aracely', 'Gerencia'])->pluck('name')->all();

        return Permisos::usuariosQuePueden('tareas')->get(['users.id', 'users.name'])
            ->merge(Permisos::usuariosQuePueden('tareas_equipo')->get(['users.id', 'users.name']))
            ->merge($roots ? User::role($roots)->get(['users.id', 'users.name']) : [])
            ->unique('id')->sortBy('name')->values();
    }

    public function crearTarea(array $d, User $autor): Tarea
    {
        if (! $this->dirige($autor)) {
            throw new InvalidArgumentException('Sólo quien dirige el equipo asigna tareas. Lo que usted hizo por su cuenta anótelo con «Registrar actividad».');
        }
        $this->validarResponsable((int) $d['responsable_id']);

        return DB::transaction(function () use ($d, $autor) {
            $t = Tarea::create([
                'tipo' => Tarea::TAREA,
                'titulo' => $d['titulo'],
                'detalle' => $d['detalle'] ?? null,
                'responsable_id' => (int) $d['responsable_id'],
                'creado_por' => $autor->id,
                'unidad' => $d['unidad'],
                'prioridad' => $d['prioridad'] ?? 'normal',
                'estado' => 'por_hacer',
                'fecha' => $d['fecha'] ?? null,
                'requiere_aprobacion' => (bool) ($d['requiere_aprobacion'] ?? false),
                ...$this->relacion($d),
            ]);
            $this->anotar($t, $autor, 'asignacion', "Creó la tarea y se la asignó a {$t->responsable->name}.");
            $this->avisar($t->responsable_id, $autor, $t, "Nueva tarea: {$t->titulo}",
                ($t->fecha ? 'Entrega: '.$t->fecha->format('Y-m-d').'. ' : '').'Prioridad '.mb_strtolower(Tarea::PRIORIDADES[$t->prioridad]).'.');

            return $t;
        });
    }

    public function registrarActividad(array $d, User $autor): Tarea
    {
        $fecha = isset($d['fecha']) ? \Illuminate\Support\Carbon::parse($d['fecha'])->startOfDay() : now()->startOfDay();
        $this->validarFechaActividad($fecha, $autor);

        return DB::transaction(function () use ($d, $autor, $fecha) {
            $t = Tarea::create([
                'tipo' => Tarea::ACTIVIDAD,
                'titulo' => $d['titulo'],
                'detalle' => $d['detalle'] ?? null,
                'responsable_id' => $autor->id,
                'creado_por' => $autor->id,
                'unidad' => $d['unidad'],
                'area' => $d['area'],
                'estado' => $d['estado'] ?? 'realizada',
                'fecha' => $fecha->toDateString(),
                'finalizada_en' => ($d['estado'] ?? 'realizada') === 'realizada' ? now() : null,
                ...$this->relacion($d),
            ]);
            $this->anotar($t, $autor, 'estado', 'Registró la actividad como «'.$t->estadoLabel().'».');

            return $t;
        });
    }

    /** Cambia los datos de la tarea y deja escrito qué cambió. */
    public function editar(Tarea $t, array $d, User $autor): Tarea
    {
        if (! $this->puedeEditar($t, $autor)) {
            throw new InvalidArgumentException('Sólo quien dirige el equipo cambia los datos de una tarea.');
        }
        if (! $t->esActividad() && isset($d['responsable_id'])) {
            $this->validarResponsable((int) $d['responsable_id']);
        }
        if ($t->esActividad() && isset($d['fecha'])) {
            $this->validarFechaActividad(\Illuminate\Support\Carbon::parse($d['fecha'])->startOfDay(), $autor);
        }

        $campos = $t->esActividad()
            ? ['titulo', 'detalle', 'unidad', 'area', 'fecha']
            : ['titulo', 'detalle', 'responsable_id', 'unidad', 'prioridad', 'fecha', 'requiere_aprobacion'];
        $nuevos = array_intersect_key($d, array_flip($campos));
        if (isset($nuevos['responsable_id'])) {
            $nuevos['responsable_id'] = (int) $nuevos['responsable_id'];
        }
        if (array_key_exists('relacionado_tipo', $d)) {
            $nuevos += $this->relacion($d);
        }

        return DB::transaction(function () use ($t, $nuevos, $autor) {
            $antes = $t->responsable_id;
            $t->fill($nuevos);
            $cambios = $this->describirCambios($t);
            if (! $cambios) {
                return $t;
            }
            $t->save();

            if ($t->responsable_id !== $antes) {
                $t->load('responsable');
                $this->anotar($t, $autor, 'asignacion', "Reasignó la tarea a {$t->responsable->name}.");
                $this->avisar($t->responsable_id, $autor, $t, "Le asignaron una tarea: {$t->titulo}", 'Antes la tenía otra persona; el historial sigue en la tarea.');
                $cambios = array_values(array_filter($cambios, fn ($c) => ! str_starts_with($c, 'Responsable')));
            }
            if ($cambios) {
                $this->anotar($t, $autor, 'edicion', implode(' · ', $cambios));
                if (! $t->esActividad()) {
                    $this->avisar($t->responsable_id, $autor, $t, "Cambió la tarea: {$t->titulo}", implode(' · ', $cambios));
                }
            }

            return $t;
        });
    }

    /**
     * Mueve la tarea a otro estado.
     *
     * @param  array{motivo?: string, necesita?: string}  $extra  Lo que exige el bloqueo.
     */
    public function mover(Tarea $t, string $estado, User $autor, array $extra = []): Tarea
    {
        if (! $this->puedeTrabajar($t, $autor) && ! ($t->esActividad() && $t->creado_por === $autor->id)) {
            throw new InvalidArgumentException('Esta tarea la trabaja '.$t->responsable?->name.'.');
        }
        $estados = $t->esActividad() ? Tarea::ESTADOS_ACTIVIDAD : Tarea::ESTADOS_TAREA;
        if (! isset($estados[$estado])) {
            throw new InvalidArgumentException('Ese estado no existe.');
        }
        if ($estado === $t->estado) {
            return $t;
        }

        if (! $t->esActividad()) {
            if ($t->estado === 'pendiente_aprobacion') {
                throw new InvalidArgumentException('La tarea está esperando aprobación: se aprueba o se devuelve con observaciones.');
            }
            if ($t->estado === 'finalizado' && ! $this->dirige($autor)) {
                throw new InvalidArgumentException('Una tarea finalizada sólo la reabre quien dirige el equipo.');
            }
            if ($estado === 'finalizado' && $t->requiere_aprobacion && ! $this->dirige($autor)) {
                throw new InvalidArgumentException('Esta tarea requiere aprobación: envíela a «Pendiente de aprobación».');
            }
            if ($estado === 'bloqueado') {
                $motivo = trim((string) ($extra['motivo'] ?? ''));
                $necesita = trim((string) ($extra['necesita'] ?? ''));
                if ($motivo === '' || $necesita === '') {
                    throw new InvalidArgumentException('Para retener la tarea diga el motivo y qué se necesita para continuar.');
                }
            }
        }

        return DB::transaction(function () use ($t, $estado, $autor, $extra, $estados) {
            $antes = $t->estado;
            $t->estado = $estado;
            $cuerpo = 'Pasó de «'.($estados[$antes] ?? $antes).'» a «'.$estados[$estado].'».';
            $tipo = 'estado';

            if ($estado === 'bloqueado') {
                $t->bloqueo_motivo = trim($extra['motivo']);
                $t->bloqueo_necesita = trim($extra['necesita']);
                $cuerpo = "Retuvo la tarea. Motivo: {$t->bloqueo_motivo}. Se necesita: {$t->bloqueo_necesita}.";
                $tipo = 'bloqueo';
            } elseif ($antes === 'bloqueado') {
                $t->bloqueo_motivo = null;
                $t->bloqueo_necesita = null;
            }
            $cierra = $t->esActividad() ? 'realizada' : 'finalizado';
            $t->finalizada_en = $estado === $cierra ? now() : null;
            if ($antes === 'finalizado') {
                $t->aprobada_por = null;
                $t->aprobada_en = null;
                $cuerpo = 'Reabrió la tarea: pasa a «'.$estados[$estado].'».';
            }
            $t->save();
            $this->anotar($t, $autor, $tipo, $cuerpo);

            if (! $t->esActividad()) {
                // Avisa al otro lado: si mueve el responsable, a quien la asignó;
                // si la mueve quien dirige, al responsable.
                $para = $autor->id === $t->responsable_id ? $t->creado_por : $t->responsable_id;
                $titulo = match ($estado) {
                    'pendiente_aprobacion' => "Para aprobar: {$t->titulo}",
                    'bloqueado' => "Tarea retenida: {$t->titulo}",
                    'finalizado' => "Tarea finalizada: {$t->titulo}",
                    default => "Tarea {$estados[$estado]}: {$t->titulo}",
                };
                $this->avisar($para, $autor, $t, $titulo, $cuerpo);
            }

            return $t;
        });
    }

    public function aprobar(Tarea $t, User $autor): Tarea
    {
        $this->exigirAprobacionPendiente($t, $autor);

        return DB::transaction(function () use ($t, $autor) {
            $t->update(['estado' => 'finalizado', 'aprobada_por' => $autor->id, 'aprobada_en' => now(), 'finalizada_en' => now()]);
            $this->anotar($t, $autor, 'aprobacion', 'Aprobó la tarea: queda finalizada.');
            $this->avisar($t->responsable_id, $autor, $t, "Aprobada: {$t->titulo}", 'Quedó finalizada.');

            return $t;
        });
    }

    public function devolver(Tarea $t, string $observaciones, User $autor): Tarea
    {
        $this->exigirAprobacionPendiente($t, $autor);
        $observaciones = trim($observaciones);
        if ($observaciones === '') {
            throw new InvalidArgumentException('Diga qué hay que ajustar.');
        }

        return DB::transaction(function () use ($t, $observaciones, $autor) {
            $t->update(['estado' => 'en_proceso']);
            $this->anotar($t, $autor, 'devolucion', "Devolvió la tarea con ajustes: {$observaciones}");
            $this->avisar($t->responsable_id, $autor, $t, "Ajustes pedidos: {$t->titulo}", $observaciones);

            return $t;
        });
    }

    public function comentar(Tarea $t, string $cuerpo, User $autor): void
    {
        if (! $this->puedeVer($t, $autor)) {
            throw new InvalidArgumentException('No tiene acceso a esta tarea.');
        }
        $cuerpo = trim($cuerpo);
        if ($cuerpo === '') {
            throw new InvalidArgumentException('Escriba el comentario.');
        }
        $this->anotar($t, $autor, 'comentario', $cuerpo);
        if (! $t->esActividad()) {
            $para = $autor->id === $t->responsable_id ? $t->creado_por : $t->responsable_id;
            $this->avisar($para, $autor, $t, "Comentario en: {$t->titulo}", Str::limit($cuerpo, 180));
        }
    }

    /**
     * Guarda archivos y/o un enlace como adjuntos.
     *
     * @param  UploadedFile[]  $archivos
     * @return int Cuántos adjuntos quedaron.
     */
    public function adjuntar(Tarea $t, array $archivos, ?string $enlace, User $autor): int
    {
        if (! $this->puedeVer($t, $autor)) {
            throw new InvalidArgumentException('No tiene acceso a esta tarea.');
        }
        $n = 0;
        foreach ($archivos as $archivo) {
            $ext = strtolower($archivo->getClientOriginalExtension());
            $path = $archivo->storeAs('tareas/'.now()->format('Y/m'), Str::uuid().($ext ? ".{$ext}" : ''), TareaAdjunto::DISCO);
            $t->adjuntos()->create([
                'user_id' => $autor->id,
                'nombre' => Str::limit($archivo->getClientOriginalName(), 250, ''),
                'path' => $path,
                'mime' => $archivo->getMimeType(),
                'tamano' => $archivo->getSize(),
            ]);
            $n++;
        }
        $enlace = trim((string) $enlace);
        if ($enlace !== '') {
            $t->adjuntos()->create(['user_id' => $autor->id, 'nombre' => Str::limit($enlace, 250, ''), 'enlace' => $enlace]);
            $n++;
        }
        if ($n > 0) {
            $this->anotar($t, $autor, 'adjunto', $n === 1 ? 'Adjuntó un archivo o enlace.' : "Adjuntó {$n} archivos o enlaces.");
            if (! $t->esActividad()) {
                $para = $autor->id === $t->responsable_id ? $t->creado_por : $t->responsable_id;
                $this->avisar($para, $autor, $t, "Nuevo adjunto en: {$t->titulo}", $n === 1 ? '1 archivo o enlace.' : "{$n} archivos o enlaces.");
            }
        }

        return $n;
    }

    public function anotar(Tarea $t, ?User $autor, string $tipo, string $cuerpo): void
    {
        $t->comentarios()->create(['user_id' => $autor?->id, 'tipo' => $tipo, 'cuerpo' => $cuerpo]);
    }

    public function urlDe(Tarea $t): string
    {
        return "/app/tareas?abierta={$t->id}";
    }

    private function avisar(?int $para, ?User $autor, Tarea $t, string $titulo, string $mensaje): void
    {
        if (! $para || $para === $autor?->id) {
            return;
        }
        NotificacionErp::crear([
            'user_id' => $para,
            'tipo' => 'tarea',
            'titulo' => Str::limit($titulo, 180),
            'mensaje' => Str::limit(($autor ? "{$autor->name}: " : '').$mensaje, 480),
            'url' => $this->urlDe($t),
            'icono' => 'heroicon-o-clipboard-document-check',
            'color' => 'primary',
        ]);
    }

    private function exigirAprobacionPendiente(Tarea $t, User $autor): void
    {
        if (! $this->dirige($autor)) {
            throw new InvalidArgumentException('Sólo quien dirige el equipo aprueba tareas.');
        }
        if ($t->esActividad() || $t->estado !== 'pendiente_aprobacion') {
            throw new InvalidArgumentException('La tarea no está pendiente de aprobación.');
        }
    }

    private function validarResponsable(int $id): void
    {
        if (! $this->equipo()->contains('id', $id)) {
            throw new InvalidArgumentException('Esa persona no está en el equipo que usa Tareas.');
        }
    }

    private function validarFechaActividad(\Illuminate\Support\Carbon $fecha, User $autor): void
    {
        if ($fecha->gt(now()->startOfDay())) {
            throw new InvalidArgumentException('Una actividad se anota el día en que se hizo: no puede ser una fecha futura.');
        }
        if (! $this->dirige($autor) && $fecha->lt(now()->startOfDay()->subDays(self::DIAS_ATRAS_ACTIVIDAD))) {
            throw new InvalidArgumentException('Puede anotar actividades de hasta '.self::DIAS_ATRAS_ACTIVIDAD.' días atrás. Para una más vieja, pídaselo a quien dirige el equipo.');
        }
    }

    /** relacionado_tipo/relacionado_id, validando que el registro exista. */
    private function relacion(array $d): array
    {
        $tipo = $d['relacionado_tipo'] ?? null;
        $id = $d['relacionado_id'] ?? null;
        if (! $tipo || ! $id) {
            return ['relacionado_tipo' => null, 'relacionado_id' => null];
        }
        $modelo = Tarea::RELACIONABLES[$tipo]['modelo'] ?? null;
        if (! $modelo || ! $modelo::whereKey($id)->exists()) {
            throw new InvalidArgumentException('El registro relacionado ya no existe.');
        }

        return ['relacionado_tipo' => $tipo, 'relacionado_id' => (int) $id];
    }

    /** Los cambios de la tarea en palabras: «Fecha de entrega: 2026-12-05 → 2026-12-08». */
    private function describirCambios(Tarea $t): array
    {
        $nombres = [
            'titulo' => 'Nombre', 'detalle' => 'Detalle', 'responsable_id' => 'Responsable', 'unidad' => 'Unidad de negocio',
            'area' => 'Área', 'prioridad' => 'Prioridad', 'fecha' => $t->esActividad() ? 'Fecha' : 'Fecha de entrega',
            'requiere_aprobacion' => 'Requiere aprobación', 'relacionado_tipo' => 'Relacionado con', 'relacionado_id' => 'Relacionado con',
        ];
        $valor = function (string $campo, $v) {
            return match ($campo) {
                'responsable_id' => User::find($v)?->name ?? '—',
                'unidad' => Tarea::UNIDADES[$v] ?? $v,
                'area' => Tarea::AREAS[$v] ?? ($v ?: '—'),
                'prioridad' => Tarea::PRIORIDADES[$v] ?? $v,
                'requiere_aprobacion' => $v ? 'sí' : 'no',
                'fecha' => $v ? \Illuminate\Support\Carbon::parse($v)->format('Y-m-d') : 'sin fecha',
                'detalle' => '(actualizado)',
                default => (string) ($v ?? '—'),
            };
        };

        $cambios = [];
        foreach ($t->getDirty() as $campo => $nuevo) {
            if (! isset($nombres[$campo])) {
                continue;
            }
            $antes = $t->getOriginal($campo);
            if ($campo === 'fecha') {
                $antes = $antes ? \Illuminate\Support\Carbon::parse($antes)->toDateString() : null;
                $nuevo = $nuevo ? \Illuminate\Support\Carbon::parse($nuevo)->toDateString() : null;
                if ($antes === $nuevo) {
                    continue;
                }
            }
            if (in_array($campo, ['relacionado_tipo', 'relacionado_id'], true)) {
                $cambios['relacionado'] = 'Cambió el registro relacionado';
                continue;
            }
            $cambios[$campo] = $campo === 'detalle'
                ? 'Actualizó el detalle'
                : "{$nombres[$campo]}: {$valor($campo, $antes)} → {$valor($campo, $nuevo)}";
        }

        return array_values($cambios);
    }
}
