<?php

namespace Pinelabs\PinePGGateway\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\UrlInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class CreditPo
{
    private const DISCOVERY_URL = 'https://bureaumeauat-acq-apigw.creditpluspinelabs.com';
    private const BANK_HOSTS = [
        'WIO' => 'https://developer.wio.io',
        'ENBD' => 'https://apigw-enbd.creditpluspinelabs.com',
    ];

    private $config;
    private $encryptor;
    private $storeManager;
    private $orderRepository;

    public function __construct(
        ScopeConfigInterface $config,
        EncryptorInterface $encryptor,
        StoreManagerInterface $storeManager,
        OrderRepositoryInterface $orderRepository
    ) {
        $this->config = $config;
        $this->encryptor = $encryptor;
        $this->storeManager = $storeManager;
        $this->orderRepository = $orderRepository;
    }

    private function setting($name, $storeId)
    {
        return $this->config->getValue('payment/pinepgpaymentmethod/' . $name, ScopeInterface::SCOPE_STORE, $storeId);
    }

    protected function request($method, $url, array $headers = [], array $body = null)
    {
        $curl = curl_init($url);
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if ($method === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = json_encode($body);
        }
        curl_setopt_array($curl, $options);
        try {
            $response = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            if ($response === false) {
                throw new LocalizedException(__('Credit+ PO request failed: %1', curl_error($curl)));
            }
            $data = json_decode($response, true);
            if ($status < 200 || $status >= 300 || !is_array($data)) {
                if (substr($url, -strlen('/checkout/apis/v2/transactions/refunds')) === '/checkout/apis/v2/transactions/refunds') {
                    $detail = $this->refundErrorDetail($data);
                    if ($detail !== '') {
                        throw new LocalizedException(__('Credit+ PO refund failed (HTTP %1): %2', $status, $detail));
                    }
                }
                throw new LocalizedException(__('Credit+ PO returned an invalid response (HTTP %1).', $status));
            }
            return $data;
        } finally {
            curl_close($curl);
        }
    }

    private function refundErrorDetail($data)
    {
        if (!is_array($data)) {
            return '';
        }
        $detail = $data['responseMessage'] ?? $data['message'] ?? '';
        if ($detail === '' && isset($data['errors'])) {
            if (is_string($data['errors'])) {
                $detail = $data['errors'];
            } elseif (is_array($data['errors'])) {
                $messages = [];
                foreach ($data['errors'] as $error) {
                    if (is_string($error)) {
                        $messages[] = $error;
                    } elseif (is_array($error) && isset($error['message']) && is_string($error['message'])) {
                        $messages[] = $error['message'];
                    }
                }
                $detail = implode('; ', $messages);
            }
        }
        if (!is_string($detail) || preg_match('/api[ _-]?key|secret|password|token|authorization|bearer/i', $detail)) {
            return '';
        }
        $detail = trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', strip_tags($detail)));
        return substr($detail, 0, 300);
    }

    private function token($baseUrl, $storeId)
    {
        $username = $this->setting('fss_token_username', $storeId);
        $apiKey = $this->encryptor->decrypt((string) $this->setting('fss_api_key', $storeId));
        if (!$username || !$apiKey || !$this->setting('fss_transaction_username', $storeId)) {
            throw new LocalizedException(__('Credit+ PO credentials are not configured.'));
        }
        $data = $this->request('POST', $baseUrl . '/v1/apis/tokens', [], [
            'username' => $username,
            'apiKey' => $apiKey,
        ]);
        if (($data['responseStatus'] ?? '') !== 'SUCCESS' || empty($data['token'])) {
            throw new LocalizedException(__('Credit+ PO authentication failed.'));
        }
        return $data['token'];
    }

