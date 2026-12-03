<?php

namespace App\Modules\Marketing\Services;

use App\Modules\Cartera\Models\NotaCredito;
use App\Modules\Contabilidad\Enums\LineaNegocio;
use App\Modules\Contabilidad\Support\EstadosFinancieros;
use App\Modules\Contabilidad\Support\FiltroEjes;
use App\Modules\Dropi\Enums\EstadoPedidoDropi;
use App\Modules\Dropi\Models\DropiPedido;
use App\Modules\Marketing\Models\InformeCampana;
use App\Modules\Marketing\Models\InformeMarketing;
use App\Modules\Marketing\Models\InformePublicacion;
use Illuminate\Support\Facades\DB;

/**
 * Las cuentas y los textos del informe mensual de Marketing («Requerimientos
 * Marketing V5», 6.5 a 6.8).
 *
 * Reglas que no se negocian:
 *  - Mayoristas y E-commerce / Dropi van siempre separados.
 *  - No se suman resultados de distinta naturaleza (conversaciones con compras).
 *  - El costo por resultado se calcula sólo si hay inversión y resultados.
 *  - La variación contra el mes anterior, sólo si los dos meses tienen el dato.
 *  - Lo que falta se dice «no suministrado» y no se calcula lo que depende de él.
 *  - Nunca se afirma que las ventas las generó Meta Ads.
 *
 * Los textos salen de plantillas fijas con las cifras ya calculadas: no hay
 * IA ni frases que inventen causas.
 */
class InformeMensual
{
    public const NO = 'no suministrado';

    /** Las secciones del PDF que llevan texto editable, en su orden. */
    public const SECCIONES_TEXTO = [
        'publicaciones' => 'Publicaciones',
        'carrusel' => 'Carrusel',
        'reels' => 'Reels',
        'visualizaciones' => 'Visualizaciones',
        'interacciones' => 'Interacciones',
        'seguidores' => 'Seguidores',
        'inversion' => 'Inversión Meta Ads',
        'campana_mayoristas' => 'Campaña Mayoristas',
        'campana_dropi' => 'Campaña Dropi',
        'resultados_mayoristas' => 'Resultados Mayoristas',
        'resultados_dropi' => 'Resultados E-commerce / Dropi',
        'cierre' => 'Cierre',
    ];

    // ─────────────────────── cifras del ERP ───────────────────────

    /**
     * Lo que el ERP sabe del mes, sólo de lectura. Las ventas son los ingresos
     * de contabilidad por línea (lo mismo que dicen los informes por empresa).
     */
    public function cifrasErp(string $periodo): array
    {
        $inicio = \Carbon\CarbonImmutable::createFromFormat('Y-m-d', $periodo.'-01', 'America/Bogota')->startOfDay();
        $fin = $inicio->endOfMonth();

        $linea = function (LineaNegocio $l) use ($inicio, $fin) {
            $ejes = FiltroEjes::de($l->value, 'todas');
            $saldos = EstadosFinancieros::saldosPorCuenta($inicio->toDateString(), $fin->toDateString(), false, $ejes, sinCierres: true);

            return [
                'ventas' => round(EstadosFinancieros::agruparClase($saldos, '4', 'credito')['total'], 2),
                'devoluciones' => round((float) $ejes->aplicarPor(NotaCredito::query(), 'factura')
                    ->whereBetween('created_at', [$inicio, $fin])->sum('valor'), 2),
            ];
        };
        $mayoristas = $linea(LineaNegocio::GreatBaby);
        $dropi = $linea(LineaNegocio::Dropi);

        $cancelados = [EstadoPedidoDropi::CanceladoDropi->value, EstadoPedidoDropi::CanceladoGb->value];

        return [
            'mayoristas' => ['ventas' => $mayoristas['ventas']],
            'dropi' => [
                'ventas' => $dropi['ventas'],
                'devoluciones' => $dropi['devoluciones'],
                'pedidos' => DropiPedido::query()->whereNotIn('estado', $cancelados)
                    ->whereBetween(DB::raw('COALESCE(dropi_creado_at, created_at)'), [$inicio, $fin])->count(),
                'devueltos' => DropiPedido::query()->whereBetween('devuelto_at', [$inicio, $fin])->count(),
            ],
            'traido_en' => now()->format('Y-m-d H:i'),
        ];
    }

