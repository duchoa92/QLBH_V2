<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\SettingController;
use Illuminate\Http\JsonResponse;

class VietQrAppsController extends Controller
{
    public function __construct(private readonly SettingController $settings)
    {
    }

    public function __invoke(string $platform): JsonResponse
    {
        return response()->json($this->settings->vietQrApps($platform));
    }
}
