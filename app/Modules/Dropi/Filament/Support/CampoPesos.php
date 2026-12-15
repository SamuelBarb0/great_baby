<?php

namespace App\Modules\Dropi\Filament\Support;

use Closure;
use Filament\Forms\Components\TextInput;
use Filament\Support\RawJs;

/**
 * Un valor en pesos que se escribe con puntos de miles («120.000») y centavos
 * con coma (15-dic-2026: un gasto de 12.000 quedó por 120.000).
 *
 * Sin `numeric()` ni `stripCharacters('.')`: el punto de «1234.5» también se
 * quitaría y el valor quedaría diez veces más grande.
 */
final class CampoPesos
{
    public static function make(string $campo): TextInput
    {
        return TextInput::make($campo)->prefix('$')->inputMode('decimal')->placeholder('0')
            ->mask(RawJs::make("\$money(\$input, ',', '.', 2)"))
            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail) {
                $pesos = self::aNumero($value);
                if ($pesos === null) {
                    $fail('Escriba el valor así: 120.000');
                } elseif ($pesos < 0.01) {
                    $fail('El valor tiene que ser mayor que cero.');
                }
            })
            ->dehydrateStateUsing(fn (mixed $state): ?float => self::aNumero($state));
    }

    /** «1.234.567,50» → 1234567.5. Lo que no está escrito en ese formato es null, no un número adivinado. */
    public static function aNumero(mixed $valor): ?float
    {
        if (is_int($valor) || is_float($valor)) {
            return (float) $valor;
        }
        $texto = trim((string) $valor);

        return preg_match('/^(\d{1,3}(\.\d{3})+|\d+)(,\d{1,2})?$/', $texto)
            ? (float) str_replace(['.', ','], ['', '.'], $texto)
            : null;
    }
}