    /** Guarda en el informe la foto de lo que dice el ERP hoy. */
    public function traerDelErp(InformeMarketing $i): void
    {
        $r = $i->resultados ?? [];
        $r['erp'] = $this->cifrasErp($i->periodo);
        $i->update(['resultados' => $r]);
    }

    // ─────────────────────── cálculos ───────────────────────

    public function calcular(InformeMarketing $i): array
    {
        $i->loadMissing(['publicaciones', 'campanas']);
        $anterior = InformeMarketing::with('campanas')->where('periodo', InformeMarketing::periodoAnterior($i->periodo))->first();

        $redes = $this->redes($i);
        $redesAntes = $anterior ? $this->redes($anterior) : null;
        $pautas = $this->pautas($i);
        $pautasAntes = $anterior ? $this->pautas($anterior) : null;
        $resultados = $this->resultados($i, $pautas);
        $resultadosAntes = $anterior ? $this->resultados($anterior, $pautasAntes) : null;

        // Variaciones: sólo entre datos que existen en los dos meses.
        $var = [];
        foreach (InformeMarketing::PLATAFORMAS as $p => $_) {
            foreach (['visualizaciones_total', 'interacciones', 'seguidores_nuevos', 'alcance'] as $m) {
                $var['redes'][$p][$m] = $this->variacion($redes['plataformas'][$p][$m] ?? null, $redesAntes['plataformas'][$p][$m] ?? null);
            }
        }
        $var['inversion_total'] = $this->variacion($pautas['inversion_total'], $pautasAntes['inversion_total'] ?? null);
        $var['ventas_mayoristas'] = $this->variacion($resultados['mayoristas']['ventas']['valor'], $resultadosAntes['mayoristas']['ventas']['valor'] ?? null);
        $var['ventas_dropi'] = $this->variacion($resultados['dropi']['ventas']['valor'], $resultadosAntes['dropi']['ventas']['valor'] ?? null);

        $pub = $i->publicaciones;

        return [
            'periodo' => $i->periodoLabel(),
            'periodo_anterior' => $anterior?->periodoLabel(),
            'publicaciones' => [
                'total' => $pub->count(),
                'por_tipo' => collect(InformePublicacion::TIPOS)->map(fn ($l, $k) => $pub->where('tipo', $k)->count())->all(),
                'carruseles' => $this->destacadas($pub, 'carrusel'),
                'reels' => $this->destacadas($pub, 'reel'),
            ],
            'redes' => $redes,
            'pautas' => $pautas,
            'resultados' => $resultados,
            'variaciones' => $var,
        ];
    }

    private function redes(InformeMarketing $i): array
    {
        $m = $i->metricas ?? [];
        $plataformas = [];
        foreach (InformeMarketing::PLATAFORMAS as $p => $_) {
            $d = $m[$p] ?? [];
            $org = $this->num($d['visualizaciones_organicas'] ?? null);
            $pag = $this->num($d['visualizaciones_pagadas'] ?? null);
            $tot = $this->num($d['visualizaciones_total'] ?? null);
            // El total se deduce sólo si están las dos partes.
            if ($tot === null && $org !== null && $pag !== null) {
                $tot = $org + $pag;
            }
            $plataformas[$p] = [
                'visualizaciones_organicas' => $org,
                'visualizaciones_pagadas' => $pag,
                'visualizaciones_total' => $tot,
                'interacciones' => $this->num($d['interacciones'] ?? null),
                'seguidores_nuevos' => $this->num($d['seguidores_nuevos'] ?? null),
                'seguidores_variacion' => $this->num($d['seguidores_variacion'] ?? null, true),
                'alcance' => $this->num($d['alcance'] ?? null),
            ];
        }
        $inter = array_column($plataformas, 'interacciones');

        return [
            'plataformas' => $plataformas,
            // El total de interacciones: el que se digitó o, si están las dos
            // plataformas, su suma. Con una sola no se inventa el total.
            'interacciones_total' => $this->num($m['interacciones_total'] ?? null)
                ?? (in_array(null, $inter, true) ? null : array_sum($inter)),
        ];
    }

