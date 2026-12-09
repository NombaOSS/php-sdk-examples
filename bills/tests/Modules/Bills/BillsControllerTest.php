<?php

declare(strict_types=1);

namespace Nomba\BillsExample\Tests\Modules\Bills;

use Nomba\MemoryTokenStore;
use Nomba\BillsExample\Common\HttpException;
use Nomba\BillsExample\Common\Logger;
use Nomba\BillsExample\Database\Connection;
use Nomba\BillsExample\Modules\Bills\BillsController;
use Nomba\BillsExample\Modules\Bills\BillsService;
use PHPUnit\Framework\TestCase;

final class BillsControllerTest extends TestCase
{
    private const VALID_ELECTRICITY = [
        'disco' => 'ikeja-electric',
        'customerId' => 'cust-1',
        'payerName' => 'Jane Doe',
        'meterType' => 'prepaid',
        'merchantTxRef' => 'ref-1',
        'amount' => 500,
    ];

    private const VALID_CABLE = [
        'cableTvType' => 'dstv',
        'customerId' => 'cust-1',
        'payerName' => 'Jane Doe',
        'merchantTxRef' => 'ref-1',
        'amount' => 500,
    ];

    private const VALID_BETTING = [
        'bettingProvider' => 'bet9ja',
        'customerId' => 'cust-1',
        'phoneNumber' => '08012345678',
        'payerName' => 'Jane Doe',
        'merchantTxRef' => 'ref-1',
        'amount' => 500,
    ];

    private const VALID_AIRTIME = [
        'phoneNumber' => '08012345678',
        'network' => 'mtn',
        'merchantTxRef' => 'ref-1',
        'amount' => 500,
    ];

    private const VALID_DATA = [
        'productId' => 'prod-1',
        'phoneNumber' => '08012345678',
        'network' => 'mtn',
        'merchantTxRef' => 'ref-1',
    ];

    // electricity

    public function testPayElectricityRejectsNonPositiveAmount(): void
    {
        $body = self::VALID_ELECTRICITY;
        $body['amount'] = 0;
        $controller = $this->controllerWithBody($body);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessageMatches('/amount/');
        $controller->payElectricity([]);
    }

    public function testPayElectricityRejectsMissingMerchantTxRef(): void
    {
        $body = self::VALID_ELECTRICITY;
        unset($body['merchantTxRef']);
        $controller = $this->controllerWithBody($body);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessageMatches('/merchantTxRef/');
        $controller->payElectricity([]);
    }

    public function testPayElectricityReachesServiceWhenValid(): void
    {
        $service = $this->serviceWithQueuedResponse(['id' => 'txn-1']);
        $controller = new BillsController($service, fn (): string => json_encode(self::VALID_ELECTRICITY));

        $result = $controller->payElectricity([]);

        $this->assertSame('txn-1', $result['id']);
    }

    public function testLookupMeterRejectsMissingDisco(): void
    {
        $controller = $this->controllerWithBody(['customerId' => 'cust-1']);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessageMatches('/disco/');
        $controller->lookupMeter([]);
    }

    public function testLookupMeterRejectsMissingCustomerId(): void
    {
        $controller = $this->controllerWithBody(['disco' => 'ikeja-electric']);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessageMatches('/customerId/');
        $controller->lookupMeter([]);
    }

    public function testLookupMeterReachesServiceWhenValid(): void
    {
        $service = $this->serviceWithQueuedResponse('Jane Doe');
        $controller = new BillsController($service, fn (): string => json_encode(['disco' => 'ikeja-electric', 'customerId' => 'cust-1']));

        $result = $controller->lookupMeter([]);

        $this->assertSame(['Jane Doe'], $result);
    }

    // cable

    public function testPayCableRejectsMissingCustomerId(): void
    {
        $body = self::VALID_CABLE;
        unset($body['customerId']);
        $controller = $this->controllerWithBody($body);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessageMatches('/customerId/');
        $controller->payCable([]);
    }

    public function testPayCableReachesServiceWhenValid(): void
    {
        $service = $this->serviceWithQueuedResponse(['id' => 'txn-1']);
        $controller = new BillsController($service, fn (): string => json_encode(self::VALID_CABLE));

        $result = $controller->payCable([]);

        $this->assertSame('txn-1', $result['id']);
    }

    public function testListCablePlansReadsCableTvTypeFromQueryParam(): void
    {
        $service = $this->serviceWithQueuedResponse(['plans' => ['basic']]);
        $controller = new BillsController($service);

        $result = $controller->listCablePlans(['cableTvType' => 'dstv']);

        $this->assertSame(['plans' => ['basic']], $result);
    }

    public function testLookupCableCustomerRejectsMissingCableTvType(): void
    {
        $controller = $this->controllerWithBody(['customerId' => 'cust-1']);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessageMatches('/cableTvType/');
        $controller->lookupCableCustomer([]);
    }

    public function testLookupCableCustomerRejectsMissingCustomerId(): void
    {
        $controller = $this->controllerWithBody(['cableTvType' => 'dstv']);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessageMatches('/customerId/');
        $controller->lookupCableCustomer([]);
    }

    public function testLookupCableCustomerReachesServiceWhenValid(): void
    {
        $service = $this->serviceWithQueuedResponse('Jane Doe');
        $controller = new BillsController($service, fn (): string => json_encode(['cableTvType' => 'dstv', 'customerId' => 'cust-1']));

        $result = $controller->lookupCableCustomer([]);

        $this->assertSame(['Jane Doe'], $result);
    }

    // betting

    public function testPayBettingRejectsMissingPhoneNumber(): void
    {
        $body = self::VALID_BETTING;
        unset($body['phoneNumber']);
        $controller = $this->controllerWithBody($body);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessageMatches('/phoneNumber/');
        $controller->payBetting([]);
    }

