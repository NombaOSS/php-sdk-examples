<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Nomba\BillsExample\Common\HttpException;
use Nomba\BillsExample\Common\Logger;
use Nomba\BillsExample\Common\Response;
use Nomba\BillsExample\Common\RouteNotFoundException;
use Nomba\BillsExample\Common\Router;
use Nomba\BillsExample\Config\Env;
use Nomba\BillsExample\Database\Connection;
use Nomba\BillsExample\Modules\Bills\BillsController;
use Nomba\BillsExample\Modules\Bills\BillsService;
use Nomba\BillsExample\Modules\Webhooks\WebhooksController;
use Nomba\BillsExample\Modules\Webhooks\WebhooksService;
use Nomba\BillsExample\NombaClient;

$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

$start = microtime(true);
$exceptionLogger = new Logger('ExceptionHandler');

try {
    $env = Env::load();
    $db = Connection::make($env->databasePath);
    $nomba = NombaClient::make($env);

    $billsService = new BillsService($nomba, $db, new Logger('BillsService'));
    $billsController = new BillsController($billsService);

    $webhooksService = new WebhooksService($db, new Logger('WebhooksService'));
    $webhooksController = new WebhooksController($webhooksService, $env->nombaWebhookSecret, new Logger('WebhooksService'));

    $router = new Router();

    $router->get('/v1/bills/electricity/providers', fn (array $params): array => $billsController->listElectricityProviders($params));
    $router->post('/v1/bills/electricity/lookup-meter', fn (array $params): array => $billsController->lookupMeter($params));
    $router->post('/v1/bills/electricity', fn (array $params): array => $billsController->payElectricity($params));
    $router->get('/v1/bills/electricity/{billId}', fn (array $params): array => $billsController->getBillDetails($params));

    $router->get('/v1/bills/cable/plans', fn (array $params): array => $billsController->listCablePlans($params));
    $router->post('/v1/bills/cable/lookup-customer', fn (array $params): array => $billsController->lookupCableCustomer($params));
    $router->post('/v1/bills/cable', fn (array $params): array => $billsController->payCable($params));

    $router->get('/v1/bills/betting/providers', fn (array $params): array => $billsController->listBettingProviders($params));
    $router->post('/v1/bills/betting/lookup-customer', fn (array $params): array => $billsController->lookupBettingCustomer($params));
    $router->post('/v1/bills/betting', fn (array $params): array => $billsController->payBetting($params));

    $router->post('/v1/bills/airtime', fn (array $params): array => $billsController->buyAirtime($params));

    $router->get('/v1/bills/data/plans/{network}', fn (array $params): array => $billsController->listDataPlans($params));
    $router->post('/v1/bills/data', fn (array $params): array => $billsController->buyData($params));

    $router->get('/v1/bills/customers/{customerId}/subscriptions', fn (array $params): array => $billsController->getCustomerSubscriptionHistory($params));

    $router->post('/v1/webhooks/nomba', fn (array $params): array => $webhooksController->handleNombaWebhook());

    $router->get('/health', fn (array $params): array => ['status' => 'ok']);

    [$handler, $pathParams] = $router->match($method, $path);
    $data = $handler(array_merge($_GET, $pathParams));
    ['status' => $status, 'body' => $body] = Response::success($data);
} catch (HttpException $e) {
    ['status' => $status, 'body' => $body] = Response::error($e->statusCode, $e->getMessage());
} catch (RouteNotFoundException $e) {
    ['status' => $status, 'body' => $body] = Response::error(404, 'Not Found');
} catch (\Nomba\UnconfirmedOutcomeException $e) {
    // Should never reach here -- BillsService's payment methods always supply onPending -- but if
    // it ever does, the outcome is pending, not an error: surface it as a 200 with the pending data.
    ['status' => $status, 'body' => $body] = Response::success($e->data);
} catch (\Nomba\NombaException $e) {
    ['status' => $status, 'body' => $body] = Response::error($e->status, $e->description);
} catch (\Nomba\OutcomeUnknownException $e) {
    // A timeout/network error/5xx/409 left the real outcome unknown -- not a definite failure, so not
    // a 500: a 202 says "accepted, outcome not yet known" and tells the caller not to retry blindly.
    ['status' => $status, 'body' => $body] = Response::error(
        202,
        'Bill payment outcome unknown — do not retry with a new reference; check status via the webhook or a requery before retrying with the same merchantTxRef.'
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
