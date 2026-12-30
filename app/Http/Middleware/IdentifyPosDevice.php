<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

/** Memberi tiap browser kasir ID tetap, supaya satu shift hanya dipakai di satu komputer. */
class IdentifyPosDevice
{
    public const COOKIE = 'pos_device';

    public function handle(Request $request, Closure $next)
    {
        $device = $request->cookie(self::COOKIE);

        if (!is_string($device) || $device === '') {
            $device = (string) Str::uuid();
            Cookie::queue(Cookie::make(self::COOKIE, $device, 60 * 24 * 365));
        }

        $request->attributes->set(self::COOKIE, $device);

        return $next($request);
    }
}
