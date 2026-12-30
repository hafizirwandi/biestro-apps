<?php

namespace App\Exceptions;

use Exception;

/** Transaksi ditolak karena shift kasir tidak cocok; pesannya ditampilkan ke kasir. */
class PosShiftException extends Exception
{
}