    private function pautas(InformeMarketing $i): array
    {
        $filas = $i->campanas->map(function (InformeCampana $c) {
            $calculado = $c->costo_resultado === null && $c->inversion !== null && $c->resultados;
            $costo = $c->costo_resultado ?? ($calculado ? round($c->inversion / $c->resultados, 2) : null);

            return [
                'id' => $c->id,
                'nombre' => $c->nombre,
                'unidad' => $c->unidad,
                'unidad_label' => InformeCampana::UNIDADES[$c->unidad] ?? $c->unidad,
                'resultado_label' => $c->resultadoLabel(),
                'resultados' => $c->resultados,
                'inversion' => $c->inversion,
                'costo_resultado' => $costo,
                'costo_calculado' => $calculado,
                'impresiones' => $c->impresiones,
                'alcance' => $c->alcance,
                'ctr' => $c->ctr,
                'ctr_label' => $c->ctr_tipo === 'ctr_unico' ? 'CTR único' : 'CTR',
                'creativo' => $c->creativo,
                'creativo_enlace' => $c->creativo_enlace,
                'destacada' => $c->destacada,
            ];
        })->values();

        $porUnidad = [];
        foreach (InformeCampana::UNIDADES as $u => $label) {
            $de = $filas->where('unidad', $u);
            $conInversion = $de->whereNotNull('inversion');
            // Cada tipo de resultado por su lado: nunca conversaciones + compras.
            $porTipo = $de->whereNotNull('resultados')->groupBy('resultado_label')
                ->map(fn ($g) => (int) $g->sum('resultados'))->all();
            $principal = $de->firstWhere('destacada', true) ?? $de->sortByDesc(fn ($c) => $c['inversion'] ?? -1)->first();
            $porUnidad[$u] = [
                'label' => $label,
                'campanas' => $de->count(),
                'inversion' => $conInversion->isEmpty() ? null : round($conInversion->sum('inversion'), 2),
                'resultados_por_tipo' => $porTipo,
                'principal' => $principal,
            ];
        }
        $inversiones = array_filter(array_column($porUnidad, 'inversion'), fn ($v) => $v !== null);

        return [
            'campanas' => $filas->all(),
            'por_unidad' => $porUnidad,
            'inversion_total' => $inversiones ? round(array_sum($inversiones), 2) : null,
            // Sin inversión en alguna campaña el total queda parcial, y se dice.
            'inversion_incompleta' => $filas->contains(fn ($c) => $c['inversion'] === null),
        ];
    }

    /** Cada cifra comercial con su origen: la corregida por Marketing o la del ERP. */
    private function resultados(InformeMarketing $i, array $pautas): array
    {
        $r = $i->resultados ?? [];
        $erp = $r['erp'] ?? [];
        $valor = function (string $u, string $campo) use ($r, $erp) {
            $manual = $this->num($r[$u][$campo] ?? null);
            if ($manual !== null) {
                return ['valor' => $manual, 'origen' => 'corregido'];
            }
            $delErp = $this->num($erp[$u][$campo] ?? null);

            return ['valor' => $delErp, 'origen' => $delErp === null ? null : 'erp'];
        };

        return [
            'mayoristas' => [
                'inversion' => $pautas['por_unidad']['mayoristas']['inversion'],
                'ventas' => $valor('mayoristas', 'ventas'),
                'ventas_descuentos' => ['valor' => $this->num($r['mayoristas']['ventas_descuentos'] ?? null), 'origen' => 'corregido'],
                'observaciones' => trim((string) ($r['mayoristas']['observaciones'] ?? '')),
            ],
            'dropi' => [
                'inversion' => $pautas['por_unidad']['ecommerce']['inversion'],
                'ventas' => $valor('dropi', 'ventas'),
                'devoluciones' => $valor('dropi', 'devoluciones'),
                'pedidos' => $valor('dropi', 'pedidos'),
                'devueltos' => $valor('dropi', 'devueltos'),
                'destacados' => trim((string) ($r['dropi']['destacados'] ?? '')),
                'observaciones' => trim((string) ($r['dropi']['observaciones'] ?? '')),
            ],
            'erp_traido_en' => $erp['traido_en'] ?? null,
        ];
    }

