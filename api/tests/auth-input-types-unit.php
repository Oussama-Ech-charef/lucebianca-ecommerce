<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../src/autoload.php';

if ($argc > 1) {
    [$script, $controllerName, $method, $field, $encoded] = $argv;
    $value = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
    $classes = ['customer' => App\Controllers\AuthController::class, 'admin' => App\Controllers\Admin\AuthController::class,
        'coupon' => App\Controllers\CouponController::class, 'newsletter' => App\Controllers\NewsletterController::class,
        'colors' => App\Controllers\Admin\ColorsController::class, 'payment' => App\Controllers\PaymentController::class,
        'products' => App\Controllers\ProductController::class, 'orders' => App\Controllers\Admin\OrdersController::class];
    $class = $classes[$controllerName];
    // Invalid values are rejected before the service is touched: no database or provider.
    $controller = (new ReflectionClass($class))->newInstanceWithoutConstructor();
    $isQuery = $method === 'verifyEmail' || ($controllerName === 'newsletter' && $method === 'verify') || in_array($controllerName, ['products', 'orders'], true);
    $query = $isQuery ? [$field => $value] : [];
    $body = $isQuery ? [] : [$field => $value];
    $request = new App\Core\Request('POST', '/fixture', $query, $body, []);
    set_error_handler(static function (int $severity, string $message): never { throw new ErrorException($message, 0, $severity); });
    register_shutdown_function(static function (): void { fwrite(STDERR, 'STATUS=' . http_response_code()); });
    $controller->$method($request);
    throw new RuntimeException('Invalid input passed validation.');
}

$cases = [
    ['customer', 'login', 'email'], ['customer', 'login', 'password'],
    ['admin', 'login', 'email'], ['admin', 'login', 'password'],
    ['customer', 'refresh', 'refresh_token'], ['customer', 'logout', 'refresh_token'],
    ['customer', 'verifyEmail', 'token'], ['customer', 'resendVerification', 'email'],
    ['customer', 'forgotPassword', 'email'], ['customer', 'resetPassword', 'token'],
    ['customer', 'resetPassword', 'password'],
    ['coupon', 'validate', 'code'], ['newsletter', 'verify', 'email'], ['newsletter', 'verify', 'token'],
    ['newsletter', 'unsubscribe', 'email'], ['newsletter', 'unsubscribe', 'token'],
    ['colors', 'store', 'name'], ['payment', 'initiate', 'email'],
    ['products', 'index', 'search'], ['products', 'index', 'category'], ['products', 'index', 'size'], ['products', 'index', 'color'],
    ['orders', 'index', 'status'],
];
$count = 0;
foreach ($cases as [$controller, $method, $field]) {
    foreach ([[], ['nested' => 1], true, 123] as $value) {
        $process = proc_open([PHP_BINARY, __FILE__, $controller, $method, $field, json_encode($value, JSON_THROW_ON_ERROR)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) throw new RuntimeException('Could not start test process.');
        $output = stream_get_contents($pipes[1]); fclose($pipes[1]);
        $diagnostic = stream_get_contents($pipes[2]); fclose($pipes[2]);
        $exit = proc_close($process);
        $body = json_decode($output, true);
        if ($exit !== 0 || $diagnostic !== 'STATUS=422' || !isset($body['errors'][$field])) {
            throw new RuntimeException("Invalid input not rejected: {$controller} {$method} {$field}");
        }
        $count++;
    }
}
echo "Controllers rejected {$count} malformed input cases with 422.\n";
