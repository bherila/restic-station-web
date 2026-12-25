<?php

namespace App\Http\Controllers;

use App\Alerts\Watch;
use Illuminate\Http\JsonResponse;

/** Whether alerts go out, for a service elsewhere that says so when they don't. It says no more than that. */
final class HealthController
{
    public function __invoke(Watch $watch): JsonResponse
    {
        return $watch->isFine() ? response()->json(['status' => 'ok']) : response()->json(['status' => 'failing'], 503);
    }
}
