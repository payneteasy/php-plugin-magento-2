<?php
namespace Paynet\PaynetEasy\Model;

use Exception,
    Magento\Payment\Model\Method\AbstractMethod,
    Magento\Sales\Model\Order\Payment\Transaction\BuilderInterface,
    Magento\Sales\Model\Order,
    Magento\Framework\App\Config\ScopeConfigInterface,
    Magento\Quote\Api\Data\CartInterface,
    Magento\Framework\Exception\LocalizedException,
    Magento\Framework\Model\Context,
    Magento\Framework\Registry,
    Magento\Framework\Api\ExtensionAttributesFactory,
    Magento\Framework\Api\AttributeValueFactory,
    Magento\Payment\Helper\Data,
    Magento\Payment\Model\Method\Logger,
    Magento\Checkout\Model\Session,
    Magento\Sales\Model\OrderFactory,
    Magento\Framework\UrlInterface,
    Magento\Framework\App\ResourceConnection,
    Paynet\PaynetEasy\Gateway\Http\Client\PaynetApi,
    Paynet\PaynetEasy\Helper\PaynetEasyLogger;


/**
 * PaynetEasy Payment Method
 * 
 * This class extends Magento's AbstractMethod to provide PaynetEasy as a payment method.
 * It defines several properties and methods required by the Magento payment method system, including code, form block type,
 * and info block type.
 * It also interacts with the PaynetApi to get and provide order information to and from the PaynetEasy system.
 *
 * @package Paynet\PaynetEasy\Model
 */
class PaynetEasy extends AbstractMethod
{
    /**
     * These boolean variables define the capabilities of the PaynetEasy payment method.
     * It declares the method as a gateway method, capable of order, authorize, capture, and use for internal transactions
     * and checkout, but not capable of refunds or multi-shipping transactions.
     */
    protected $_isGateway = true;
    protected $_isOffline = false;
    protected $_canOrder = true;
    protected $_canAuthorize = true;
    protected $_canCapture = true;
    protected $_canRefund = true;
    // The payment starts only in the checkout of the storefront
    protected $_canUseInternal = false;
    protected $_canUseCheckout = true;
    protected $_canUseForMultishipping = false;
    protected $_isInitializeNeeded = true;

    /**
     * @var string Payment method code and XML path for PaynetEasy configuration data.
     */
    public const PAYMENT_METHOD_PAYNETEASY_CODE = 'paynet_payneteasy';
    public const PAYMENT_METHOD_PAYNETEASY_XML_PATH = 'payment/paynet_payneteasy/';

    /**
     * @var string Payment method code for this module.
     */
    protected $_code = self::PAYMENT_METHOD_PAYNETEASY_CODE;

    /**
     * @var string Path to the template for the PaynetEasy payment information block.
     */
    protected $_infoBlockType = \Magento\Payment\Block\Info\Instructions::class;

    /**
     * @var \Paynet\PaynetEasy\Model\PaynetApi Reference to the PaynetApi object that performs interactions with the PaynetEasy system.
     */
    protected $paynetApi;

    /**
     * @var Session
     */
    protected $checkoutSession;

    /**
     * @var OrderFactory
     */
    protected $orderFactory;

    /**
     * @var BuilderInterface
     */
    protected $transactionBuilder;

    /**
     * @var UrlInterface
     */
    protected $_urlBuilder;

    /**
     * @var PaynetEasyLogger
     */
    protected $paynetEasyLogger;

    protected $_scopeConfig;

    /**
     * The constructor sets up the necessary dependencies for the class.
     *
     * @param Context $context Application context object
     * @param Registry $registry Registry object
     * @param ExtensionAttributesFactory $extensionFactory Extension attributes factory object
     * @param AttributeValueFactory $customAttributeFactory Custom attribute factory object
     * @param Data $paymentData Payment helper object
     * @param ScopeConfigInterface $scopeConfig Scope configuration object
     * @param Logger $logger Logger object
     * @param Session $checkoutSession Checkout session object
     * @param OrderFactory $orderFactory Order factory object
     * @param BuilderInterface $transactionBuilder Transaction builder object
     * @param UrlInterface $urlBuilder URL builder object
     * @param PaynetEasyLogger $paynetEasyLogger Custom PaynetEasy logger object
     */
    public function __construct(
        Context $context,
        Registry $registry,
        ExtensionAttributesFactory $extensionFactory,
        AttributeValueFactory $customAttributeFactory,
        Data $paymentData,
        ScopeConfigInterface $scopeConfig,
        Logger $logger,
        Session $checkoutSession,
        OrderFactory $orderFactory,
        BuilderInterface $transactionBuilder,
        UrlInterface $urlBuilder,
        PaynetEasyLogger $paynetEasyLogger
    ) {
        $this->_checkoutSession = $checkoutSession;
        $this->_orderFactory = $orderFactory;
        $this->_transactionBuilder = $transactionBuilder;
        $this->_urlBuilder = $urlBuilder;
        $this->paynetEasyLogger = $paynetEasyLogger;
        $this->_scopeConfig = $scopeConfig;

        $this->setPaynetApi($scopeConfig);

        parent::__construct(
            $context,
            $registry,
            $extensionFactory,
            $customAttributeFactory,
            $paymentData,
            $scopeConfig,
            $logger
        );
    }


