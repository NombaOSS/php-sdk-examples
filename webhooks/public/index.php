<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Nomba\WebhooksExample\Common\HttpException;
use Nomba\WebhooksExample\Common\Logger;
use Nomba\WebhooksExample\Common\Response;
use Nomba\WebhooksExample\Common\RouteNotFoundException;
use Nomba\WebhooksExample\Common\Router;
use Nomba\WebhooksExample\Config\Env;
use Nomba\WebhooksExample\Database\Connection;
use Nomba\WebhooksExample\Modules\Transfer\TransferController;
use Nomba\WebhooksExample\Modules\Transfer\TransferService;
use Nomba\WebhooksExample\Modules\Webhooks\WebhooksController;
use Nomba\WebhooksExample\Modules\Webhooks\WebhooksService;
use Nomba\WebhooksExample\NombaClient;

$env = Env::load();
$db = Connection::make($env->databasePath);
$nomba = NombaClient::make($env);

$transferService = new TransferService($nomba, $db, new Logger('TransferService'));
$transferController = new TransferController($transferService);

$webhooksService = new WebhooksService($db, $nomba, new Logger('WebhooksService'));
$webhooksController = new WebhooksController($webhooksService, $env->nombaWebhookSecret, new Logger('WebhooksService'));

$router = new Router();

$router->get('/v1/transfers/banks', fn (array $params): array => $transferController->listBanks($params));
$router->post('/v1/transfers/lookup-bank-account', fn (array $params): array => $transferController->lookupBankAccount($params));
$router->post('/v1/transfers', fn (array $params): array => $transferController->initiateTransfer($params));
$router->get('/v1/transfers/{transfer_id}', fn (array $params): array => $transferController->getTransferDetails($params));

$router->post('/v1/webhooks/nomba', fn (array $params): array => $webhooksController->handleNombaWebhook());
$router->post('/v1/webhooks/repush', fn (array $params): array => $webhooksController->repush($params));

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
    // Should never reach here -- TransferService::initiateTransfer always supplies onPending -- but
    // if it ever does, the outcome is pending, not an error: surface it as a 200 with the pending data.
    ['status' => $status, 'body' => $body] = Response::success($e->data);
} catch (\Nomba\NombaException $e) {
    ['status' => $status, 'body' => $body] = Response::error($e->status, $e->description);
} catch (\Nomba\OutcomeUnknownException $e) {
    // A timeout/network error/5xx/409 left the real outcome unknown -- not a definite failure, so not
    // a 500: a 202 says "accepted, outcome not yet known" and tells the caller not to retry blindly.
    ['status' => $status, 'body' => $body] = Response::error(
        202,
        'Transfer outcome unknown — do not retry with a new reference; check status via the webhook or a requery before retrying with the same merchantTxRef.'
    );
} catch (\Throwable $e) {
    $exceptionLogger->error($e->getMessage());
    ['status' => $status, 'body' => $body] = Response::error(500, 'Internal Server Error');
}

$durationMs = (int) round((microtime(true) - $start) * 1000);
(new Logger('HTTP'))->log("{$method} {$path} {$status} {$durationMs}ms");

http_response_code($status);
header('Content-Type: application/json');
echo json_encode($body);