    public function testPayBettingReachesServiceWhenValid(): void
    {
        $service = $this->serviceWithQueuedResponse(['id' => 'txn-1']);
        $controller = new BillsController($service, fn (): string => json_encode(self::VALID_BETTING));

        $result = $controller->payBetting([]);

        $this->assertSame('txn-1', $result['id']);
    }

    public function testLookupBettingCustomerRejectsMissingBettingProvider(): void
    {
        $controller = $this->controllerWithBody(['customerId' => 'cust-1']);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessageMatches('/bettingProvider/');
        $controller->lookupBettingCustomer([]);
    }

    public function testLookupBettingCustomerRejectsMissingCustomerId(): void
    {
        $controller = $this->controllerWithBody(['bettingProvider' => 'bet9ja']);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessageMatches('/customerId/');
        $controller->lookupBettingCustomer([]);
    }

    public function testLookupBettingCustomerReachesServiceWhenValid(): void
    {
        $service = $this->serviceWithQueuedResponse('Jane Doe');
        $controller = new BillsController($service, fn (): string => json_encode(['bettingProvider' => 'bet9ja', 'customerId' => 'cust-1']));

        $result = $controller->lookupBettingCustomer([]);

        $this->assertSame(['Jane Doe'], $result);
    }

    // airtime

    public function testBuyAirtimeRejectsPhoneNumberShorterThan11Chars(): void
    {
        $body = self::VALID_AIRTIME;
        $body['phoneNumber'] = '0801234567';
        $controller = $this->controllerWithBody($body);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessageMatches('/phoneNumber/');
        $controller->buyAirtime([]);
    }

    public function testBuyAirtimeRejectsPhoneNumberLongerThan13Chars(): void
    {
        $body = self::VALID_AIRTIME;
        $body['phoneNumber'] = '080123456789012';
        $controller = $this->controllerWithBody($body);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessageMatches('/phoneNumber/');
        $controller->buyAirtime([]);
    }

    public function testBuyAirtimeReachesServiceWhenValid(): void
    {
        $service = $this->serviceWithQueuedResponse(['id' => 'txn-1']);
        $controller = new BillsController($service, fn (): string => json_encode(self::VALID_AIRTIME));

        $result = $controller->buyAirtime([]);

        $this->assertSame('txn-1', $result['id']);
    }

    // data

    public function testBuyDataRejectsMissingProductId(): void
    {
        $body = self::VALID_DATA;
        unset($body['productId']);
        $controller = $this->controllerWithBody($body);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessageMatches('/productId/');
        $controller->buyData([]);
    }

    public function testListDataPlansReadsNetworkFromPathParam(): void
    {
        $service = $this->serviceWithQueuedResponse(['plans' => ['1gb']]);
        $controller = new BillsController($service);

        $result = $controller->listDataPlans(['network' => 'mtn']);

        $this->assertSame(['plans' => ['1gb']], $result);
    }

    public function testBuyDataReachesServiceWhenValid(): void
    {
        $service = $this->serviceWithQueuedResponse(['id' => 'txn-1']);
        $controller = new BillsController($service, fn (): string => json_encode(self::VALID_DATA));

        $result = $controller->buyData([]);

        $this->assertSame('txn-1', $result['id']);
    }

    // shared

    public function testGetBillDetailsPassesBillIdFromPathParam(): void
    {
        $service = $this->serviceWithQueuedResponse(['status' => 'success']);
        $controller = new BillsController($service);

        $result = $controller->getBillDetails(['billId' => 'bill-1']);

        $this->assertSame(['status' => 'success'], $result);
    }

    public function testGetCustomerSubscriptionHistoryPassesCustomerIdFromPathParam(): void
    {
        $service = $this->serviceWithQueuedResponse([
            'results' => [['customerBillerId' => 'cust-1', 'id' => 'txn-1']],
            'cursor' => '',
        ]);
        $controller = new BillsController($service);

        $result = $controller->getCustomerSubscriptionHistory(['customerId' => 'cust-1']);

        $this->assertCount(1, $result);
        $this->assertSame('txn-1', $result[0]['id']);
    }

    private function controllerWithBody(array $body): BillsController
    {
        return new BillsController($this->serviceWithQueuedResponse(['id' => 'txn-1']), fn (): string => json_encode($body));
    }

    /**
     * BillsService is final (can't be mocked), so controller tests that need to reach the
     * service use a real BillsService backed by a scripted Nomba transport -- same mechanism
     * as TransferControllerTest's nombaWithQueuedResponse, copied here rather than shared since
     * each test file keeps its own fixtures in this codebase's style.
     */
    private function serviceWithQueuedResponse(mixed $data, ?\PDO $pdo = null): BillsService
    {
        $tokenResponse = [200, json_encode(['code' => '00', 'description' => 'Success', 'data' => [
            'businessId' => 'b',
            'access_token' => 't',
            'refresh_token' => 'r',
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 1800),
        ]])];
        $dataResponse = [200, json_encode(['code' => '00', 'description' => 'ok', 'data' => $data])];
        $queue = [$tokenResponse];

        $nomba = new \Nomba\Nomba(
            clientId: 'cid',
            clientSecret: 'secret',
            accountId: 'acc-1',
            tokenStore: new MemoryTokenStore(),
            retryDelayMs: 0,
            transport: function () use (&$queue, $dataResponse): array {
                return $queue ? array_shift($queue) : $dataResponse;
            },
        );

        return new BillsService($nomba, $pdo ?? Connection::make(':memory:'), new Logger('Test'));
    }
}