    /**
     * The control key as stored in the settings: encrypted by the settings form
     * since 1.1.10, as plain text when it was saved by an earlier version.
     *
     * @param mixed $stored Stored value
     * @return string
     */
    public static function readControlKey($stored): string
    {
        $stored = trim((string) $stored);
        // Magento keeps encrypted values as "<key version>:<cipher version>:<data>"
        if (preg_match('/^\d+:\d+:/', $stored)) {
            $encryptor = \Magento\Framework\App\ObjectManager::getInstance()
                ->get(\Magento\Framework\Encryption\EncryptorInterface::class);
            return trim((string) $encryptor->decrypt($stored));
        }

        return $stored;
    }

    /**
     * setPaynetApi() initializes the PaynetApi object with configuration data.
     *
     * @param ScopeConfigInterface $scopeConfig Scope configuration object
     */
    protected function setPaynetApi($scopeConfig, $storeId = null)
    {
        // The settings of the store of the order (website and store values override the default)
        $arFields = [
            'endpoint_id',
            'control_key',
            'test_mode',
            'merchant_login',
            'payment_method'
        ];
        
        $arFieldsData = [];
        
        foreach ($arFields as $arField) {
            $arFieldsData[$arField] = trim((string) $scopeConfig->getValue(
                self::PAYMENT_METHOD_PAYNETEASY_XML_PATH . 'payment_payneteasy_' . $arField,
                \Magento\Store\Model\ScopeInterface::SCOPE_STORE, $storeId
            ));
        }
        $arFieldsData['control_key'] = self::readControlKey($arFieldsData['control_key']);

        $this->paynetApi = new PaynetApi(
            $arFieldsData['merchant_login'],
            $arFieldsData['control_key'],
            $arFieldsData['endpoint_id'],
            $arFieldsData['payment_method'],
            $arFieldsData['test_mode']
        );
    }


    /**
     * initialize() method sets the initial order status and state.
     *
     * @param string $paymentAction Payment action string
     * @param \Magento\Framework\DataObject $stateObject State object
     * @return $this
     */
    public function initialize($paymentAction, $stateObject)
    {
        $stateObject->setStatus('new');
        $stateObject->setState(Order::STATE_PENDING_PAYMENT);
        $stateObject->setIsNotified(false);

        return $this;
    }

