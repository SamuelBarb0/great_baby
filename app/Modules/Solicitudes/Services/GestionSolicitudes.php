<?php

namespace App\Modules\Solicitudes\Services;

use App\Auth\Permisos;
use App\Models\NotificacionErp;
use App\Models\User;
use App\Modules\Compras\Models\Importacion;
use App\Modules\Dropi\Models\Producto;
use App\Modules\Solicitudes\Models\ProductoCaracteristica;
use App\Modules\Solicitudes\Models\Solicitud;
use App\Modules\Solicitudes\Models\SolicitudAdjunto;
use App\Modules\Tareas\Models\Tarea;
use App\Modules\Tareas\Services\GestionTareas;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Las reglas de las solicitudes entre áreas («Requerimientos Marketing V5»,
 * 3.3 y 4):
 *
 *  - Quien pide elige el área que atiende; el sistema le avisa a esa área.
 *  - El área la acepta y queda una persona responsable.
 *  - «Requiere información», «Rechazada» y «Retenida» exigen el porqué.
 *  - Finalizar exige la respuesta.
 *  - Una solicitud que implica trabajo genera una tarea, sin volver a escribir.
 *  - Compras registra características por referencia, que aparecen en la ficha
 *    del producto para Marketing.
 *
 * Lo que no se puede hacer se rechaza con InvalidArgumentException.
 */
class GestionSolicitudes
{
    public function __construct(private GestionTareas $tareas) {}

    public function puedeEntrar(?User $u): bool
    {
        return Permisos::puede($u, 'solicitudes');
    }

    public function esRoot(?User $u): bool
    {
        return (bool) $u?->hasAnyRole(['Aracely', 'Gerencia']);
    }

    public function puedeVer(Solicitud $s, ?User $u): bool
    {
        if (! $u) {
            return false;
        }
        $areas = Solicitud::areasDe($u);

        return $this->esRoot($u) || $s->creado_por === $u->id || $s->responsable_id === $u->id
            || in_array($s->area_responsable, $areas, true) || in_array($s->area_solicitante, $areas, true);
    }

    /** Cambiar el estado, asignar y registrar características: el área que la atiende. */
    public function puedeAtender(Solicitud $s, ?User $u): bool
    {
        return $u && ($this->esRoot($u) || $s->responsable_id === $u->id || in_array($s->area_responsable, Solicitud::areasDe($u), true));
    }

    public function crear(array $d, User $autor): Solicitud
    {
        $mias = Solicitud::areasDe($autor);
        if (! in_array($d['area_solicitante'], $mias, true)) {
            throw new InvalidArgumentException('Pida desde su propia área.');
        }
        if (! empty($d['responsable_id']) && ! Solicitud::miembros($d['area_responsable'])->contains('id', (int) $d['responsable_id'])) {
            throw new InvalidArgumentException('Esa persona no es de '.Solicitud::AREAS[$d['area_responsable']].'.');
        }

        return DB::transaction(function () use ($d, $autor) {
            $s = Solicitud::create([
                'numero' => Solicitud::siguienteNumero(),
                'asunto' => $d['asunto'],
                'descripcion' => $d['descripcion'] ?? null,
                'area_solicitante' => $d['area_solicitante'],
                'area_responsable' => $d['area_responsable'],
                'responsable_id' => ! empty($d['responsable_id']) ? (int) $d['responsable_id'] : null,
                'creado_por' => $autor->id,
                'fecha_requerida' => $d['fecha_requerida'] ?? null,
                'prioridad' => $d['prioridad'] ?? 'normal',
                'unidad' => $d['unidad'] ?? 'transversal',
                'estado' => 'pendiente',
                ...$this->relacion($d),
            ]);
            $this->anotar($s, $autor, 'estado', 'Creó la solicitud para '.Solicitud::AREAS[$s->area_responsable].'.');
            $this->avisarAlArea($s, $autor, "Nueva solicitud {$s->numero}: {$s->asunto}",
                'De '.Solicitud::AREAS[$s->area_solicitante].($s->fecha_requerida ? '. Se necesita para el '.$s->fecha_requerida->format('Y-m-d') : '').'.');

            return $s;
        });
    }