    // ─────────────────────── textos ───────────────────────

    /** El texto final de cada sección: lo que editó Marketing o lo que propone el sistema. */
    public function textos(InformeMarketing $i, ?array $c = null): array
    {
        $propuestos = $this->propuestos($i, $c ?? $this->calcular($i));
        $editados = $i->textos ?? [];

        return collect(self::SECCIONES_TEXTO)->mapWithKeys(fn ($l, $k) => [$k => [
            'titulo' => $l,
            'texto' => array_key_exists($k, $editados) && trim((string) $editados[$k]) !== '' ? $editados[$k] : $propuestos[$k],
            'propuesto' => $propuestos[$k],
            'editado' => array_key_exists($k, $editados) && trim((string) $editados[$k]) !== '' && $editados[$k] !== $propuestos[$k],
        ]])->all();
    }

    public function propuestos(InformeMarketing $i, array $c): array
    {
        $mes = mb_strtolower($c['periodo']);
        $p = $c['publicaciones'];
        $t = [];

        // Publicaciones
        if ($p['total'] === 0) {
            $t['publicaciones'] = "No se registraron publicaciones para {$mes}.";
        } else {
            $partes = collect(InformePublicacion::TIPOS)->map(fn ($l, $k) => $p['por_tipo'][$k] ? $this->contar($p['por_tipo'][$k], mb_strtolower($l)) : null)->filter()->values()->all();
            $t['publicaciones'] = "En {$mes} se publicaron {$this->contar($p['total'], 'contenido')}: ".$this->enumerar($partes).'.';
        }

        // Carrusel y reels destacados
        foreach (['carrusel' => ['carruseles', 'carrusel destacado'], 'reels' => ['reels', 'reel destacado']] as $k => [$lista, $nombre]) {
            $items = $p[$lista];
            $t[$k] = $items
                ? collect($items)->map(fn ($x) => ucfirst($nombre).' del '.$x['fecha'].($x['descripcion'] ? ": {$x['descripcion']}" : '').'.')->implode("\n")
                : 'No se registró un '.$nombre.' en este periodo.';
        }

        // Visualizaciones
        $lineas = [];
        foreach (InformeMarketing::PLATAFORMAS as $pl => $label) {
            $d = $c['redes']['plataformas'][$pl];
            if ($d['visualizaciones_total'] === null && $d['visualizaciones_organicas'] === null && $d['visualizaciones_pagadas'] === null) {
                $lineas[] = "{$label}: visualizaciones ".self::NO.'.';
                continue;
            }
            $linea = "{$label}: ".($d['visualizaciones_total'] !== null ? $this->n($d['visualizaciones_total']).' visualizaciones' : 'total de visualizaciones '.self::NO);
            $desglose = [];
            if ($d['visualizaciones_organicas'] !== null) {
                $desglose[] = $this->n($d['visualizaciones_organicas']).' orgánicas';
            }
            if ($d['visualizaciones_pagadas'] !== null) {
                $desglose[] = $this->n($d['visualizaciones_pagadas']).' pagadas';
            }
            $linea .= $desglose ? ' ('.implode(' y ', $desglose).')' : '';
            $linea .= $this->textoVariacion($c['variaciones']['redes'][$pl]['visualizaciones_total'] ?? null, $c['periodo_anterior']);
            $lineas[] = $linea.'.';
        }
        $t['visualizaciones'] = implode("\n", $lineas);

        // Interacciones
        $tot = $c['redes']['interacciones_total'];
        $desglose = collect(InformeMarketing::PLATAFORMAS)->map(fn ($l, $pl) => $c['redes']['plataformas'][$pl]['interacciones'] !== null
            ? "{$l}: ".$this->n($c['redes']['plataformas'][$pl]['interacciones']) : null)->filter()->values()->all();
        $t['interacciones'] = $tot === null && ! $desglose
            ? 'Interacciones: '.self::NO.'.'
            : ($tot !== null ? 'Se registraron '.$this->n($tot).' interacciones en total' : 'Total de interacciones '.self::NO)
                .($desglose ? ' ('.implode('; ', $desglose).')' : '').'.';

        // Seguidores
        $lineas = [];
        foreach (InformeMarketing::PLATAFORMAS as $pl => $label) {
            $d = $c['redes']['plataformas'][$pl];
            $nuevos = $d['seguidores_nuevos'] !== null ? $this->n($d['seguidores_nuevos']).' seguidores nuevos' : 'seguidores nuevos '.self::NO;
            $neta = $d['seguidores_variacion'] !== null ? 'variación neta de '.$this->signo($d['seguidores_variacion']) : 'variación neta '.self::NO;
            $lineas[] = "{$label}: {$nuevos}; {$neta}.";
        }
        $t['seguidores'] = implode("\n", $lineas);

        // Inversión Meta Ads
        $pa = $c['pautas'];
        if (! $pa['campanas']) {
            $t['inversion'] = 'No se registraron campañas de Meta Ads para este periodo.';
        } else {
            $porUnidad = collect($pa['por_unidad'])->map(fn ($u) => $u['campanas']
                ? ($u['inversion'] !== null ? $this->pesos($u['inversion']) : 'inversión '.self::NO).' en '.$u['label'] : null)->filter()->values()->all();
            $t['inversion'] = ($pa['inversion_total'] !== null
                    ? 'La inversión en Meta Ads fue de '.$this->pesos($pa['inversion_total']).($pa['inversion_incompleta'] ? ' (falta la inversión de alguna campaña)' : '')
                    : 'La inversión en Meta Ads no fue suministrada')
                .': '.$this->enumerar($porUnidad).'.'
                .$this->textoVariacion($c['variaciones']['inversion_total'], $c['periodo_anterior'], ' La inversión')
                .' Se registraron '.$this->contar(count($pa['campanas']), 'campaña').'.';
        }

        // Campaña principal de cada unidad
        foreach (['campana_mayoristas' => 'mayoristas', 'campana_dropi' => 'ecommerce'] as $k => $u) {
            $x = $pa['por_unidad'][$u]['principal'];
            if (! $x) {
                $t[$k] = 'No se registraron campañas de '.InformeCampana::UNIDADES[$u].' en este periodo.';
                continue;
            }
            $partes = [];
            $partes[] = $x['resultados'] !== null ? $this->n($x['resultados']).' '.mb_strtolower($x['resultado_label']) : mb_strtolower($x['resultado_label']).': '.self::NO;
            $partes[] = $x['inversion'] !== null ? 'inversión de '.$this->pesos($x['inversion']) : 'inversión '.self::NO;
            if ($x['costo_resultado'] !== null) {
                $partes[] = 'costo por resultado de '.$this->pesos($x['costo_resultado']).($x['costo_calculado'] ? ' (calculado con la inversión y los resultados)' : '');
            }
            if ($x['alcance'] !== null) {
                $partes[] = 'alcance de '.$this->n($x['alcance']);
            }
            if ($x['ctr'] !== null) {
                $partes[] = "{$x['ctr_label']} de ".number_format($x['ctr'], 2, ',', '.').' %';
            }
            $t[$k] = "«{$x['nombre']}»: ".$this->enumerar($partes).'.';
        }

        // Resultados comerciales: las cifras juntas, sin atribuirle las ventas a Meta.
        $atribucion = ' No hay información de atribución para afirmar qué parte de las ventas viene de las campañas.';
        $m = $c['resultados']['mayoristas'];
        $t['resultados_mayoristas'] = 'Inversión en campañas de Mayoristas: '.($m['inversion'] !== null ? $this->pesos($m['inversion']) : self::NO).'. '
            .'Ventas registradas: '.($m['ventas']['valor'] !== null ? $this->pesos($m['ventas']['valor']) : self::NO).'.'
            .($m['ventas_descuentos']['valor'] !== null ? ' Ventas con descuentos: '.$this->pesos($m['ventas_descuentos']['valor']).'.' : '')
            .$this->textoVariacion($c['variaciones']['ventas_mayoristas'], $c['periodo_anterior'], ' Las ventas')
            .($m['inversion'] !== null && $m['ventas']['valor'] !== null ? $atribucion : '')
            .($m['observaciones'] !== '' ? "\n".$m['observaciones'] : '');
        $d = $c['resultados']['dropi'];
        $t['resultados_dropi'] = 'Inversión en campañas de E-commerce / Dropi: '.($d['inversion'] !== null ? $this->pesos($d['inversion']) : self::NO).'. '
            .'Ventas registradas: '.($d['ventas']['valor'] !== null ? $this->pesos($d['ventas']['valor']) : self::NO).'. '
            .'Devoluciones: '.($d['devoluciones']['valor'] !== null ? $this->pesos($d['devoluciones']['valor']) : self::NO).'. '
            .'Pedidos: '.($d['pedidos']['valor'] !== null ? $this->n($d['pedidos']['valor']) : self::NO).'.'
            .$this->textoVariacion($c['variaciones']['ventas_dropi'], $c['periodo_anterior'], ' Las ventas')
            .($d['inversion'] !== null && $d['ventas']['valor'] !== null ? $atribucion : '')
            .($d['destacados'] !== '' ? "\nProductos destacados: ".$d['destacados'] : '')
            .($d['observaciones'] !== '' ? "\n".$d['observaciones'] : '');

        $t['cierre'] = '¡Gracias!';

        return $t;
    }

