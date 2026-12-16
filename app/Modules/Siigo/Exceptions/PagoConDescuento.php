<?php

namespace App\Modules\Siigo\Exceptions;

use RuntimeException;

/**
 * El pago cierra la factura con un descuento sobre la parte declarada. El
 * recibo que arma el ERP sólo lleva la plata recibida: mandado así diría que
 * entró al banco más de lo que entró. Se registra como omitido y el recibo se
 * hace en SIIGO con su línea de descuento.
 */
class PagoConDescuento extends RuntimeException
{
}