    /**
     * getCheckoutRedirect() method requests a checkout URL from the PaynetApi
     * and returns it, throwing an exception if no URL is received.
     *
     * @param Order $order Order object
     * @return string Returns checkout URL string.
     * @throws LocalizedException Throws exception when failed to get payment URL.
     */
    public function getCheckoutRedirect($order)
    {
        $orderId = $order->getId();
        $storeId = $order->getStoreId();
        $this->setPaynetApi($this->_scopeConfig, $storeId);

        $payment_payneteasy_test_mode = $this->_scopeConfig->getValue(
            self::PAYMENT_METHOD_PAYNETEASY_XML_PATH . 'payment_payneteasy_test_mode',
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE, $storeId
        );
        $payment_payneteasy_endpoint_id = $this->_scopeConfig->getValue(
            self::PAYMENT_METHOD_PAYNETEASY_XML_PATH . 'payment_payneteasy_endpoint_id',
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE, $storeId
        );
        $payment_payneteasy_payment_method = $this->_scopeConfig->getValue(
            self::PAYMENT_METHOD_PAYNETEASY_XML_PATH . 'payment_payneteasy_payment_method',
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE, $storeId
        );

        $payment_payneteasy_control_key = self::readControlKey($this->_scopeConfig->getValue(
            self::PAYMENT_METHOD_PAYNETEASY_XML_PATH . 'payment_payneteasy_control_key',
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE, $storeId
        ));

        $action_url = $this->_scopeConfig->getValue(
            self::PAYMENT_METHOD_PAYNETEASY_XML_PATH . 'payment_payneteasy_live_url',
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE, $storeId
        );

        if ($payment_payneteasy_test_mode == true)
            $action_url = $this->_scopeConfig->getValue(
                self::PAYMENT_METHOD_PAYNETEASY_XML_PATH . 'payment_payneteasy_sandbox_url',
                \Magento\Store\Model\ScopeInterface::SCOPE_STORE, $storeId
            );

        $email = $order->getCustomerEmail();
        $billingAddress = $order->getBillingAddress();
        // A virtual order has no shipping address
        $shippingAddress = $order->getShippingAddress() ?: $billingAddress;
        $street = $shippingAddress->getStreet()?:$billingAddress->getStreet();
        $city = $shippingAddress->getCity()?:$billingAddress->getCity();
        $phone = $shippingAddress->getTelephone()?:$billingAddress->getTelephone();
        $postcode = $shippingAddress->getPostcode()?:$billingAddress->getPostcode();
        $countryCode = $shippingAddress->getCountryId() ?: $billingAddress->getCountryId();
        $payment = $order->getPayment();
        $additionalInformation = $payment->getAdditionalInformation();

        $card_data = $this->takeCardData();

        // Orders placed with an earlier version may still have card fields saved
        if (isset($additionalInformation['additional_data'])) {
            foreach (self::CARD_FIELDS as $key) {
                if ($card_data[$key] === '' && !empty($additionalInformation['additional_data'][$key])) {
                    $card_data[$key] = (string)$additionalInformation['additional_data'][$key];
                }
            }
            $this->forgetCardData($payment);
        }

        $data = [
            'client_orderid' => (string)$orderId,
            'order_desc' => 'Order # ' . $orderId,
            'amount' => $order->getGrandTotal(),
            'currency' => $order->getOrderCurrencyCode()?:'',
            // The limits of the gateway: a longer value is refused and the order would be canceled
            'address1' => self::cut($street[0], 50),
            'city' => self::cut($city, 50),
            'zip_code' => self::cut($postcode, 10),
            'country' => $countryCode,
            'phone'      => self::gatewayPhone($phone),
            'email'      => $email,
            'ipaddress' => $_SERVER['REMOTE_ADDR'],
            'cvv2' => $card_data['cvv2'],
            'credit_card_number' => $card_data['credit_card_number'],
            'card_printed_name' => $card_data['card_printed_name'],
            'expire_month' => $card_data['expire_month'],
            'expire_year' => $card_data['expire_year'],
            'first_name' => self::cut($order->getCustomerFirstname(), 50),
            'last_name'  => self::cut($order->getCustomerLastname(), 50),
            // The customer comes back with the key of the order; the callback has none
            'redirect_success_url'      => $this->getCustomerReturnUrl($order),
            'redirect_fail_url'      => $this->getCustomerReturnUrl($order),
            'redirect_url' => $this->getCustomerReturnUrl($order),
            'server_callback_url' => $this->getReturnUrl() . '?orderId=' . $orderId,
        ];

        $data['control'] = $this->signPaymentRequest($data, $payment_payneteasy_endpoint_id, $payment_payneteasy_control_key);

        $markerId = 0;

        if ($payment_payneteasy_payment_method == 'form') {
            $response = $this->paynetApi->saleForm(
                $data,
                $payment_payneteasy_payment_method,
                $payment_payneteasy_test_mode,
                $action_url,
                $payment_payneteasy_endpoint_id
            );
        } elseif ($payment_payneteasy_payment_method == 'direct') {
            // The sale is marked before its request leaves: if the request is lost or killed while
            // the gateway approves the payment, a signed gateway notification can still bring the id.
            $markerId = $this->insertSaleMarker($order);

            try {
                $response = $this->paynetApi->saleDirect(
                    $data,
                    $payment_payneteasy_payment_method,
                    $payment_payneteasy_test_mode,
                    $action_url,
                    $payment_payneteasy_endpoint_id
                );
            } catch (\Paynet\PaynetEasy\Gateway\Http\Client\RequestNotSentException $e) {
                // The request never left: there is no payment, the order can be paid again
                try {
                    $this->removeSaleMarker($order, $markerId);
                } catch (\Throwable $markerError) {
                    $this->paynetEasyLogger->log($this, 'error', __FUNCTION__ . ' > the mark of the sale was not removed; order id: ' . $orderId);
                }
                $this->paynetEasyLogger->log($this, 'error', __FUNCTION__ . ' > the sale request did not leave; order id: ' . $orderId . '; ' . $e->getMessage());
                throw new LocalizedException(__('The payment could not be started. Please try again or use another payment method.'));
            } catch (\Throwable $e) {
                // No usable answer to the card sale: the card may have been charged. The marker
                // is kept: no new sale is sent and the order is not canceled; a signed gateway
                // notification can still bring the id.
                try {
                    $order->addCommentToStatusHistory(__('PaynetEasy: no answer to the card payment request. The payment may have been made: check it in the PaynetEasy merchant interface before any action with the order.'));
                    $order->save();
                } catch (\Throwable $noteError) {
                    // The mark is the record; the note is for the merchant only
                }
                $this->paynetEasyLogger->log($this, 'error', __FUNCTION__ . ' > no answer to the sale, the result is not known; order id: ' . $orderId . '; ' . $e->getMessage());
                throw new LocalizedException(__('The result of the payment is not known yet. Please do not pay again: contact the store, which will check the payment.'));
            }
        } else {
            $markerId = 0;
            $response = [];
        }

        // Only the fields of the answer that say what happened: no customer or card data
        try {
            $this->paynetEasyLogger->log($this, 'debug', __FUNCTION__ . ' > getOrderLink', [
                'arguments' => [
                    'orderId' => $orderId,
                    'time' => time(),
                    'total' => $order->getGrandTotal()
                ],
                'response' => self::logFields($response)
            ]);
        } catch (\Throwable $logError) {
            // A log that can not be written must not lose the id of the sale
        }
        $_resources = \Magento\Framework\App\ObjectManager::getInstance()
            ->get('Magento\Framework\App\ResourceConnection');
        $connection= $_resources->getConnection();
        // The resource adds the table prefix of the shop; the connection does not
        $tableName = $_resources->getTableName('payneteasy_payments');
        // The gateway did not accept the sale: nothing to remember, the order is not paid this way
        if (empty($response['paynet-order-id'])) {
            if ($markerId) {
                $this->removeSaleMarker($order, $markerId);
            }
            throw new LocalizedException(__('The payment could not be started. Please try again or use another payment method.'));
        }

        if ($markerId) {
            // The marker row gets the id of the sale; the sale is not unknown any more
            try {
                $connection->update($tableName, ['paynet_order_id' => trim((string)$response['paynet-order-id'])], ['id = ?' => (int) $markerId, 'paynet_order_id = ?' => 0]);
            } catch (\Throwable $updateError) {
                // The sale exists, its id is not saved: the result is not known, a signed notification can bring the id
                $this->paynetEasyLogger->log($this, 'error', __FUNCTION__ . ' > the id of the sale was not saved; order id: ' . $orderId);
                throw new LocalizedException(__('The result of the payment is not known yet. Please do not pay again: contact the store, which will check the payment.'));
            }
            try {
                $payment->unsAdditionalInformation('payneteasy_unknown_result');
                $payment->save();
            } catch (\Throwable $flagError) {
                // The row has the id: the order is not canceled for a sale that exists
                $this->paynetEasyLogger->log($this, 'error', __FUNCTION__ . ' > the unknown sign was not cleared; order id: ' . $orderId);
            }
        } else {
            $connection->insert($tableName, [
                'paynet_order_id' => trim((string)$response['paynet-order-id']),
                'merchant_order_id' => (int)$orderId,
            ]);
        }

        if (
            !isset($response['redirect-url']) ||
            empty($payUrl = $response['redirect-url'])
        ) {
//            throw new LocalizedException(__('Failed to get payment URL.'));
            return $this->getCustomerReturnUrl($order);
        } else {
            return $response['redirect-url'];
        }


    }

