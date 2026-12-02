<?php
declare(strict_types=1);

use Guard\App;
use Guard\Core\Request;
use Guard\Http\Kernel;

define('GUARD_ROOT', dirname(__DIR__));
require GUARD_ROOT . '/src/bootstrap.php';

$configFile = getenv('GUARD_CONFIG') ?: GUARD_ROOT . '/config/config.php';
if (!is_file($configFile)) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo "MADIX Guard is not installed yet.\n";
    exit;
}

$app = App::fromConfigFile($configFile);
$request = Request::fromGlobals((bool) $app->config->get('trust_proxy', false));
$response = (new Kernel($app))->handle($request);
$response->send();

if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
} else {
    @ob_flush();
    @flush();
}
ignore_user_abort(true);
$app->runDeferred();
