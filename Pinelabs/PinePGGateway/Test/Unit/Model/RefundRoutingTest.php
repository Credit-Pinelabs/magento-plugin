<?php

namespace Pinelabs\PinePGGateway\Test\Unit\Model;

use Magento\Framework\DataObject;
use Magento\Framework\Event\Observer;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\TestCase;
use Pinelabs\PinePGGateway\Helper\PinePG;
use Pinelabs\PinePGGateway\Logger\Logger;
use Pinelabs\PinePGGateway\Model\PinePGPaymentMethod;
use Pinelabs\PinePGGateway\Model\CreditPo;
use Pinelabs\PinePGGateway\Observer\CreditMemoRefundObserver;

require_once __DIR__ . '/../../../Helper/PinePG.php';
require_once __DIR__ . '/../../../Logger/Logger.php';
require_once __DIR__ . '/../../../Model/CreditPo.php';
require_once __DIR__ . '/../../../Model/PinePGPaymentMethod.php';
require_once __DIR__ . '/../../../Observer/CreditMemoRefundObserver.php';

class RefundRoutingTest extends TestCase
{
    public function testHelperRoutesCreditPoRefundAndRecordsStatus()
    {
        $payment = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()
            ->onlyMethods(['getAdditionalInformation'])->getMock();
        $payment->method('getAdditionalInformation')->with('checkout_provider')->willReturn('fss');
        $order = $this->getMockBuilder(OrderInterface::class)->onlyMethods(get_class_methods(OrderInterface::class))
            ->addMethods(['addCommentToStatusHistory'])->getMock();
        $order->method('getPayment')->willReturn($payment);
        $order->expects($this->once())->method('addCommentToStatusHistory');
        $repository = $this->createMock(OrderRepositoryInterface::class);
        $repository->method('get')->with(42)->willReturn($order);
        $repository->expects($this->once())->method('save')->with($order);
        $creditPo = $this->getMockBuilder(CreditPo::class)->disableOriginalConstructor()->onlyMethods(['createRefund'])->getMock();
        $creditPo->expects($this->once())->method('createRefund')->with($order, 12.34, 'Return')
            ->willReturn(['status' => 'REFUND_INITIATED', 'refund_id' => 'refund-123', 'response' => []]);
        $helper = $this->getMockBuilder(PinePG::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $repositoryProperty = new \ReflectionProperty(PinePG::class, 'orderRepository');
        $repositoryProperty->setAccessible(true);
        $repositoryProperty->setValue($helper, $repository);
        $creditPoProperty = new \ReflectionProperty(PinePG::class, 'creditPo');
        $creditPoProperty->setAccessible(true);
        $creditPoProperty->setValue($helper, $creditPo);

        $this->assertSame('refund-123', $helper->processRefund(42, 12.34, 'Return', false, false)['refund_id']);
    }

    public function testDirectCreditPoRefundIsRejected()
    {
        $payment = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()
            ->onlyMethods(['getAdditionalInformation'])->getMock();
        $payment->method('getAdditionalInformation')->willReturn('fss');
        $order = $this->createMock(OrderInterface::class);
        $order->method('getPayment')->willReturn($payment);
        $repository = $this->createMock(OrderRepositoryInterface::class);
        $repository->method('get')->willReturn($order);
        $helper = $this->getMockBuilder(PinePG::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $repositoryProperty = new \ReflectionProperty(PinePG::class, 'orderRepository');
        $repositoryProperty->setAccessible(true);
        $repositoryProperty->setValue($helper, $repository);

        $this->expectException(\Magento\Framework\Exception\LocalizedException::class);
        $helper->processRefund(42, 12.34, 'Return');
    }

    public function testOnlineCreditPoUsesCreditMemoOrderCurrency()
    {
        $helper = $this->getMockBuilder(PinePG::class)->disableOriginalConstructor()->onlyMethods(['processRefund'])->getMock();
        $helper->expects($this->once())->method('processRefund')
            ->with(42, 12.34, 'Magento Credit Memo Refund', false, false)
            ->willReturn(['refund_id' => 'refund-123']);
        $logger = $this->getMockBuilder(Logger::class)->disableOriginalConstructor()->getMock();
        $method = $this->getMockBuilder(PinePGPaymentMethod::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $method->helper = $helper;
        $loggerProperty = new \ReflectionProperty(PinePGPaymentMethod::class, 'pineLogger');
        $loggerProperty->setAccessible(true);
        $loggerProperty->setValue($method, $logger);

        $order = $this->createMock(OrderInterface::class);
        $order->method('getEntityId')->willReturn(42);
        $order->method('getIncrementId')->willReturn('000000042');
        $payment = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()
            ->onlyMethods(['getOrder', 'getMethod', 'getCreditmemo', 'getAdditionalInformation', 'setTransactionId'])
            ->getMock();
        $payment->method('getOrder')->willReturn($order);
        $payment->method('getMethod')->willReturn(PinePGPaymentMethod::PAYMENT_PINE_PG_CODE);
        $payment->method('getAdditionalInformation')->with('checkout_provider')->willReturn('fss');
        $payment->method('getCreditmemo')->willReturn(new DataObject(['grand_total' => 12.34]));
        $payment->expects($this->once())->method('setTransactionId')->with('refund-123')->willReturnSelf();

        $this->assertSame($method, $method->refund($payment, 10.00));
    }

    public function testOfflineCreditPoUsesCreditMemoAmount()
    {
        $helper = $this->getMockBuilder(PinePG::class)->disableOriginalConstructor()->onlyMethods(['processRefund'])->getMock();
        $helper->expects($this->once())->method('processRefund')
            ->with(42, 12.34, 'Magento Credit Memo Refund', false, false)
            ->willReturn(['refund_id' => 'refund-123']);
        $logger = $this->getMockBuilder(Logger::class)->disableOriginalConstructor()->getMock();
        $payment = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()
            ->onlyMethods(['getMethod', 'getAdditionalInformation'])->getMock();
        $payment->method('getMethod')->willReturn(PinePGPaymentMethod::PAYMENT_PINE_PG_CODE);
        $payment->method('getAdditionalInformation')->with('checkout_provider')->willReturn('fss');
        $order = new DataObject(['entity_id' => 42, 'increment_id' => '000000042', 'payment' => $payment]);
        $creditmemo = new DataObject(['order' => $order, 'grand_total' => 12.34, 'do_transaction' => false]);
        $observer = new Observer(['event' => new DataObject(['creditmemo' => $creditmemo])]);

        (new CreditMemoRefundObserver($helper, $logger))->execute($observer);
    }

    public function testOnlineCreditMemoDoesNotRefundTwice()
    {
        $helper = $this->getMockBuilder(PinePG::class)->disableOriginalConstructor()->onlyMethods(['processRefund'])->getMock();
        $helper->expects($this->never())->method('processRefund');
        $logger = $this->getMockBuilder(Logger::class)->disableOriginalConstructor()->getMock();
        $payment = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()
            ->onlyMethods(['getMethod', 'getAdditionalInformation'])->getMock();
        $payment->method('getMethod')->willReturn(PinePGPaymentMethod::PAYMENT_PINE_PG_CODE);
        $payment->method('getAdditionalInformation')->with('checkout_provider')->willReturn('fss');
        $order = new DataObject(['entity_id' => 42, 'payment' => $payment]);
        $creditmemo = new DataObject(['order' => $order, 'grand_total' => 12.34, 'do_transaction' => true]);
        $observer = new Observer(['event' => new DataObject(['creditmemo' => $creditmemo])]);

        (new CreditMemoRefundObserver($helper, $logger))->execute($observer);
    }
}