    /**
     * Writes the mark of a card sale whose request is about to leave: an attempt without a
     * gateway id and the sign "result unknown" of the payment.
     *
     * @param Order $order
     * @return int Id of the marker row
     */
    private function insertSaleMarker($order)
    {
        $resources = \Magento\Framework\App\ObjectManager::getInstance()
            ->get('Magento\Framework\App\ResourceConnection');
        $connection = $resources->getConnection();
        $table = $resources->getTableName('payneteasy_payments');
        $connection->insert($table, [
            'paynet_order_id' => 0,
            'merchant_order_id' => (int) $order->getId(),
        ]);
        $markerId = (int) $connection->lastInsertId($table);

        try {
            if ($markerId <= 0) {
                throw new \RuntimeException('The mark of the sale has no id');
            }
            $payment = $order->getPayment();
            $payment->setAdditionalInformation('payneteasy_unknown_result', 1);
            $payment->save();
        } catch (\Throwable $e) {
            // No sale was sent: the mark is not left behind
            $connection->delete($table, ['merchant_order_id = ?' => (int) $order->getId(), 'paynet_order_id = ?' => 0, 'id >= ?' => max(1, $markerId)]);
            throw new \RuntimeException('The mark of the sale was not saved');
        }

        return $markerId;
    }

    /**
     * Removes the mark of a sale that is known not to be made.
     *
     * @param Order $order
     * @param int $markerId
     */
    private function removeSaleMarker($order, $markerId)
    {
        $resources = \Magento\Framework\App\ObjectManager::getInstance()
            ->get('Magento\Framework\App\ResourceConnection');
        $resources->getConnection()->delete(
            $resources->getTableName('payneteasy_payments'),
            ['id = ?' => (int) $markerId, 'paynet_order_id = ?' => 0]
        );

        $payment = $order->getPayment();
        $payment->unsAdditionalInformation('payneteasy_unknown_result');
        $payment->save();
    }