    // ─────────────────────── utilidades ───────────────────────

    /** % de cambio, sólo si los dos meses tienen el dato y el anterior no es cero. */
    public function variacion(?float $ahora, ?float $antes): ?float
    {
        return $ahora === null || $antes === null || $antes == 0.0 ? null : round(($ahora - $antes) / abs($antes) * 100, 1);
    }

    private function textoVariacion(?float $v, ?string $anterior, string $sujeto = ''): string
    {
        if ($v === null || ! $anterior) {
            return '';
        }
        $txt = ($v > 0 ? 'aumentó ' : ($v < 0 ? 'disminuyó ' : 'se mantuvo igual')).($v != 0 ? number_format(abs($v), 1, ',', '.').' %' : '')
            .' frente a '.mb_strtolower($anterior);

        return $sujeto === '' ? " ({$txt})" : "{$sujeto} {$txt}.";
    }

    private function destacadas($pub, string $tipo): array
    {
        $de = $pub->where('tipo', $tipo);
        $elegidas = $de->where('destacada', true);

        return ($elegidas->isNotEmpty() ? $elegidas : $de->take(3))->map(fn (InformePublicacion $x) => [
            'id' => $x->id, 'fecha' => $x->fecha->format('Y-m-d'), 'descripcion' => $x->descripcion, 'imagen' => $x->imagen,
        ])->values()->all();
    }

    private function num(mixed $v, bool $conSigno = false): ?float
    {
        if ($v === null || $v === '' || ! is_numeric($v)) {
            return null;
        }
        $v = (float) $v;

        return $conSigno || $v >= 0 ? $v : null;
    }

    public function n(float|int $v): string
    {
        return number_format($v, fmod((float) $v, 1.0) == 0.0 ? 0 : 2, ',', '.');
    }

    public function pesos(float $v): string
    {
        return '$ '.number_format($v, 0, ',', '.');
    }

    private function signo(float $v): string
    {
        return ($v > 0 ? '+' : '').$this->n($v);
    }

    private function contar(int $n, string $palabra): string
    {
        $plural = match (true) {
            $n === 1 => $palabra,
            $palabra === 'reel' => 'reels',
            str_ends_with($palabra, 'ón') => mb_substr($palabra, 0, -2).'ones',
            str_ends_with($palabra, 'l') => $palabra.'es',
            default => $palabra.'s',
        };

        return "{$n} {$plural}";
    }

    private function enumerar(array $partes): string
    {
        if (count($partes) <= 1) {
            return implode('', $partes);
        }
        $ultimo = array_pop($partes);

        return implode(', ', $partes).' y '.$ultimo;
    }
}
