<?php

namespace Paynet\PaynetEasy\Observer;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Message\ManagerInterface;
use Paynet\PaynetEasy\Helper\PaynetEasyLogger;
use Paynet\PaynetEasy\Model\PaynetEasy;
use Paynet\PaynetEasy\Gateway\Http\Client\PaynetApi;

class StatusChange implements ObserverInterface
{
    /**
     * @var ObjectManagerInterface
     */
    protected $_objectManager;
    protected $messageManager;
    protected $paynetEasyLogger;
    protected $_scopeConfig;
    protected $paynetApi;
    public const PAYMENT_METHOD_PAYNETEASY_CODE = 'paynet_payneteasy';
    public const PAYMENT_METHOD_PAYNETEASY_XML_PATH = 'payment/paynet_payneteasy/';
    /**
     * @param \Magento\Framework\ObjectManagerInterface $objectManager
     */
    public function __construct(
        \Magento\Framework\ObjectManagerInterface $objectManager,
        \Magento\Quote\Model\QuoteFactory $quoteFactory,
        \Magento\Sales\Model\Order $order,
        ManagerInterface $messageManager,
        PaynetEasyLogger $paynetEasyLogger,
        ScopeConfigInterface $scopeConfig
    )
    {
        $this->_objectManager = $objectManager;
        $this->messageManager = $messageManager;
        $this->paynetEasyLogger = $paynetEasyLogger;
        $this->_scopeConfig = $scopeConfig;
        $this->setPaynetApi($scopeConfig);
    }

    protected function setPaynetApi($scopeConfig, $storeId = null)
    {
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
        $arFieldsData['control_key'] = \Paynet\PaynetEasy\Model\PaynetEasy::readControlKey($arFieldsData['control_key']);

        $this->paynetApi = new PaynetApi(
            $arFieldsData['merchant_login'],
            $arFieldsData['control_key'],
            $arFieldsData['endpoint_id'],
            $arFieldsData['payment_method'],
            $arFieldsData['test_mode']
        );
    }