    /**
     * A value cut to the number of characters the gateway takes.
     *
     * @param mixed $value
     * @param int $length
     * @return string
     */
    private static function cut($value, $length)
    {
        if (!is_scalar($value)) {
            return null;
        }
        $value = trim((string) $value);
        $value = function_exists('mb_substr') ? mb_substr($value, 0, $length, 'UTF-8') : substr($value, 0, $length);

        // An empty value is not sent at all, as before
        return $value === '' ? null : $value;
    }

    /**
     * The phone as the gateway takes it: digits with a leading plus, up to 15 digits.
     *
     * @param mixed $phone
     * @return string
     */
    private static function gatewayPhone($phone)
    {
        if (!is_scalar($phone)) {
            return null;
        }
        $phone = trim((string) $phone);
        $digits = preg_replace('/\D+/', '', $phone);

        // Not a number the gateway takes (too short or too long, an extension): left as the customer
        // wrote it, the gateway decides
        if (strlen($digits) < 6 || strlen($digits) > 15) {
            return $phone === '' ? null : substr($phone, 0, 20);
        }

        return (strpos($phone, '+') === 0 ? '+' : '') . $digits;
    }

    private function signPaymentRequest($data, $endpointId, $merchantControl)
    {
        $base = '';
        $base .= $endpointId;
        $base .= $data['client_orderid'];
        // The amount in minor units as an integer
        $base .= (int) round((float) $data['amount'] * 100);
        $base .= $data['email'];

        return $this->signString($base, $merchantControl);
    }

    private function signString($s, $merchantControl)
    {
        return sha1($s . $merchantControl);
    }

    /**
     * getReturnUrl() method returns the URL that the PaynetEasy gateway should redirect
     * the customer to after they complete their payment.
     *
     * @return string Returns URL string.
     */
    protected function getReturnUrl()
    {
        // You might need to adjust the exact URL depending on your module structure.
        return $this->_urlBuilder->getUrl('payneteasy/payment/handleResponse', ['_secure' => true]);
    }


    /**
     * Address of the result page for the customer of the order.
     *
     * @param Order $order Order object
     * @return string Returns URL string.
     */
    public function getCustomerReturnUrl($order)
    {
        return $this->getReturnUrl() . '?orderId=' . $order->getId() . '&key=' . $this->getReturnKey($order);
    }

    /**
     * Key that shows the payment result of the order: it is known to the
     * customer who was sent to pay this order, and cannot be guessed by the order number.
     *
     * @param Order $order Order object
     * @return string
     */
    public function getReturnKey($order)
    {
        $storeId = $order->getStoreId();
        $controlKey = self::readControlKey($this->_scopeConfig->getValue(
            self::PAYMENT_METHOD_PAYNETEASY_XML_PATH . 'payment_payneteasy_control_key',
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE, $storeId
        ));

        return hash_hmac('sha256', 'return|' . $order->getId() . '|' . $order->getProtectCode(), $controlKey);
    }

    /**
     * The fields of a gateway answer that go to the log: what happened, without
     * the customer, card holder, card or 3-D Secure page data of the answer.
     *
     * @param mixed $response Gateway answer
     * @return array
     */
    public static function logFields($response): array
    {
        $fields = ['type', 'status', 'transaction-type', 'paynet-order-id', 'merchant-order-id', 'serial-number', 'amount', 'currency', 'error-code', 'error-message'];

        return is_array($response) ? array_intersect_key($response, array_flip($fields)) : [];
    }

    /**
     * TRUE for a gateway notification of the order signed with the merchant key:
     * sha1(status + orderid + client_orderid + key).
     *
     * @param Order $order Order object
     * @param array $params Request parameters
     * @return bool
     */
    public function isSignedCallback($order, array $params): bool
    {
        $field = function ($name) use ($params) {
            return isset($params[$name]) && is_scalar($params[$name]) ? trim((string) $params[$name]) : '';
        };
        $storeId = $order->getStoreId();
        $key = self::readControlKey($this->_scopeConfig->getValue(
            self::PAYMENT_METHOD_PAYNETEASY_XML_PATH . 'payment_payneteasy_control_key',
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE, $storeId
        ));

        return $key !== '' && $field('status') !== '' && $field('orderid') !== ''
            && $field('client_orderid') === (string) $order->getId()
            && hash_equals(sha1($field('status') . $field('orderid') . $field('client_orderid') . $key), strtolower($field('control')));
    }

