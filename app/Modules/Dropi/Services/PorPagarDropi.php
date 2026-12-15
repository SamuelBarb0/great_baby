<?php

namespace App\Modules\Dropi\Services;

use App\Models\Contacto;
use App\Modules\Compras\Services\CuentasPorPagar;
use App\Modules\Contabilidad\Enums\LineaNegocio;
use App\Modules\Contabilidad\Support\FiltroEjes;
use App\Modules\Gerencia\Models\GastoOperativo;
use Illuminate\Support\Collection;

/**
 * Todo lo que debe Dropi, documento por documento: las facturas de compra y los
 * gastos aprobados sin pagar (audios del 15-dic-2026: «le debo tanto de facturas
 * como de gastos»). Cada uno con su tercero y sus días de vencido.
 */
class PorPagarDropi
{
    /** Las edades de la cartera, por días de vencido. */
    public const EDADES = ['Por vencer', '1 a 30 días', '31 a 60 días', '61 a 90 días', 'Más de 90 días'];

    public function __construct(private readonly CuentasPorPagar $compras) {}

    /**
     * @return Collection<int, array{clave:string, tercero:string, documento:string, tipo:string, numero:string, factura:string,
     *     concepto:string, vendio:string, cuenta:string, fecha:string, vence:string, dias:int, edad:string, valor:float, abonado:float, saldo:float}>
     */
    public function documentos(?string $clave = null, ?string $desde = null, ?string $hasta = null): Collection
    {
        return $this->facturas()->concat($this->gastos())
            ->filter(fn (array $d) => (blank($clave) || $d['clave'] === $clave)
                && (blank($desde) || $d['fecha'] >= $desde) && (blank($hasta) || $d['fecha'] <= $hasta))
            ->map(fn (array $d) => $d + ['edad' => self::edad($d['dias'])])
            ->sortBy([['tercero', 'asc'], ['clave', 'asc'], ['vence', 'asc'], ['numero', 'asc']])->values();
    }

    /** A quiénes se les debe algo: clave => «Nombre · documento». */
    public function terceros(): array
    {
        return $this->documentos()->unique('clave')
            ->mapWithKeys(fn (array $d) => [$d['clave'] => trim($d['tercero'].' · '.$d['documento'], ' ·')])->all();
    }

    public static function edad(int $dias): string
    {
        return self::EDADES[match (true) {
            $dias <= 0 => 0, $dias <= 30 => 1, $dias <= 60 => 2, $dias <= 90 => 3, default => 4,
        }];
    }

    private function facturas(): Collection
    {
        // También las recibidas sin número de factura: la deuda ya está en el libro.
        $filas = $this->compras->pendientes(FiltroEjes::de(LineaNegocio::Dropi->value, null), conSinFactura: true);
        $fichas = Contacto::withTrashed()->findMany($filas->pluck('proveedor_id')->filter()->unique())->keyBy('id');

        return $filas->map(fn (array $f) => [
            ...$this->tercero($fichas->get($f['proveedor_id']), $f['proveedor']),
            'tipo' => 'Factura de compra', 'numero' => $f['numero'], 'factura' => (string) ($f['factura'] ?: 'Falta la factura'),
            'concepto' => 'Compra de mercancía', 'vendio' => $f['proveedor'], 'cuenta' => '',
            'fecha' => (string) $f['fecha'], 'vence' => $f['vencimiento'], 'dias' => $f['dias_mora'],
            'valor' => $f['valor'], 'abonado' => $f['abonado'], 'saldo' => $f['saldo'],
        ]);
    }

    private function gastos(): Collection
    {
        $hoy = now('America/Bogota')->startOfDay();

        return FiltroEjes::de(LineaNegocio::Dropi->value, null)
            ->aplicar(GastoOperativo::query()->where('estado', 'aprobado'))
            ->with(['terceroProveedor', 'terceroAcreedor'])->get()
            ->toBase()->map(function (GastoOperativo $g) use ($hoy) {
                $fecha = $g->fecha->toDateString();

                return [
                    ...$this->tercero($g->tercero(), (string) ($g->acreedor ?: $g->proveedor)),
                    'tipo' => 'Gasto', 'numero' => $g->numero, 'factura' => (string) $g->factura_ref,
                    'concepto' => (string) $g->descripcion, 'vendio' => (string) $g->proveedor, 'cuenta' => (string) $g->cuenta_puc,
                    // Un gasto no tiene plazo: vence el mismo día, como una compra de contado.
                    'fecha' => $fecha, 'vence' => $fecha,
                    'dias' => (int) \Illuminate\Support\Carbon::parse($fecha, 'America/Bogota')->startOfDay()->diffInDays($hoy, false),
                    'valor' => (float) $g->monto, 'abonado' => 0.0, 'saldo' => (float) $g->monto,
                ];
            });
    }

    /** Por ficha y no por nombre: dos terceros se pueden llamar igual. */
    private function tercero(?Contacto $ficha, string $nombre): array
    {
        $nombre = trim($nombre) !== '' ? trim($nombre) : 'Sin tercero';

        return $ficha
            ? ['clave' => "f{$ficha->id}", 'tercero' => $ficha->nombreDisplay(), 'documento' => (string) $ficha->numero_documento]
            : ['clave' => 'n'.mb_strtolower($nombre), 'tercero' => $nombre, 'documento' => ''];
    }
}
