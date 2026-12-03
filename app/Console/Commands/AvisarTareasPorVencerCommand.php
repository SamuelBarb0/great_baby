<?php

namespace App\Console\Commands;

use App\Models\NotificacionErp;
use App\Modules\Tareas\Models\Tarea;
use App\Modules\Tareas\Services\GestionTareas;
use Illuminate\Console\Command;

/**
 * Avisa al responsable de cada tarea que vence mañana, que vence hoy o que ya
 * se venció («Requerimientos Marketing V5», punto 10: «tarea próxima a vencer o
 * vencida»). Una vez por día y por tarea: `aviso_vencimiento_en` guarda el día
 * del último aviso para no repetirlo si el comando corre dos veces.
 *
 * Las tareas retenidas no se avisan: ya están esperando algo que no depende
 * del responsable, y el motivo quedó escrito.
 */
class AvisarTareasPorVencerCommand extends Command
{
    protected $signature = 'tareas:avisar-vencimientos {--dry-run : sólo muestra, no avisa}';

    protected $description = 'Avisa de las tareas del equipo que vencen mañana, hoy o ya se vencieron';

    public function handle(GestionTareas $tareas): int
    {
        $hoy = now()->startOfDay();
        $seco = (bool) $this->option('dry-run');

        $pendientes = Tarea::query()
            ->where('tipo', Tarea::TAREA)
            ->whereIn('estado', ['por_hacer', 'en_proceso'])
            ->whereNotNull('fecha')
            ->where('fecha', '<=', $hoy->copy()->addDay()->toDateString())
            ->where(fn ($q) => $q->whereNull('aviso_vencimiento_en')->orWhere('aviso_vencimiento_en', '<', $hoy->toDateString()))
            ->get();

        foreach ($pendientes as $t) {
            $dias = (int) $hoy->diffInDays($t->fecha, false);
            $cuando = match (true) {
                $dias < 0 => 'se venció hace '.abs($dias).' '.(abs($dias) === 1 ? 'día' : 'días'),
                $dias === 0 => 'vence hoy',
                default => 'vence mañana',
            };
            $this->line("· #{$t->id} {$t->titulo}: {$cuando}");
            if ($seco) {
                continue;
            }

            NotificacionErp::crear([
                'user_id' => $t->responsable_id,
                'tipo' => 'tarea',
                'titulo' => ($dias < 0 ? 'Tarea vencida: ' : 'Tarea por vencer: ').$t->titulo,
                'mensaje' => ucfirst($cuando).' (entrega: '.$t->fecha->format('Y-m-d').').',
                'url' => $tareas->urlDe($t),
                'icono' => 'heroicon-o-clock',
                'color' => $dias < 0 ? 'danger' : 'warning',
            ]);
            $t->forceFill(['aviso_vencimiento_en' => $hoy->toDateString()])->saveQuietly();
        }

        $this->info(($seco ? 'Se avisaría' : 'Avisadas').': '.$pendientes->count().' tareas.');

        return self::SUCCESS;
    }
}