    private function baseUrl($storeId)
    {
        if ($this->setting('PayEnvironment', $storeId) !== 'LIVE') {
            return self::DISCOVERY_URL;
        }
        $token = $this->token(self::DISCOVERY_URL, $storeId);
        $merchant = $this->request('POST', self::DISCOVERY_URL . '/checkout/merchants/list', [
            'Authorization: Bearer ' . $token,
        ], ['username' => $this->setting('fss_transaction_username', $storeId)]);
        $bank = strtoupper(trim($merchant['bankName'] ?? ''));
        if (($merchant['responseStatus'] ?? '') !== 'SUCCESS' || !isset(self::BANK_HOSTS[$bank])) {
            throw new LocalizedException(__('Credit+ PO merchant lookup failed or returned an unsupported bank.'));
        }
        return self::BANK_HOSTS[$bank];
    }

    private function headers($baseUrl, $storeId)
    {
        return [
            'Authorization: Bearer ' . $this->token($baseUrl, $storeId),
            'X-username: ' . $this->setting('fss_transaction_username', $storeId),
        ];
    }

    public function createTransaction($order)
    {
        $storeId = (int) $order->getStoreId();
        $billing = $order->getBillingAddress();
        if (!$billing || !$billing->getCountryId() || !$billing->getTelephone()) {
            throw new LocalizedException(__('A billing country and phone number are required for Credit+ PO.'));
        }
        try {
            $phoneUtil = \libphonenumber\PhoneNumberUtil::getInstance();
            $phone = $phoneUtil->parse($billing->getTelephone(), $billing->getCountryId());
            $callingCode = '+' . $phone->getCountryCode();
            $mobile = $phoneUtil->getNationalSignificantNumber($phone);
        } catch (\Exception $exception) {
            throw new LocalizedException(__('Enter a valid billing phone number for Credit+ PO.'));
        }
        $shipping = $order->getShippingAddress();
        $sameShipping = !$shipping || (
            $billing->getStreet() === $shipping->getStreet()
            && $billing->getCity() === $shipping->getCity()
            && $billing->getPostcode() === $shipping->getPostcode()
            && $billing->getCountryId() === $shipping->getCountryId()
        );
        $callbackSecret = bin2hex(random_bytes(32));
        $returnUrl = rtrim($this->storeManager->getStore($storeId)->getBaseUrl(UrlInterface::URL_TYPE_LINK, true), '/')
            . '/pinepg/standard/creditporeturn?order_id=' . rawurlencode($order->getIncrementId())
            . '&key=' . rawurlencode($callbackSecret);
        $payload = [
            'amount' => (string) (int) round((float) $order->getGrandTotal() * 100),
            'currency' => $order->getOrderCurrencyCode(),
            'description' => 'Magento order #' . $order->getIncrementId(),
            'transactionType' => 'PURCHASE',
            'paymentMethod' => 'CARD',
            'orderId' => (string) $order->getIncrementId(),
            'app' => [
                'appUtr' => 'mg' . $order->getId() . bin2hex(random_bytes(6)),
                'redirectUrl' => $returnUrl,
            ],
            'refundConfig' => ['type' => 'PARTIAL', 'minAmount' => '100'],
            'customerDetails' => [
                'firstName' => $billing->getFirstname(),
                'lastName' => $billing->getLastname(),
                'isdCode' => $callingCode,
                'mobileNumber' => $mobile,
                'email' => $billing->getEmail() ?: $order->getCustomerEmail(),
                'billingAddress' => [
                    'addressLine1' => $billing->getStreetLine(1),
                    'addressLine2' => $billing->getStreetLine(2) ?: 'N/A',
                    'city' => $billing->getCity(),
                    'state' => $billing->getRegionCode() ?: $billing->getRegion(),
                    'countryCode' => $billing->getCountryId(),
                    'pinCode' => $billing->getPostcode(),
                    'isShippingAddressSame' => $sameShipping,
                ],
            ],
            'notes' => ['location' => $billing->getCity()],
        ];
        $baseUrl = $this->baseUrl($storeId);
        $data = $this->request('POST', $baseUrl . '/checkout/apis/v2/transactions', $this->headers($baseUrl, $storeId), $payload);
        if (empty($data['redirectUri']) || empty($data['transactionUtr'])
            || parse_url($data['redirectUri'], PHP_URL_SCHEME) !== 'https') {
            throw new LocalizedException(__('Credit+ PO did not return a valid transaction and redirect URL.'));
        }
        $payment = $order->getPayment();
        $payment->setAdditionalInformation('checkout_provider', 'fss');
        $payment->setAdditionalInformation('credit_po_transaction_utr', (string) $data['transactionUtr']);
        $payment->setAdditionalInformation('credit_po_callback_hash', hash('sha256', $callbackSecret));
        $payment->setAdditionalInformation('credit_po_base_url', $baseUrl);
        $this->orderRepository->save($order);
        return $data['redirectUri'];
    }

