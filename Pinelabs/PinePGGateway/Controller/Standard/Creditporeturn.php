<?php

namespace Pinelabs\PinePGGateway\Controller\Standard;

use Magento\Checkout\Model\Session;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Pinelabs\PinePGGateway\Model\CreditPo;
use Pinelabs\PinePGGateway\Model\PinePGPaymentMethod;
use Psr\Log\LoggerInterface;

class Creditporeturn extends Action implements HttpGetActionInterface, HttpPostActionInterface, CsrfAwareActionInterface
{
    private $session;
    private $orderFactory;
    private $orderRepository;
    private $creditPo;
    private $lockManager;
    private $logger;

    public function __construct(
        Context $context,
        Session $session,
        OrderFactory $orderFactory,
        OrderRepositoryInterface $orderRepository,
        CreditPo $creditPo,
        LockManagerInterface $lockManager,
        LoggerInterface $logger
    ) {
        parent::__construct($context);
        $this->session = $session;
        $this->orderFactory = $orderFactory;
        $this->orderRepository = $orderRepository;
        $this->creditPo = $creditPo;
        $this->lockManager = $lockManager;
        $this->logger = $logger;
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }

    public function execute()
    {
        $redirect = $this->resultRedirectFactory->create();
        $incrementId = (string) $this->getRequest()->getParam('order_id', '');
        $key = (string) $this->getRequest()->getParam('key', '');
        $key = substr($key, 0, strcspn($key, '?&'));
        $order = $this->orderFactory->create()->loadByIncrementId($incrementId);
        $payment = $order->getId() ? $order->getPayment() : null;
        $hash = $payment ? (string) $payment->getAdditionalInformation('credit_po_callback_hash') : '';
        if (!$payment || $payment->getMethod() !== PinePGPaymentMethod::PAYMENT_PINE_PG_CODE
            || $payment->getAdditionalInformation('checkout_provider') !== 'fss'
            || !$key || !$hash || !hash_equals($hash, hash('sha256', $key))) {
            $this->messageManager->addErrorMessage(__('Unable to verify the payment return.'));
            return $redirect->setPath('checkout/cart');
        }

        $lockName = 'credit_po_' . $order->getId();
        if (!$this->lockManager->lock($lockName, 0)) {
            $this->messageManager->addNoticeMessage(__('Your payment is being verified. Please check your order shortly.'));
            return $redirect->setPath('checkout/cart');
        }
        try {
            $order = $this->orderRepository->get($order->getId());
            $payment = $order->getPayment();
            $response = $this->creditPo->getTransaction($order);
            $status = strtoupper(trim((string) ($response['responseStatus'] ?? '')));
            $gatewayStatus = strtoupper(trim((string) ($response['gatewayDetails']['status'] ?? '')));
            $transactionUtr = $payment->getAdditionalInformation('credit_po_transaction_utr');
            if (!empty($response['transactionUtr']) && $response['transactionUtr'] !== $transactionUtr) {
                throw new \RuntimeException('Credit+ PO transaction identifier mismatch.');
            }
            $failureStatuses = ['CANCELLED', 'FAILED', 'DECLINED', 'AUTHORIZATION_DECLINED', 'AUTHORIZATION_FAILED', 'VOIDED', 'TRANSACTION_EXPIRED', 'REJECTED', 'ABORTED', 'REFUSED'];
            $failed = in_array($status, $failureStatuses, true) || in_array($gatewayStatus, $failureStatuses, true);
            if (!$failed && in_array($status, ['AUTHORIZED', 'CAPTURED', 'PROCESSED'], true)
                && $order->getState() !== Order::STATE_CANCELED) {
                if ($status === 'AUTHORIZED' && !$order->getTotalPaid()) {
                    $payment->setTransactionId($transactionUtr);
                    $payment->registerAuthorizationNotification((float) $order->getBaseGrandTotal());
                    $this->orderRepository->save($order);
                } elseif ($status !== 'AUTHORIZED' && !$order->getTotalPaid()) {
                    $payment->setTransactionId($transactionUtr);
                    $payment->registerCaptureNotification((float) $order->getBaseGrandTotal());
                    $order->addStatusHistoryComment(__('Payment captured via Credit+ PO. Transaction: %1', $transactionUtr));
                    $this->orderRepository->save($order);
                }
                if ((string) $this->session->getLastRealOrderId() === $incrementId) {
                    $this->session->setLastQuoteId($order->getQuoteId());
                    $this->session->setLastSuccessQuoteId($order->getQuoteId());
                    $this->session->setLastOrderId($order->getId());
                    $this->session->setLastOrderStatus($order->getStatus());
                    return $redirect->setPath('checkout/onepage/success');
                }
                return $redirect->setPath('');
            }
            if ($failed) {
                if ($order->canCancel()) {
                    $order->cancel();
                    $order->addStatusHistoryComment(__('Credit+ PO payment failed: %1 / %2', $status, $gatewayStatus));
                    $this->orderRepository->save($order);
                }
                if ((string) $this->session->getLastRealOrderId() === $incrementId) {
                    $this->session->restoreQuote();
                }
                $this->messageManager->addErrorMessage(__('Payment failed. Please try again.'));
                return $redirect->setPath('checkout/cart');
            }
            $this->messageManager->addNoticeMessage(__('Your payment is not yet confirmed. Please check your order status.'));
            return $redirect->setPath('');
        } catch (\Exception $exception) {
            $this->logger->error('Credit+ PO payment verification failed: ' . $exception->getMessage());
            $this->messageManager->addErrorMessage(__('Payment could not be verified. Please contact the store.'));
            return $redirect->setPath('checkout/cart');
        } finally {
            $this->lockManager->unlock($lockName);
        }
    }
}