    /**
     * La solicitud que nace sola cuando se registra un contenedor (4.2): Compras
     * debe cargar el listado de productos y lo que Marketing necesita saber.
     */
    public function desdeContenedor(Importacion $imp, ?User $autor): Solicitud
    {
        return DB::transaction(function () use ($imp, $autor) {
            $s = Solicitud::create([
                'numero' => Solicitud::siguienteNumero(),
                'asunto' => 'Información del contenedor '.trim($imp->numero.' '.($imp->contenedor ? "· {$imp->contenedor}" : '')),
                'descripcion' => "Cargue el listado de productos del contenedor (Excel, PDF u otro documento) y, por referencia:\n"
                    ."· Referencia o código y nombre.\n"
                    ."· Características: materiales, componentes, funciones.\n"
                    ."· Elementos especiales: luces, sonidos, baterías, electrónicos, accesorios.\n"
                    ."· Variantes: colores, tallas, modelos o presentaciones.\n"
                    ."· Observaciones para presentar el producto.\n"
                    .'· Soportes: fotos, fichas técnicas, manuales.',
                'area_solicitante' => 'marketing',
                'area_responsable' => 'compras',
                'creado_por' => $autor?->id,
                'prioridad' => 'normal',
                'unidad' => 'transversal',
                'estado' => 'pendiente',
                'relacionado_tipo' => 'contenedor',
                'relacionado_id' => $imp->id,
            ]);
            $this->anotar($s, $autor, 'estado', 'Se creó sola al registrar el contenedor.');
            $this->avisarAlArea($s, $autor, "Contenedor nuevo: cargue su información ({$s->numero})",
                'Marketing necesita el listado y las características de las referencias.');

            return $s;
        });
    }

    public function mover(Solicitud $s, string $estado, User $autor, ?string $motivo = null, ?string $respuesta = null): Solicitud
    {
        if (! isset(Solicitud::ESTADOS[$estado])) {
            throw new InvalidArgumentException('Ese estado no existe.');
        }
        if (! $this->puedeAtender($s, $autor)) {
            throw new InvalidArgumentException('Esta solicitud la atiende '.Solicitud::AREAS[$s->area_responsable].'.');
        }
        if ($estado === $s->estado) {
            return $s;
        }
        $motivo = trim((string) $motivo);
        $respuesta = trim((string) $respuesta);
        if (in_array($estado, Solicitud::CON_MOTIVO, true) && $motivo === '') {
            throw new InvalidArgumentException(match ($estado) {
                'requiere_info' => 'Explique qué información o documento hace falta.',
                'rechazada' => 'Diga por qué no se puede atender.',
                default => 'Explique qué la está reteniendo.',
            });
        }
        if ($estado === 'finalizada' && $respuesta === '') {
            throw new InvalidArgumentException('Escriba la respuesta o lo que se entregó.');
        }

        return DB::transaction(function () use ($s, $estado, $autor, $motivo, $respuesta) {
            $antes = $s->estado;
            $s->estado = $estado;
            $s->motivo = in_array($estado, Solicitud::CON_MOTIVO, true) ? $motivo : null;
            if ($estado === 'finalizada') {
                $s->respuesta = $respuesta;
            }
            $s->finalizada_en = in_array($estado, Solicitud::CERRADAS, true) ? now() : null;
            // Quien la acepta o la empieza queda como responsable si no había.
            if (! $s->responsable_id && in_array($estado, ['aceptada', 'en_proceso', 'finalizada'], true)) {
                $s->responsable_id = $autor->id;
            }
            $s->save();

            $cuerpo = 'Pasó de «'.Solicitud::ESTADOS[$antes].'» a «'.Solicitud::ESTADOS[$estado].'».'
                .($s->motivo ? " {$s->motivo}" : '')
                .($estado === 'finalizada' ? " Respuesta: {$respuesta}" : '');
            $this->anotar($s, $autor, 'estado', $cuerpo);
            $this->avisar($s->creado_por, $autor, $s, "{$s->numero}: ".Solicitud::ESTADOS[$estado], Str::limit($s->asunto.'. '.($s->motivo ?: $respuesta), 400));

            return $s;
        });
    }

