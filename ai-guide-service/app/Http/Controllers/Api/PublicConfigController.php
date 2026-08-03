<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AiGuide\RuntimeConfigService;

class PublicConfigController extends Controller
{
    public function show(RuntimeConfigService $runtime)
    {
        return response()->json($runtime->publicPayload());
    }
}

