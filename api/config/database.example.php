<?php

/**
 * Database configuration — EXAMPLE.
 *
 * Illustrative configuration values only: App\Core\Database does not load
 * this file or api/config/database.php. Configure DB_HOST, DB_PORT, DB_NAME,
 * DB_USER and DB_PASS using process environment variables or api/.env (see
 * api/.env.example). Process environment variables take precedence over .env.
 *
 * Illustrative structure:
 *
 *   return [
 *       'host' => '127.0.0.1',
 *       'port' => 3306,
 *       'database' => 'lucebianca',
 *       'username' => 'lucebianca_app',
 *       'password' => '',
 *       'charset'  => 'utf8mb4',
 *   ];
 */

return [
    'host' => getenv('DB_HOST') ?: '127.0.0.1',
    'port' => getenv('DB_PORT') ?: '3306',
    'database' => getenv('DB_NAME') ?: 'lucebianca',
    'username' => getenv('DB_USER') ?: 'lucebianca_app',
    'password' => getenv('DB_PASS') ?: '',
    'charset'  => 'utf8mb4',
];