    public function asignar(Solicitud $s, int $responsableId, User $autor): Solicitud
    {
        if (! $this->puedeAtender($s, $autor)) {
            throw new InvalidArgumentException('Esta solicitud la atiende '.Solicitud::AREAS[$s->area_responsable].'.');
        }
        $persona = Solicitud::miembros($s->area_responsable)->firstWhere('id', $responsableId);
        if (! $persona) {
            throw new InvalidArgumentException('Esa persona no es de '.Solicitud::AREAS[$s->area_responsable].'.');
        }
        $s->update(['responsable_id' => $responsableId]);
        $this->anotar($s, $autor, 'asignacion', "Asignó la solicitud a {$persona->name}.");
        $this->avisar($responsableId, $autor, $s, "Le asignaron {$s->numero}: {$s->asunto}", 'Solicitud de '.Solicitud::AREAS[$s->area_solicitante].'.');

        return $s;
    }

    public function comentar(Solicitud $s, string $cuerpo, User $autor): void
    {
        if (! $this->puedeVer($s, $autor)) {
            throw new InvalidArgumentException('No tiene acceso a esta solicitud.');
        }
        $cuerpo = trim($cuerpo);
        if ($cuerpo === '') {
            throw new InvalidArgumentException('Escriba el comentario.');
        }
        $this->anotar($s, $autor, 'comentario', $cuerpo);
        $this->avisarAlOtroLado($s, $autor, "Comentario en {$s->numero}", Str::limit($cuerpo, 180));
    }

    /** @param  UploadedFile[]  $archivos */
    public function adjuntar(Solicitud $s, array $archivos, ?string $enlace, User $autor): int
    {
        if (! $this->puedeVer($s, $autor)) {
            throw new InvalidArgumentException('No tiene acceso a esta solicitud.');
        }
        $n = 0;
        foreach ($archivos as $archivo) {
            $ext = strtolower($archivo->getClientOriginalExtension());
            $s->adjuntos()->create([
                'user_id' => $autor->id,
                'nombre' => Str::limit($archivo->getClientOriginalName(), 250, ''),
                'path' => $archivo->storeAs('solicitudes/'.now()->format('Y/m'), Str::uuid().($ext ? ".{$ext}" : ''), SolicitudAdjunto::DISCO),
                'mime' => $archivo->getMimeType(),
                'tamano' => $archivo->getSize(),
            ]);
            $n++;
        }
        $enlace = trim((string) $enlace);
        if ($enlace !== '') {
            $s->adjuntos()->create(['user_id' => $autor->id, 'nombre' => Str::limit($enlace, 250, ''), 'enlace' => $enlace]);
            $n++;
        }
        if ($n > 0) {
            $this->anotar($s, $autor, 'adjunto', $n === 1 ? 'Adjuntó un archivo o enlace.' : "Adjuntó {$n} archivos o enlaces.");
            $this->avisarAlOtroLado($s, $autor, "Nueva información en {$s->numero}", $n === 1 ? '1 archivo o enlace.' : "{$n} archivos o enlaces.");
        }

        return $n;
    }

    /** Lo que Compras informa de una referencia; Marketing lo ve en la ficha. */
    public function registrarCaracteristica(Solicitud $s, array $d, User $autor): ProductoCaracteristica
    {
        if (! $this->puedeAtender($s, $autor)) {
            throw new InvalidArgumentException('Las características las registra el área que atiende la solicitud.');
        }
        $producto = Producto::find($d['producto_id']);
        if (! $producto) {
            throw new InvalidArgumentException('Ese producto no existe.');
        }
        $texto = trim((string) $d['texto']);
        if ($texto === '') {
            throw new InvalidArgumentException('Escriba la característica.');
        }

        return DB::transaction(function () use ($s, $d, $autor, $producto, $texto) {
            $c = ProductoCaracteristica::create([
                'producto_id' => $producto->id,
                'importacion_id' => $s->importacionId(),
                'solicitud_id' => $s->id,
                'categoria' => $d['categoria'],
                'texto' => $texto,
                'creado_por' => $autor->id,
            ]);
            $etiqueta = trim(($producto->referencia ? "{$producto->referencia} · " : '').$producto->nombre);
            $this->anotar($s, $autor, 'caracteristica', "Registró en {$etiqueta} ({$c->paraVista()['categoria_label']}): {$texto}");
            // Marketing se entera aunque no haya sido quien pidió.
            foreach (Solicitud::miembros('marketing') as $m) {
                $this->avisar($m->id, $autor, $s, "Compras informó sobre {$etiqueta}", Str::limit($texto, 300), "/app/marketing/producto/{$producto->id}/ficha");
            }

            return $c;
        });
    }