    public function execute(Observer $observer)
    {
        $order = $observer->getEvent()->getOrder();
        if (!$order instanceof \Magento\Framework\Model\AbstractModel) {
            return;
        }
        // The settings of the store of the order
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

        $payment_payneteasy_control_key = \Paynet\PaynetEasy\Model\PaynetEasy::readControlKey($this->_scopeConfig->getValue(
            self::PAYMENT_METHOD_PAYNETEASY_XML_PATH . 'payment_payneteasy_control_key',
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE, $storeId
        ));

        $payment_payneteasy_cancel_status = $this->_scopeConfig->getValue(
            self::PAYMENT_METHOD_PAYNETEASY_XML_PATH . 'payment_payneteasy_cancel_status',
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE, $storeId
        );

        $payment_payneteasy_merchant_login = $this->_scopeConfig->getValue(
            self::PAYMENT_METHOD_PAYNETEASY_XML_PATH . 'payment_payneteasy_merchant_login',
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE, $storeId
        );

        $action_url = $this->_scopeConfig->getValue(
            self::PAYMENT_METHOD_PAYNETEASY_XML_PATH . 'payment_payneteasy_live_url',
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE, $storeId
        );

        if ($payment_payneteasy_test_mode == true)
            $action_url = $this->_scopeConfig->getValue(
                self::PAYMENT_METHOD_PAYNETEASY_XML_PATH . 'payment_payneteasy_sandbox_url',
                \Magento\Store\Model\ScopeInterface::SCOPE_STORE, $storeId
            );

        if ($order instanceof \Magento\Framework\Model\AbstractModel) {
            $payment = $order->getPayment();
            // Orders of other payment methods are not touched, whatever the method of the order is
            if (!$payment || $payment->getMethod() !== PaynetEasy::PAYMENT_METHOD_PAYNETEASY_CODE) {
                return;
            }
            $payneteasy = $payment->getMethodInstance();

            // The refund is sent when the order is moved to the status chosen for it.
            // The status of a paid order is never that status: a paid order would be
            // refunded as soon as it is saved.
            $paidStatus = (string) $this->_scopeConfig->getValue(
                self::PAYMENT_METHOD_PAYNETEASY_XML_PATH . 'payment_payneteasy_transaction_end_status',
                \Magento\Store\Model\ScopeInterface::SCOPE_STORE, $storeId
            );
            $refundStatus = (string) $payment_payneteasy_cancel_status;
            // A paid order gets the status complete when no other status is chosen for it
            if ($paidStatus === '') {
                $paidStatus = 'complete';
            }
            if ($refundStatus !== '' && $refundStatus !== $paidStatus
                && !in_array($refundStatus, ['pending', 'pending_payment', 'processing'], true)
                && (string) $order->getStatus() === $refundStatus && $order->dataHasChangedFor('status')
                && $payneteasy->getCode() == PaynetEasy::PAYMENT_METHOD_PAYNETEASY_CODE
                && !$payment->getAdditionalInformation('payneteasy_return_sent')) {

                $_resources = \Magento\Framework\App\ObjectManager::getInstance()
                    ->get('Magento\Framework\App\ResourceConnection');
                $connection= $_resources->getConnection();
                // The refund goes to the attempt the order was paid with;
                // orders paid before this was remembered use their latest attempt
                $paynet_order_id = (string) $payment->getAdditionalInformation('payneteasy_paid_order_id');
                if ($paynet_order_id === '') {
                    $paynet_order_id = (string) $connection->fetchOne('SELECT paynet_order_id FROM ' . $_resources->getTableName('payneteasy_payments') . ' WHERE merchant_order_id = ? AND paynet_order_id > 0 ORDER BY id DESC LIMIT 1', [(int) $order->getId()]);
                }

                // Refund what the customer paid, in the order currency (as charged)
                $amount = (float) $order->getTotalPaid() - (float) $order->getTotalRefunded();
                if ($paynet_order_id === '' || $amount <= 0) {
                    return;
                }

                $data = [
                    'login' => $payment_payneteasy_merchant_login,
                    'client_orderid' => (string) $order->getId(),
                    'orderid' => $paynet_order_id,
                    'amount' => number_format($amount, 2, '.', ''),
                    'currency' => (string) $order->getOrderCurrencyCode(),
                    'comment' => 'Order cancel'
                ];

                $data['control'] = $this->signReturnRequest($data, $payment_payneteasy_merchant_login, $payment_payneteasy_control_key);

                // Send the return request once per order, not on every save.
                $payment->setAdditionalInformation('payneteasy_return_sent', 1);
                $payment->save();

                $notSent = false;
                $noAnswer = false;
                try {
                    $responceReturn = $this->paynetApi->return(
                        $data,
                        $payment_payneteasy_payment_method,
                        $payment_payneteasy_test_mode,
                        $action_url,
                        $payment_payneteasy_endpoint_id
                    );
                } catch (\Paynet\PaynetEasy\Gateway\Http\Client\RequestNotSentException $e) {
                    // The request never left: nothing was refunded, it can be sent again
                    $notSent = true;
                    $responceReturn = ['type' => 'error', 'error-message' => $e->getMessage()];
                    try {
                        $payment->unsAdditionalInformation('payneteasy_return_sent');
                        $payment->save();
                    } catch (\Throwable $clearError) {
                        // The note below tells the merchant
                    }
                } catch (\Throwable $e) {
                    // The request left and there is no answer: the refund may be made
                    $noAnswer = true;
                    $responceReturn = [];
                }

                $refused = $notSent
                    || in_array(trim((string) ($responceReturn['type'] ?? '')), ['error', 'validation-error'], true)
                    || trim((string) ($responceReturn['status'] ?? '')) === 'error';

                if (!$refused) {
                    // The refund is processed asynchronously: wait briefly for the final answer
                    for ($i = 0; $i < 5; $i++) {
                        $statusData = [
                            'login' => $payment_payneteasy_merchant_login,
                            'client_orderid' => (string) $order->getId(),
                            'orderid' => $paynet_order_id,
                        ];
                        $statusData['control'] = $this->signString($statusData['login'] . $statusData['client_orderid'] . $statusData['orderid'], $payment_payneteasy_control_key);
                        try {
                            $state = $this->paynetApi->status($statusData, $payment_payneteasy_payment_method, $payment_payneteasy_test_mode, $action_url, $payment_payneteasy_endpoint_id);
                        } catch (\Throwable $e) {
                            break;
                        }
                        $final = trim((string) ($state['status'] ?? ''));
                        if (in_array($final, ['declined', 'error', 'filtered'], true)) {
                            $refused = true;
                            $responceReturn = $state;
                            break;
                        }
                        if ($final !== 'processing') {
                            break;
                        }
                        sleep(1);
                    }
                }

                // Tell the merchant what happened to the money
                // (saved on its own: the order itself is being saved right now)
                if ($notSent) {
                    $note = __('PaynetEasy refund of %1 %2 was not sent (no connection to the gateway): nothing was refunded, the order can be moved to the status again.', $data['amount'], $data['currency']);
                } elseif ($refused) {
                    $note = __('PaynetEasy refused the refund of %1 %2: %3', $data['amount'], $data['currency'], trim((string) ($responceReturn['error-message'] ?? 'unknown error')));
                } elseif ($noAnswer) {
                    $note = __('PaynetEasy: no answer to the refund request of %1 %2. The refund may have been made: check it in the PaynetEasy merchant interface before repeating.', $data['amount'], $data['currency']);
                } else {
                    $note = __('PaynetEasy refund of %1 %2 requested.', $data['amount'], $data['currency']);
                }
                $order->addCommentToStatusHistory($note)->save();

                $this->paynetEasyLogger->log($this, 'debug', __FUNCTION__ . ' > ', [
                    'arguments' => [
                        'orderId' => $order->getId(),
                        'responceReturn' => json_encode($responceReturn)
                    ],
                ]);
            }
        }
    }

    private function signString($s, $merchantControl)
    {
        return sha1($s . $merchantControl);
    }

    private function signReturnRequest($requestFields, $login, $merchantControl)
    {
        return $this->signString(
            $login . $requestFields['client_orderid'] . $requestFields['orderid'] . (int) round($requestFields['amount'] * 100) . $requestFields['currency'],
            $merchantControl
        );
    }

    private function signPaymentRequest($requestFields, $endpointId, $merchantControl)
    {
        $base = '';
        $base .= $endpointId;
        $base .= $requestFields['client_orderid'];
        $base .= (int) round((float) $requestFields['amount'] * 100);
        $base .= $requestFields['email'];

        return $this->signString($base, $merchantControl);
    }
}