    /**
     * Takes the gateway id from a signed gateway notification for a card sale of the
     * order whose answer was lost, after a status request confirms the id belongs to it.
     *
     * @param Order $order Order object
     * @param array $params Request parameters
     * @return void
     */
    public function adoptCallbackAttempt($order, array $params)
    {
        $paynetOrderId = isset($params['orderid']) && is_scalar($params['orderid']) ? trim((string) $params['orderid']) : '';
        if (!preg_match('/^[1-9][0-9]{0,18}$/', $paynetOrderId) || !$this->isSignedCallback($order, $params)) {
            return;
        }

        $_resources = \Magento\Framework\App\ObjectManager::getInstance()
            ->get('Magento\Framework\App\ResourceConnection');
        $connection = $_resources->getConnection();
        $table = $_resources->getTableName('payneteasy_payments');
        $marker = $connection->fetchOne('SELECT id FROM ' . $table . ' WHERE merchant_order_id = ? AND paynet_order_id = 0 ORDER BY id DESC LIMIT 1', [(int) $order->getId()]);
        $known = $connection->fetchOne('SELECT id FROM ' . $table . ' WHERE merchant_order_id = ? AND paynet_order_id = ? LIMIT 1', [(int) $order->getId(), $paynetOrderId]);
        if (!$marker || $known) {
            return;
        }

        $storeId = $order->getStoreId();
        $this->setPaynetApi($this->_scopeConfig, $storeId);
        $cfg = function ($field) use ($storeId) {
            return $this->_scopeConfig->getValue(self::PAYMENT_METHOD_PAYNETEASY_XML_PATH . $field, \Magento\Store\Model\ScopeInterface::SCOPE_STORE, $storeId);
        };
        $login = $cfg('payment_payneteasy_merchant_login');
        $testMode = $cfg('payment_payneteasy_test_mode');
        $data = ['login' => $login, 'client_orderid' => (string) $order->getId(), 'orderid' => $paynetOrderId];
        $data['control'] = $this->signStatusRequest($data, $login, self::readControlKey($cfg('payment_payneteasy_control_key')));
        $response = $this->paynetApi->status(
            $data,
            $cfg('payment_payneteasy_payment_method'),
            $testMode,
            $testMode == true ? $cfg('payment_payneteasy_sandbox_url') : $cfg('payment_payneteasy_live_url'),
            $cfg('payment_payneteasy_endpoint_id')
        );
        if (trim((string) ($response['merchant-order-id'] ?? '')) === (string) $order->getId()
            && trim((string) ($response['paynet-order-id'] ?? '')) === $paynetOrderId) {
            $connection->update($table, ['paynet_order_id' => $paynetOrderId], ['id = ?' => (int) $marker]);
            // The sale has its id now: the result is not unknown any more
            $payment = $order->getPayment();
            // The additional information is read first: it is loaded on the first read
            $payment->getAdditionalInformation();
            $payment->unsAdditionalInformation('payneteasy_unknown_result');
            $payment->save();
        }
    }

    /**
     * Gateway ids of the payment attempts of the order, newest first.
     *
     * @param Order $order Order object
     * @return string[]
     */
    public function getPaymentAttempts($order)
    {
        $_resources = \Magento\Framework\App\ObjectManager::getInstance()
            ->get('Magento\Framework\App\ResourceConnection');
        $connection= $_resources->getConnection();
        $tableName = $_resources->getTableName('payneteasy_payments');

        return array_map('strval', $connection->fetchCol(
            'SELECT paynet_order_id FROM ' . $tableName . ' WHERE merchant_order_id = ? ORDER BY id DESC LIMIT ' . self::MAX_ATTEMPTS,
            [(int)$order->getId()]
        ));
    }

    /**
     * Payment attempts of one order that are asked for their status
     */
    const MAX_ATTEMPTS = 5;