    /** Una solicitud que implica trabajo genera una tarea, sin volver a escribir. */
    public function crearTarea(Solicitud $s, array $d, User $autor): Tarea
    {
        if (! $this->puedeVer($s, $autor)) {
            throw new InvalidArgumentException('No tiene acceso a esta solicitud.');
        }
        if ($s->tarea_id) {
            throw new InvalidArgumentException('Esta solicitud ya tiene su tarea.');
        }

        return DB::transaction(function () use ($s, $d, $autor) {
            $t = $this->tareas->crearTarea([
                'titulo' => Str::limit($s->asunto, 160, ''),
                'detalle' => trim(($s->descripcion ?? '')."\n\nDe la solicitud {$s->numero}."),
                'responsable_id' => $d['responsable_id'],
                'unidad' => $s->unidad,
                'prioridad' => $s->prioridad,
                'fecha' => $d['fecha'] ?? $s->fecha_requerida?->toDateString(),
                'relacionado_tipo' => 'solicitud',
                'relacionado_id' => $s->id,
            ], $autor);
            $s->update(['tarea_id' => $t->id]);
            $this->anotar($s, $autor, 'tarea', "Creó la tarea #{$t->id} para {$t->responsable->name}.");

            return $t;
        });
    }

    public function anotar(Solicitud $s, ?User $autor, string $tipo, string $cuerpo): void
    {
        $s->comentarios()->create(['user_id' => $autor?->id, 'tipo' => $tipo, 'cuerpo' => $cuerpo]);
    }

    public function urlDe(Solicitud $s): string
    {
        return "/app/solicitudes?abierta={$s->id}";
    }

    /** Si habla quien pidió, al que atiende (o a toda el área); si no, a quien pidió. */
    private function avisarAlOtroLado(Solicitud $s, User $autor, string $titulo, string $mensaje): void
    {
        if ($autor->id === $s->creado_por) {
            $s->responsable_id
                ? $this->avisar($s->responsable_id, $autor, $s, $titulo, $mensaje)
                : $this->avisarAlArea($s, $autor, $titulo, $mensaje);

            return;
        }
        $this->avisar($s->creado_por, $autor, $s, $titulo, $mensaje);
    }

    private function avisarAlArea(Solicitud $s, ?User $autor, string $titulo, string $mensaje): void
    {
        $para = $s->responsable_id ? collect([$s->responsable_id]) : Solicitud::miembros($s->area_responsable)->pluck('id');
        foreach ($para as $id) {
            $this->avisar($id, $autor, $s, $titulo, $mensaje);
        }
    }

    private function avisar(?int $para, ?User $autor, Solicitud $s, string $titulo, string $mensaje, ?string $url = null): void
    {
        if (! $para || $para === $autor?->id) {
            return;
        }
        NotificacionErp::crear([
            'user_id' => $para,
            'tipo' => 'solicitud',
            'titulo' => Str::limit($titulo, 180),
            'mensaje' => Str::limit(($autor ? "{$autor->name}: " : '').$mensaje, 480),
            'url' => $url ?? $this->urlDe($s),
            'icono' => 'heroicon-o-inbox-arrow-down',
            'color' => 'info',
        ]);
    }

    private function relacion(array $d): array
    {
        $tipo = $d['relacionado_tipo'] ?? null;
        $id = $d['relacionado_id'] ?? null;
        if (! $tipo || ! $id) {
            return ['relacionado_tipo' => null, 'relacionado_id' => null];
        }
        $modelo = Solicitud::RELACIONABLES[$tipo]['modelo'] ?? null;
        if (! $modelo || ! $modelo::whereKey($id)->exists()) {
            throw new InvalidArgumentException('El registro relacionado ya no existe.');
        }

        return ['relacionado_tipo' => $tipo, 'relacionado_id' => (int) $id];
    }
}
