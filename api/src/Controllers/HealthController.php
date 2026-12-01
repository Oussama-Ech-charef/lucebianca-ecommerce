<?php

namespace App\Controllers;

use App\Core\Env;
use App\Core\Database;
use App\Core\Request;

/**
 * HealthController — smoke test proving router + config work.
 */
final class HealthController extends Controller
{
    /**
     * GET /api/health — returns service status and the active environment.
     */
    public function show(Request $request): never
    {
        $this->json([
            'status'  => 'ok',
            'service' => 'lucebianca-api',
            'env'     => Env::get('APP_ENV', 'local'),
            'time'    => date('c'),
        ]);
    }

    /**
     * GET /api/ready — confirms the API can reach required persistence.
     *
     * This is intentionally separate from liveness: optional email and payment
     * providers do not prevent the service from accepting readiness traffic.
     */
    public function ready(Request $request): never
    {
        try {
            $statement = Database::get()->query('SELECT 1');
            $ready = $statement !== false && (int) $statement->fetchColumn() === 1;
        } catch (\Throwable) {
            $ready = false;
        }

        if (!$ready) {
            $this->json([
                'status' => 'unavailable',
                'service' => 'lucebianca-api',
            ], 503);
        }

        $this->json([
            'status' => 'ready',
            'service' => 'lucebianca-api',
        ]);
    }
}