    /**
     * getPaymentStatus() method requests the payment status from the PaynetApi
     * for a specific order and returns it, throwing an exception if no status is received.
     *
     * @param Order $order Order object
     * @return string Returns payment status string.
     * @throws LocalizedException Throws exception when no information about payment status.
     */
    public function getPaymentStatus($order)
    {
        $orderId = $order->getId();
        $storeId = $order->getStoreId();
        $this->setPaynetApi($this->_scopeConfig, $storeId);
        $payment_payneteasy_merchant_login = $this->_scopeConfig->getValue(
            self::PAYMENT_METHOD_PAYNETEASY_XML_PATH . 'payment_payneteasy_merchant_login',
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE, $storeId
        );
        $payment_payneteasy_endpoint_id = $this->_scopeConfig->getValue(
            self::PAYMENT_METHOD_PAYNETEASY_XML_PATH . 'payment_payneteasy_endpoint_id',
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE, $storeId
        );
        $payment_payneteasy_test_mode = $this->_scopeConfig->getValue(
            self::PAYMENT_METHOD_PAYNETEASY_XML_PATH . 'payment_payneteasy_test_mode',
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE, $storeId
        );
        $payment_payneteasy_payment_method = $this->_scopeConfig->getValue(
            self::PAYMENT_METHOD_PAYNETEASY_XML_PATH . 'payment_payneteasy_payment_method',
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE, $storeId
        );
        $payment_payneteasy_control_key = self::readControlKey($this->_scopeConfig->getValue(
            self::PAYMENT_METHOD_PAYNETEASY_XML_PATH . 'payment_payneteasy_control_key',
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE, $storeId
        ));
        $action_url = $this->_scopeConfig->getValue(
            self::PAYMENT_METHOD_PAYNETEASY_XML_PATH . 'payment_payneteasy_live_url',
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE, $storeId
        );

        if ($payment_payneteasy_test_mode == true)
            $action_url = $this->_scopeConfig->getValue(
                self::PAYMENT_METHOD_PAYNETEASY_XML_PATH . 'payment_payneteasy_sandbox_url',
                \Magento\Store\Model\ScopeInterface::SCOPE_STORE, $storeId
            );

        // An order may have several payment attempts. They are asked newest first:
        // an approved attempt wins, then a processing one, otherwise the latest.
        $latest = null;
        $processing = null;
        $unknown = false;

        foreach ($this->getPaymentAttempts($order) as $paynet_order_id) {
            // A card sale without an answer: there is no gateway id to ask about
            if ($paynet_order_id === '0') {
                $unknown = true;
                continue;
            }

            $data = [
                'login' => $payment_payneteasy_merchant_login,
                'client_orderid' => (string)$orderId,
                'orderid' => $paynet_order_id,
            ];

            $data['control'] = $this->signStatusRequest($data, $payment_payneteasy_merchant_login, $payment_payneteasy_control_key);

            $response = $this->paynetApi->status($data, $payment_payneteasy_payment_method, $payment_payneteasy_test_mode, $action_url, $payment_payneteasy_endpoint_id);

            $this->paynetEasyLogger->log($this, 'debug', __FUNCTION__ . ' > getOrderInfo', [
                'arguments' => [
                    'orderId' => $paynet_order_id,
                    'client_orderid' => $orderId,
                    'status' => $response['status'] ?? ''
                ],
                'response' => self::logFields($response)
            ]);

            if (!isset($response['status'])) {
                $unknown = true;
                continue;
            }

            // The gateway answers for any id: an answer about another payment or order is not used
            // (an answer without these fields is not used either)
            if (trim((string) ($response['paynet-order-id'] ?? '')) !== (string) $paynet_order_id
                || trim((string) ($response['merchant-order-id'] ?? '')) !== (string) $orderId) {
                $unknown = true;
                continue;
            }

            // The attempt this answer belongs to
            $response['attempt-paynet-order-id'] = $paynet_order_id;

            if (trim($response['status']) == 'approved') {
                if ($this->isAmountAndCurrencyOfOrder($response, $order)) {
                    return $response;
                }

                // An approval for another amount or currency does not pay the order
                $this->paynetEasyLogger->log($this, 'error', __FUNCTION__ . ' > approved answer does not match the order amount or currency; order id: ' . $orderId);
                $unknown = true;
                continue;
            }

            if ($processing === null && trim($response['status']) == 'processing') {
                $processing = $response;
            }

            if ($latest === null) {
                $latest = $response;
            }
        }

        if ($processing !== null) {
            return $processing;
        }

        // An attempt that did not tell its status may be the paid one
        if ($latest === null || $unknown) {
            throw new LocalizedException(__('No information about payment status.'));
        }

        return $latest;
    }

    private function signStatusRequest($requestFields, $login, $merchantControl)
    {
        $base = '';
        $base .= $login;
        $base .= $requestFields['client_orderid'];
        $base .= $requestFields['orderid'];

        return $this->signString($base, $merchantControl);
    }

    /**
     * True if the amount and the currency of the gateway answer are the amount
     * and the currency of the order. A missing field does not match.
     *
     * @param array $response Gateway answer
     * @param Order $order Order object
     * @return bool
     */
    private function isAmountAndCurrencyOfOrder($response, $order)
    {
        if (!isset($response['amount'], $response['currency'])) {
            return false;
        }

        $orderCurrency = strtoupper(trim((string) $order->getOrderCurrencyCode()));
        $answerCurrency = strtoupper(trim((string) $response['currency']));
        if ($orderCurrency === '' || $orderCurrency !== $answerCurrency) {
            return false;
        }

        if (!is_numeric(trim((string) $response['amount']))) {
            return false;
        }

        // Amounts are compared in cents
        return (int) round((float) $response['amount'] * 100) === (int) round((float) $order->getGrandTotal() * 100);
    }


