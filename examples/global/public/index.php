<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Nomba\GlobalExample\Common\HttpException;
use Nomba\GlobalExample\Common\Logger;
use Nomba\GlobalExample\Common\Response;
use Nomba\GlobalExample\Common\RouteNotFoundException;
use Nomba\GlobalExample\Common\Router;
use Nomba\GlobalExample\Config\Env;
use Nomba\GlobalExample\Database\Connection;
use Nomba\GlobalExample\Modules\Collections\CollectionsController;
use Nomba\GlobalExample\Modules\Collections\CollectionsService;
use Nomba\GlobalExample\Modules\Payout\PayoutController;
use Nomba\GlobalExample\Modules\Payout\PayoutService;
use Nomba\GlobalExample\Modules\Webhooks\WebhooksController;
use Nomba\GlobalExample\Modules\Webhooks\WebhooksService;
use Nomba\GlobalExample\NombaClient;

$env = Env::load();
$db = Connection::make($env->databasePath);
$nomba = NombaClient::make($env);

$collectionsService = new CollectionsService($nomba, $db);
$collectionsController = new CollectionsController($collectionsService);

$payoutService = new PayoutService($nomba, $db, new Logger('PayoutService'));
$payoutController = new PayoutController($payoutService);

$webhooksService = new WebhooksService($db, $collectionsService, new Logger('WebhooksService'));
$webhooksController = new WebhooksController($webhooksService, $env->nombaWebhookSecret, new Logger('WebhooksService'));

$router = new Router();

$router->get('/v1/global-collections/providers', fn (array $params): array => $collectionsController->listProviders($params));
$router->post('/v1/global-collections/inflows', fn (array $params): array => $collectionsController->initiateInflow($params));
$router->get('/v1/global-collections/transactions/{transaction_id}', fn (array $params): array => $collectionsController->getInflowTransaction($params));

$router->get('/v1/global-payout/accounts', fn (array $params): array => $payoutController->listAccounts($params));
$router->get('/v1/global-payout/accounts/{account_id}', fn (array $params): array => $payoutController->getAccount($params));
$router->get('/v1/global-payout/sandbox/accounts', fn (array $params): array => $payoutController->listSandboxAccounts($params));
$router->get('/v1/global-payout/sandbox/accounts/{account_id}', fn (array $params): array => $payoutController->getSandboxAccount($params));
$router->get('/v1/global-payout/exchange-rates', fn (array $params): array => $payoutController->exchangeRates($params));
$router->post('/v1/global-payout/convert', fn (array $params): array => $payoutController->convert($params));
$router->get('/v1/global-payout/institution-providers', fn (array $params): array => $payoutController->institutionProviders($params));
$router->get('/v1/global-payout/payment-methods', fn (array $params): array => $payoutController->paymentMethods($params));
$router->post('/v1/global-payout/transfer', fn (array $params): array => $payoutController->authorizeTransfer($params));
$router->post('/v1/global-payout/exchange', fn (array $params): array => $payoutController->authorizeExchange($params));
$router->get('/v1/global-payout/transactions/{transaction_id}', fn (array $params): array => $payoutController->getPayoutTransaction($params));

$router->post('/v1/webhooks/nomba', fn (array $params): array => $webhooksController->handleNombaWebhook());
$router->post('/v1/webhooks/global-collections', fn (array $params): array => $webhooksController->handleCollectionCallback());

$router->get('/health', fn (array $params): array => ['status' => 'ok']);

$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

$start = microtime(true);
$exceptionLogger = new Logger('ExceptionHandler');

try {
    [$handler, $pathParams] = $router->match($method, $path);
    $data = $handler(array_merge($_GET, $pathParams));
    ['status' => $status, 'body' => $body] = Response::success($data);
} catch (HttpException $e) {
    ['status' => $status, 'body' => $body] = Response::error($e->statusCode, $e->getMessage());
} catch (RouteNotFoundException $e) {
    ['status' => $status, 'body' => $body] = Response::error(404, 'Not Found');
} catch (\Nomba\UnconfirmedOutcomeException $e) {
    // Should never reach here -- PayoutService::authorize() never enables pendingCodes -- but if it
    // ever does, the outcome is pending, not an error: surface it as a 200 with the pending data.
    ['status' => $status, 'body' => $body] = Response::success($e->data);
} catch (\Nomba\NombaException $e) {
    ['status' => $status, 'body' => $body] = Response::error($e->status, $e->description);
} catch (\Throwable $e) {
    $exceptionLogger->error($e->getMessage());
    ['status' => $status, 'body' => $body] = Response::error(500, 'Internal Server Error');
}

$durationMs = (int) round((microtime(true) - $start) * 1000);
(new Logger('HTTP'))->log("{$method} {$path} {$status} {$durationMs}ms");

http_response_code($status);
header('Content-Type: application/json');
echo json_encode($body);
