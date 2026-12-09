<?php

namespace Pinelabs\PinePGGateway\Test\Unit\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Pinelabs\PinePGGateway\Model\CreditPo;

require_once __DIR__ . '/../../../Model/CreditPo.php';

class CreditPoTest extends TestCase
{
    private function client($environment, array $responses, $storeManager = null, $orderRepository = null)
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnCallback(function ($path, $scope, $storeId) use ($environment) {
            $values = [
                'payment/pinepgpaymentmethod/PayEnvironment' => $environment,
                'payment/pinepgpaymentmethod/fss_token_username' => 'token-user',
                'payment/pinepgpaymentmethod/fss_api_key' => 'encrypted-key',
                'payment/pinepgpaymentmethod/fss_transaction_username' => 'transaction-user',
            ];
            $this->assertSame(3, $storeId);
            return $values[$path] ?? null;
        });
        $encryptor = $this->createMock(EncryptorInterface::class);
        $encryptor->method('decrypt')->with('encrypted-key')->willReturn('api-key');
        return new TestCreditPo($config, $encryptor, $storeManager ?: $this->createMock(StoreManagerInterface::class),
            $orderRepository ?: $this->createMock(OrderRepositoryInterface::class), $responses);
    }

    private function invoke($client, $method, array $arguments)
    {
        $reflection = new \ReflectionMethod(CreditPo::class, $method);
        $reflection->setAccessible(true);
        return $reflection->invokeArgs($client, $arguments);
    }

    public function testTestEnvironmentUsesUatHost()
    {
        $client = $this->client('TEST', []);
        $this->assertSame('https://bureaumeauat-acq-apigw.creditpluspinelabs.com', $this->invoke($client, 'baseUrl', [3]));
        $this->assertSame([], $client->requests);
    }

    public function testLiveEnvironmentDiscoversBankWithToken()
    {
        $client = $this->client('LIVE', [
            ['responseStatus' => 'SUCCESS', 'token' => 'test-token'],
            ['responseStatus' => 'SUCCESS', 'bankName' => 'ENBD'],
        ]);
        $this->assertSame('https://apigw-enbd.creditpluspinelabs.com', $this->invoke($client, 'baseUrl', [3]));
        $this->assertSame(['username' => 'token-user', 'apiKey' => 'api-key'], $client->requests[0]['body']);
        $this->assertSame(['Authorization: Bearer test-token'], $client->requests[1]['headers']);
        $this->assertSame(['username' => 'transaction-user'], $client->requests[1]['body']);
    }

    public function testUnknownLiveBankIsRejected()
    {
        $client = $this->client('LIVE', [
            ['responseStatus' => 'SUCCESS', 'token' => 'test-token'],
            ['responseStatus' => 'SUCCESS', 'bankName' => 'UNKNOWN'],
        ]);
        $this->expectException(LocalizedException::class);
        $this->invoke($client, 'baseUrl', [3]);
    }

    public function testInvalidTokenIsRejected()
    {
        $client = $this->client('TEST', [['responseStatus' => 'FAILED']]);
        $this->expectException(LocalizedException::class);
        $this->invoke($client, 'token', ['https://example.test', 3]);
    }

    public function testTransactionPayloadAndOrderMetadata()
    {
        $store = $this->getMockBuilder(\Magento\Store\Model\Store::class)->disableOriginalConstructor()->getMock();
        $store->method('getBaseUrl')->willReturn('https://store.example/');
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->with(3)->willReturn($store);
        $repository = $this->createMock(OrderRepositoryInterface::class);
        $repository->expects($this->once())->method('save');
        $client = $this->client('TEST', [
            ['responseStatus' => 'SUCCESS', 'token' => 'test-token'],
            ['transactionUtr' => 'txn-123', 'redirectUri' => 'https://checkout.example/pay'],
        ], $storeManager, $repository);
        $billing = $this->getMockBuilder(\Magento\Sales\Model\Order\Address::class)->disableOriginalConstructor()->getMock();
        $billing->method('getStreetLine')->willReturnCallback(function ($line) { return $line === 1 ? 'First street' : ''; });
        $billing->method('getCountryId')->willReturn('SG');
        $billing->method('getTelephone')->willReturn('+65 8123 4567');
        $billing->method('getFirstname')->willReturn('Test');
        $billing->method('getLastname')->willReturn('Customer');
        $billing->method('getEmail')->willReturn('customer@example.test');
        $billing->method('getCity')->willReturn('Singapore');
        $billing->method('getPostcode')->willReturn('123456');
        $payment = $this->getMockBuilder(\Magento\Sales\Model\Order\Payment::class)
            ->disableOriginalConstructor()->onlyMethods([])->getMock();
        $order = $this->getMockBuilder(\Magento\Sales\Api\Data\OrderInterface::class)
            ->onlyMethods(get_class_methods(\Magento\Sales\Api\Data\OrderInterface::class))
            ->addMethods(['getId', 'getShippingAddress'])->getMock();
        $order->method('getStoreId')->willReturn(3);
        $order->method('getId')->willReturn(42);
        $order->method('getIncrementId')->willReturn('000000042');
        $order->method('getBillingAddress')->willReturn($billing);
        $order->method('getShippingAddress')->willReturn(null);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getGrandTotal')->willReturn(12.34);
        $order->method('getOrderCurrencyCode')->willReturn('SGD');
        $this->assertSame('https://checkout.example/pay', $client->createTransaction($order));
        $payload = $client->requests[1]['body'];
        $this->assertSame('1234', $payload['amount']);
        $this->assertSame('SGD', $payload['currency']);
        $this->assertSame('+65', $payload['customerDetails']['isdCode']);
        $this->assertSame('81234567', $payload['customerDetails']['mobileNumber']);
        $this->assertSame('txn-123', $payment->getAdditionalInformation('credit_po_transaction_utr'));
        $this->assertSame('fss', $payment->getAdditionalInformation('checkout_provider'));
    }

    public function testEnquiryUsesPersistedHostAndTransaction()
    {
        $client = $this->client('TEST', [
            ['responseStatus' => 'SUCCESS', 'token' => 'test-token'],
            ['gatewayDetails' => ['status' => 'CAPTURED']],
        ]);
        $payment = new \Magento\Framework\DataObject();
        $payment->setAdditionalInformation([
            'credit_po_base_url' => 'https://apigw-enbd.creditpluspinelabs.com',
            'credit_po_transaction_utr' => 'txn/123',
        ]);
        $order = new class($payment) {
            private $payment;
            public function __construct($payment) { $this->payment = $payment; }
            public function getPayment() { return $this->payment; }
            public function getStoreId() { return 3; }
        };
        $this->assertSame('CAPTURED', $client->getTransaction($order)['gatewayDetails']['status']);
        $this->assertSame('https://apigw-enbd.creditpluspinelabs.com/checkout/apis/v2/transactions?transactionUtr=txn%2F123', $client->requests[1]['url']);
    }

    public function testRefundUsesOrderHostAndCurrency()
    {
        $client = $this->client('TEST', [
            ['responseStatus' => 'SUCCESS', 'token' => 'test-token'],
            ['responseStatus' => 'REFUND_INITIATED', 'refundUtr' => 'refund-123'],
        ]);
        $payment = new \Magento\Framework\DataObject();
        $payment->setAdditionalInformation([
            'credit_po_base_url' => 'https://apigw-enbd.creditpluspinelabs.com',
            'credit_po_transaction_utr' => 'txn-123',
        ]);
        $order = new class($payment) {
            private $payment;
            public function __construct($payment) { $this->payment = $payment; }
            public function getPayment() { return $this->payment; }
            public function getStoreId() { return 3; }
            public function getId() { return 42; }
            public function getIncrementId() { return '000000042'; }
            public function getOrderCurrencyCode() { return 'SGD'; }
        };
        $result = $client->createRefund($order, 12.34, 'Return! item');
        $this->assertSame('refund-123', $result['refund_id']);
        $this->assertSame('REFUND_INITIATED', $result['status']);
        $this->assertSame('https://apigw-enbd.creditpluspinelabs.com/checkout/apis/v2/transactions/refunds', $client->requests[1]['url']);
        $this->assertSame('1234', $client->requests[1]['body']['amount']);
        $this->assertSame('SGD', $client->requests[1]['body']['currency']);
        $this->assertSame('txn-123', $client->requests[1]['body']['transactionUtr']);
        $this->assertSame('Return item', $client->requests[1]['body']['notes']['name']);
    }

    public function testFailedRefundIsRejected()
    {
        $client = $this->client('TEST', [
            ['responseStatus' => 'SUCCESS', 'token' => 'test-token'],
            ['responseStatus' => 'FAILED'],
        ]);
        $payment = new \Magento\Framework\DataObject();
        $payment->setAdditionalInformation([
            'credit_po_base_url' => 'https://apigw-enbd.creditpluspinelabs.com',
            'credit_po_transaction_utr' => 'txn-123',
        ]);
        $order = new class($payment) {
            private $payment;
            public function __construct($payment) { $this->payment = $payment; }
            public function getPayment() { return $this->payment; }
            public function getStoreId() { return 3; }
            public function getId() { return 42; }
            public function getIncrementId() { return '000000042'; }
            public function getOrderCurrencyCode() { return 'SGD'; }
        };
        $this->expectException(LocalizedException::class);
        $client->createRefund($order, 1, '');
    }

    public function testAcceptedRefundWithoutIdUsesRequestReference()
    {
        $client = $this->client('TEST', [
            ['responseStatus' => 'SUCCESS', 'token' => 'test-token'],
            ['responseStatus' => 'SUCCESS', 'refundUtr' => ''],
        ]);
        $payment = new \Magento\Framework\DataObject();
        $payment->setAdditionalInformation([
            'credit_po_base_url' => 'https://apigw-enbd.creditpluspinelabs.com',
            'credit_po_transaction_utr' => 'txn-123',
        ]);
        $order = new class($payment) {
            private $payment;
            public function __construct($payment) { $this->payment = $payment; }
            public function getPayment() { return $this->payment; }
            public function getStoreId() { return 3; }
            public function getId() { return 42; }
            public function getIncrementId() { return '000000042'; }
            public function getOrderCurrencyCode() { return 'SGD'; }
        };
        $result = $client->createRefund($order, 1, '');
        $this->assertSame($client->requests[1]['body']['app']['appUtr'], $result['refund_id']);
        $this->assertSame('Magento refund', $client->requests[1]['body']['notes']['name']);
    }

    public function testRefundRejectsUnknownGatewayHost()
    {
        $client = $this->client('TEST', []);
        $payment = new \Magento\Framework\DataObject();
        $payment->setAdditionalInformation([
            'credit_po_base_url' => 'https://unknown.example',
            'credit_po_transaction_utr' => 'txn-123',
        ]);
        $order = new class($payment) {
            private $payment;
            public function __construct($payment) { $this->payment = $payment; }
            public function getPayment() { return $this->payment; }
        };
        $this->expectException(LocalizedException::class);
        $client->createRefund($order, 1, '');
    }

    public function testRefundErrorDetailIsSanitized()
    {
        $client = $this->client('TEST', []);
        $this->assertSame('Invalid refund amount', $this->invoke($client, 'refundErrorDetail', [
            ['responseMessage' => "<b>Invalid refund</b>\namount"],
        ]));
        $this->assertSame('', $this->invoke($client, 'refundErrorDetail', [
            ['responseMessage' => 'Invalid API key: sensitive-value'],
        ]));
        $this->assertSame('', $this->invoke($client, 'refundErrorDetail', [null]));
        $this->assertSame('Invalid amount; Invalid currency', $this->invoke($client, 'refundErrorDetail', [
            ['errors' => ['Invalid amount', ['message' => 'Invalid currency']]],
        ]));
        $this->assertSame(300, strlen($this->invoke($client, 'refundErrorDetail', [
            ['message' => str_repeat('x', 400)],
        ])));
    }
}

class TestCreditPo extends CreditPo
{
    public $requests = [];
    private $responses;

    public function __construct($config, $encryptor, $storeManager, $orderRepository, array $responses)
    {
        parent::__construct($config, $encryptor, $storeManager, $orderRepository);
        $this->responses = $responses;
    }

    protected function request($method, $url, array $headers = [], array $body = null)
    {
        $this->requests[] = compact('method', 'url', 'headers', 'body');
        return array_shift($this->responses);
    }
}