    /**
     * isAvailable() method checks if the payment method is available for use
     * based on whether or not it is active in the configuration.
     *
     * @param CartInterface|null $quote Cart quote object
     * @return bool Returns true if the payment method is active, otherwise false.
     */
    public function isAvailable(?CartInterface $quote = null): bool
    {
        // Called when the checkout lists the payment methods
        $this->removeExpiredCardData();

        if (!$this->isActive($quote ? $quote->getStoreId() : null)) {
            return false;
        }
        return true;
    }


    /**
     * getInstructions() method fetches the instruction text configured for the payment method.
     *
     * @return string Returns instruction text string.
     */
    public function getInstructions()
    {
        $instructions = $this->getConfigData('instructions');
        return !empty($instructions) ? trim($instructions) : '';
    }

    public function isDirectMethod()
    {
        return $this->getConfigData('payment_payneteasy_payment_method');
    }

    public function isTestMode()
    {
        return $this->getConfigData('payment_payneteasy_test_mode');
    }

    /**
     * Removes card fields saved with the order payment.
     *
     * @param \Magento\Payment\Model\InfoInterface $payment
     * @return void
     */
    private function forgetCardData($payment)
    {
        $additionalData = (array) $payment->getAdditionalInformation('additional_data');
        foreach (self::CARD_FIELDS as $key) {
            unset($additionalData[$key]);
        }
        $payment->setAdditionalInformation('additional_data', $additionalData);
        $payment->save();
    }

    /**
     * Card fields of the checkout form
     */
    const CARD_FIELDS = ['credit_card_number', 'card_printed_name', 'expire_month', 'expire_year', 'cvv2'];

    /**
     * Seconds the card data may wait in the checkout session for the sale request
     */
    const CARD_TTL = 900;

    /**
     * @return \Magento\Framework\Encryption\EncryptorInterface
     */
    private function getEncryptor()
    {
        return \Magento\Framework\App\ObjectManager::getInstance()
            ->get(\Magento\Framework\Encryption\EncryptorInterface::class);
    }

    public function assignData(\Magento\Framework\DataObject $data)
    {
        parent::assignData($data);

        $info = $data->getData();

        // The card data is not saved with the payment: it is kept in the checkout
        // session only until the sale request is sent to the gateway.
        $card_data = [];
        if (isset($info['additional_data']) && is_array($info['additional_data'])) {
            foreach (self::CARD_FIELDS as $key) {
                if (array_key_exists($key, $info['additional_data'])) {
                    $card_data[$key] = (string)$info['additional_data'][$key];
                    unset($info['additional_data'][$key]);
                }
            }
        }

        if ($card_data) {
            // Encrypted and short-lived: an abandoned checkout does not keep a usable card
            $this->_checkoutSession->setPaynetEasyCardData([
                'data' => $this->getEncryptor()->encrypt(json_encode($card_data)),
                'expires' => time() + self::CARD_TTL,
            ]);
        }

        $this->getInfoInstance()->setAdditionalInformation($info);

        return $this;
    }

    /**
     * Takes the card data from the checkout session and removes it there.
     *
     * @return array
     */
    private function takeCardData()
    {
        $stored = (array)$this->_checkoutSession->getPaynetEasyCardData();
        $this->_checkoutSession->unsPaynetEasyCardData();

        $card_data = [];
        if ($this->isCardDataValid($stored)) {
            $card_data = (array)json_decode((string)$this->getEncryptor()->decrypt((string)$stored['data']), true);
        }

        $result = [];
        foreach (self::CARD_FIELDS as $key) {
            $result[$key] = isset($card_data[$key]) ? (string)$card_data[$key] : '';
        }

        return $result;
    }

    /**
     * Removes card data from the checkout session when it is older than CARD_TTL seconds.
     *
     * @return void
     */
    private function removeExpiredCardData()
    {
        $stored = $this->_checkoutSession->getPaynetEasyCardData();
        if ($stored !== null && !$this->isCardDataValid((array)$stored)) {
            $this->_checkoutSession->unsPaynetEasyCardData();
        }
    }

    /**
     * @param array $stored Card data from the checkout session
     * @return bool
     */
    private function isCardDataValid(array $stored)
    {
        return isset($stored['data'], $stored['expires']) && (int)$stored['expires'] >= time();
    }
}