    public function getTransaction($order)
    {
        $payment = $order->getPayment();
        $baseUrl = $payment->getAdditionalInformation('credit_po_base_url');
        $transactionUtr = $payment->getAdditionalInformation('credit_po_transaction_utr');
        if (!$transactionUtr || !in_array($baseUrl, array_merge([self::DISCOVERY_URL], array_values(self::BANK_HOSTS)), true)) {
            throw new LocalizedException(__('Credit+ PO transaction details are missing.'));
        }
        return $this->request('GET', $baseUrl . '/checkout/apis/v2/transactions?transactionUtr=' . rawurlencode($transactionUtr),
            $this->headers($baseUrl, (int) $order->getStoreId()));
    }

    public function createRefund($order, $amount, $reason)
    {
        $payment = $order->getPayment();
        $baseUrl = $payment->getAdditionalInformation('credit_po_base_url');
        $transactionUtr = $payment->getAdditionalInformation('credit_po_transaction_utr');
        $minorAmount = (int) round((float) $amount * 100);
        if (!$transactionUtr || !in_array($baseUrl, array_merge([self::DISCOVERY_URL], array_values(self::BANK_HOSTS)), true)) {
            throw new LocalizedException(__('Credit+ PO transaction details are missing.'));
        }
        if ($minorAmount <= 0) {
            throw new LocalizedException(__('The Credit+ PO refund amount must be greater than zero.'));
        }
        $note = trim(preg_replace('~[^A-Za-z0-9 #_,/().&:-]~', '', (string) $reason));
        $reference = 'mgrefund' . $order->getId() . bin2hex(random_bytes(6));
        $response = $this->request('POST', $baseUrl . '/checkout/apis/v2/transactions/refunds',
            $this->headers($baseUrl, (int) $order->getStoreId()), [
                'transactionUtr' => $transactionUtr,
                'amount' => (string) $minorAmount,
                'currency' => $order->getOrderCurrencyCode(),
                'notes' => ['name' => $note ?: 'Magento refund'],
                'description' => 'Magento refund for order #' . $order->getIncrementId(),
                'app' => ['appUtr' => $reference],
                'orderId' => (string) $order->getIncrementId(),
            ]);
        $status = strtoupper(trim((string) ($response['responseStatus'] ?? '')));
        if (!in_array($status, ['SUCCESS', 'REFUNDED', 'REFUNDED_PARTIALLY', 'REFUND_INITIATED'], true)) {
            $detail = $this->refundErrorDetail($response);
            if ($detail !== '') {
                throw new LocalizedException(__('Credit+ PO refund was not accepted (%1): %2', $status ?: 'unknown status', $detail));
            }
            throw new LocalizedException(__('Credit+ PO refund was not accepted: %1', $status ?: 'unknown status'));
        }
        return [
            'status' => $status,
            'refund_id' => !empty($response['refundUtr']) ? $response['refundUtr'] : (!empty($response['refundId']) ? $response['refundId'] : $reference),
            'response' => $response,
        ];
    }
}