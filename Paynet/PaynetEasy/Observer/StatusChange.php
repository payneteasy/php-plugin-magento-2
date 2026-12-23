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

    /**
     * Transient mark of an order whose refund is sent once its save is committed
     * (not a column: it is not saved with the order).
     */
    private const REFUND_DUE = 'payneteasy_refund_due';

    /**
     * On the save of an order (sales_order_save_after) the module only notes that its refund
     * is due; the refund request is sent after the save is committed
     * (sales_order_save_commit_after). The request does not run inside the transaction of the
     * order, and a rollback of that transaction can not lose the record of a sent refund.
     */
    public function execute(Observer $observer)
    {
        try {
            $order = $observer->getEvent()->getOrder();
            if (!$order instanceof \Magento\Sales\Model\Order) {
                return;
            }

            if ($observer->getEvent()->getName() === 'sales_order_save_commit_after') {
                if ($order->getData(self::REFUND_DUE)) {
                    $order->unsetData(self::REFUND_DUE);
                    $this->sendRefund($order);
                }

                return;
            }

            // Evaluated on every save: a later save in the same transaction may change the status again
            if ($this->isRefundDue($order)) {
                $order->setData(self::REFUND_DUE, 1);
            } else {
                $order->unsetData(self::REFUND_DUE);
            }
        } catch (\Throwable $e) {
            // The save of the order is not broken by the refund; the merchant sees no refund note
            try {
                $this->paynetEasyLogger->log($this, 'error', __FUNCTION__ . ' > refund not handled: ' . $e->getMessage());
            } catch (\Throwable $logError) {
                // Nothing more can be done here
            }
        }
    }

    /**
     * Settings of the store of the order used by the refund.
     *
     * @param \Magento\Sales\Model\Order $order
     * @return array
     */
    private function getSettings($order)
    {
        $storeId = $order->getStoreId();
        $value = function ($field) use ($storeId) {
            return $this->_scopeConfig->getValue(
                self::PAYMENT_METHOD_PAYNETEASY_XML_PATH . 'payment_payneteasy_' . $field,
                \Magento\Store\Model\ScopeInterface::SCOPE_STORE, $storeId
            );
        };

        $testMode = $value('test_mode');

        return [
            'test_mode' => $testMode,
            'endpoint_id' => $value('endpoint_id'),
            'payment_method' => $value('payment_method'),
            'control_key' => PaynetEasy::readControlKey($value('control_key')),
            'cancel_status' => (string) $value('cancel_status'),
            'paid_status' => (string) $value('transaction_end_status'),
            'merchant_login' => $value('merchant_login'),
            'action_url' => $testMode == true ? $value('sandbox_url') : $value('live_url'),
        ];
    }

    /**
     * True if the order of this method has just been moved to the status chosen for the
     * refund and no refund request was sent for it yet.
     *
     * @param \Magento\Sales\Model\Order $order
     * @return bool
     */
    private function isRefundDue($order)
    {
        $payment = $order->getPayment();
        // Orders of other payment methods are not touched, whatever the method of the order is
        if (!$payment || $payment->getMethod() !== PaynetEasy::PAYMENT_METHOD_PAYNETEASY_CODE) {
            return false;
        }

        $settings = $this->getSettings($order);

        // The refund is sent when the order is moved to the status chosen for it.
        // The status of a paid order is never that status: a paid order would be
        // refunded as soon as it is saved.
        $paidStatus = $settings['paid_status'];
        $refundStatus = $settings['cancel_status'];
        // A paid order gets the status complete when no other status is chosen for it
        if ($paidStatus === '') {
            $paidStatus = 'complete';
        }

        return $refundStatus !== '' && $refundStatus !== $paidStatus
            && !in_array($refundStatus, ['pending', 'pending_payment', 'processing'], true)
            && (string) $order->getStatus() === $refundStatus && $order->dataHasChangedFor('status')
            && $payment->getMethodInstance()->getCode() == PaynetEasy::PAYMENT_METHOD_PAYNETEASY_CODE
            && !$payment->getAdditionalInformation('payneteasy_return_sent');
    }

    /**
     * Sends the refund request of a committed order and tells the merchant what happened
     * to the money.
     *
     * @param \Magento\Sales\Model\Order $order
     * @return void
     */
    private function sendRefund($order)
    {
        $payment = $order->getPayment();
        $settings = $this->getSettings($order);
        // Checked again: the order as committed, and a refund sent meanwhile
        if (!$payment || $payment->getMethod() !== PaynetEasy::PAYMENT_METHOD_PAYNETEASY_CODE
            || (string) $order->getStatus() !== $settings['cancel_status']
            || $payment->getAdditionalInformation('payneteasy_return_sent')
        ) {
            return;
        }

        // The settings of the store of the order
        $this->setPaynetApi($this->_scopeConfig, $order->getStoreId());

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
            'login' => $settings['merchant_login'],
            'client_orderid' => (string) $order->getId(),
            'orderid' => $paynet_order_id,
            'amount' => number_format($amount, 2, '.', ''),
            'currency' => (string) $order->getOrderCurrencyCode(),
            'comment' => 'Order cancel'
        ];

        $data['control'] = $this->signReturnRequest($data, $settings['merchant_login'], $settings['control_key']);

        // Send the return request once per order, not on every save. The mark is saved
        // (committed) before the request leaves.
        $payment->setAdditionalInformation('payneteasy_return_sent', 1);
        $payment->save();

        $notSent = false;
        $noAnswer = false;
        try {
            $responceReturn = $this->paynetApi->return(
                $data,
                $settings['payment_method'],
                $settings['test_mode'],
                $settings['action_url'],
                $settings['endpoint_id']
            );
        } catch (\Paynet\PaynetEasy\Gateway\Http\Client\RequestNotSentException $e) {
            // The request never left: nothing was refunded, it can be sent again
            $notSent = true;
            $responceReturn = ['type' => 'error', 'error-message' => $e->getMessage()];
        } catch (\Throwable $e) {
            // The request left and there is no answer: the refund may be made.
            // The mark stays: the refund is not sent again.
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
                    'login' => $settings['merchant_login'],
                    'client_orderid' => (string) $order->getId(),
                    'orderid' => $paynet_order_id,
                ];
                $statusData['control'] = $this->signString($statusData['login'] . $statusData['client_orderid'] . $statusData['orderid'], $settings['control_key']);
                try {
                    $state = $this->paynetApi->status($statusData, $settings['payment_method'], $settings['test_mode'], $settings['action_url'], $settings['endpoint_id']);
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

        // The request was not sent, or the gateway answered it with a refusal (or declined the
        // refund): nothing was refunded, the mark is cleared so that the merchant can repeat it.
        // A request without an answer keeps the mark even if the status shows a decline later:
        // the refund is not sent again without a check in the merchant interface.
        $cleared = false;
        if ($refused && !$noAnswer) {
            try {
                $payment->unsAdditionalInformation('payneteasy_return_sent');
                $payment->save();
                $cleared = true;
            } catch (\Throwable $clearError) {
                // The note below tells the merchant
            }
        }

        // Tell the merchant what happened to the money
        // (the note is saved on its own: the order itself is not saved again)
        if ($notSent) {
            $note = $cleared
                ? __('PaynetEasy refund of %1 %2 was not sent (no connection to the gateway): nothing was refunded, the order can be moved to the status again.', $data['amount'], $data['currency'])
                : __('PaynetEasy refund of %1 %2 was not sent (no connection to the gateway): nothing was refunded.', $data['amount'], $data['currency']);
        } elseif ($noAnswer) {
            // No answer to the request: the refund may have been made, whatever the status
            // requests showed later (the refund is never sent again by itself)
            $note = __('PaynetEasy: no answer to the refund request of %1 %2. The refund may have been made: check it in the PaynetEasy merchant interface before repeating.', $data['amount'], $data['currency']);
        } elseif ($refused) {
            $note = $cleared
                ? __('PaynetEasy refused the refund of %1 %2: %3. Nothing was refunded: the order can be moved to the status again to repeat the refund.', $data['amount'], $data['currency'], trim((string) ($responceReturn['error-message'] ?? 'unknown error')))
                : __('PaynetEasy refused the refund of %1 %2: %3', $data['amount'], $data['currency'], trim((string) ($responceReturn['error-message'] ?? 'unknown error')));
        } else {
            $note = __('PaynetEasy refund of %1 %2 requested.', $data['amount'], $data['currency']);
        }
        try {
            $order->addCommentToStatusHistory($note)->save();
        } catch (\Throwable $noteError) {
            $this->paynetEasyLogger->log($this, 'error', __FUNCTION__ . ' > the refund note was not saved; order id: ' . $order->getId());
        }

        // Only the fields of the answer that say what happened
        $this->paynetEasyLogger->log($this, 'debug', __FUNCTION__ . ' > ', [
            'arguments' => [
                'orderId' => $order->getId(),
                'responceReturn' => json_encode(PaynetEasy::logFields($responceReturn))
            ],
        ]);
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