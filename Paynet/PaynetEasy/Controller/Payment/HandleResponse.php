<?php
namespace Paynet\PaynetEasy\Controller\Payment;

use Exception,
    Magento\Framework\App\Action\Action,
    Magento\Framework\App\Action\Context,
    Magento\Framework\App\Config\ScopeConfigInterface,
    Magento\Sales\Model\Order\Payment\Transaction\BuilderInterface as TransactionBuilder,
    Magento\Customer\Model\Session as CustomerSession,
    Magento\Checkout\Model\Session as CheckoutSession,
    Magento\Sales\Api\OrderRepositoryInterface,
    Magento\Framework\Exception\LocalizedException,
    Magento\Sales\Model\Order\Payment\Transaction,
    Magento\Sales\Model\Order,
    Paynet\PaynetEasy\Model\PaynetEasy,
    Paynet\PaynetEasy\Model\OrderLock,
    Paynet\PaynetEasy\Helper\PaynetEasyLogger,
    Magento\Framework\Controller\ResultFactory,
    Magento\Framework\App\CsrfAwareActionInterface,
    Magento\Framework\App\Request\InvalidRequestException,
    Magento\Framework\App\RequestInterface;


/**
 * Class HandleResponse
 *
 * This class is used to handle the response from the Paynet payment system.
 * After a customer makes a payment, the payment system redirects the customer to this controller.
 * This controller fetches the order based on the request or the checkout session and checks the payment status.
 * If the payment is successful, it updates the order status, creates a transaction and redirects the customer to the order view page.
 * If the payment fails, it redirects the customer back to the checkout page and displays an error message.
 *
 * @package Paynet\PaynetEasy\Controller\Payment
 */
class HandleResponse extends Action implements CsrfAwareActionInterface
{
    /**
     * The gateway returns the customer with a POST from its own site, which has
     * no form key. The request data is not trusted: the payment status is
     * always requested from the gateway.
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }


    /**
     * @var ScopeConfigInterface
     */
    protected $scopeConfig;
    
    /**
     * @var TransactionBuilder
     */
    protected $transactionBuilder;
    
    /**
     * @var OrderRepositoryInterface
     */
    protected $orderRepository;
    
    /**
     * @var CustomerSession
     */
    protected $customerSession;

    /**
     * @var PaynetEasyLogger
     */
    protected $paynetEasyLogger;

    /**
     * @var CheckoutSession
     */
    protected $checkoutSession;
    

    /**
     * HandleResponse constructor.
     *
     * @param Context $context
     * @param ScopeConfigInterface $scopeConfig
     * @param TransactionBuilder $transactionBuilder
     * @param OrderRepositoryInterface $orderRepository
     * @param CustomerSession $customerSession
     * @param PaynetEasyLogger $paynetEasyLogger
     */
    public function __construct(
        Context $context,
        ScopeConfigInterface $scopeConfig,
        TransactionBuilder $transactionBuilder,
        OrderRepositoryInterface $orderRepository,
        CustomerSession $customerSession,
        PaynetEasyLogger $paynetEasyLogger,
        CheckoutSession $checkoutSession
    ) {
        parent::__construct($context);
        
        $this->scopeConfig = $scopeConfig;
        $this->transactionBuilder = $transactionBuilder;
        $this->orderRepository = $orderRepository;
        $this->customerSession = $customerSession;
        $this->checkoutSession = $checkoutSession;
        $this->paynetEasyLogger = $paynetEasyLogger;
    }


    /**
     * Main execution method.
     *
     * This method is responsible for handling the response from the Paynet payment system.
     * It fetches the order, checks the payment status, updates the order status, creates a transaction and redirects
     * the customer to the correct page based on the outcome of the payment.
     *
     * @return \Magento\Framework\Controller\Result\Redirect|\Magento\Framework\View\Result\Page
     */
    public function execute()
    {
        // Get order ID from request params, or from session
        $orderId = $this->getRequest()->getParam('orderId');
        if (!$orderId)
            $orderId = $this->getRequest()->getParam('client_orderid');

        // The result is shown only to the customer of the order. Anyone else
        // (the gateway callback too) gets the same answer for every order.
        $isCustomer = false;
        $result = null;

        $orderLock = $this->_objectManager->get(OrderLock::class);
        $locked = false;
        $signedCallback = false;
        $finalAnswer = false;
        // The gateway declined this payment: only then the customer may pay again
        $declined = false;
        // A message of the shop meant for the customer (not a technical text)
        $customerText = null;
        $order = null;
        $payment = null;

        try {
            if (empty($orderId) || !is_scalar($orderId) || !ctype_digit((string) $orderId)) {
                $orderId = '';
                throw new LocalizedException(__('Order ID not found.'));
            }

            // Load the order (read only: the lock is taken after the checks of the visitor)
            $order = $this->orderRepository->get($orderId);
            if (!$order->getId()) {
                throw new LocalizedException(__('This order does not exist.'));
            }

            /**
             * @var PaynetEasy
             */
            $payment = $order->getPayment();
            $payneteasy = $payment->getMethodInstance();
            if ($payneteasy->getCode() !== PaynetEasy::PAYMENT_METHOD_PAYNETEASY_CODE) {
                throw new LocalizedException(__('Unknown payment method.'));
            }

            $isCustomer = $this->isCustomerOfOrder($order, $payneteasy);
            $signedCallback = !$isCustomer && $payneteasy->isSignedCallback($order, $this->getRequest()->getParams());

            // Anyone can open this address: a request that is neither from the customer of the
            // order nor a signed gateway notification does not wait for the lock of the order and
            // does not ask the gateway, so it can not use up the status requests of the order.
            // It is told nothing about the order anyway.
            if (!$isCustomer && !$signedCallback) {
                $outsider = $this->resultRedirectFactory->create();
                $outsider->setPath('');

                return $outsider;
            }

            // The customer return and the callback may come together:
            // they are handled one after another
            $locked = $orderLock->lock($orderId);

            // The order is read again under the lock
            $order = $this->orderRepository->get($orderId);
            $payment = $order->getPayment();
            $payneteasy = $payment->getMethodInstance();

            // A signed notification may bring the gateway id of a card sale whose answer was lost;
            // for the customer the gateway is asked for such a sale by the order number
            if ($locked) {
                try {
                    $payneteasy->adoptCallbackAttempt($order, $this->getRequest()->getParams());
                } catch (\Throwable $adoptError) {
                    // The status of the order is asked below with what the order has
                    $this->paynetEasyLogger->log($this, 'error', __FUNCTION__ . ' > the id of the notification was not taken; order id: ' . $orderId);
                }
                if ($isCustomer && !$signedCallback && $payneteasy->hasLostSaleMark($order) && $orderLock->allowStatusRequest($orderId)
                    && $payneteasy->resolveLostSale($order) && !$payneteasy->getPaymentAttempts($order)) {
                    // The gateway has no sale of the only attempt: the payment did not start. The order
                    // is cancelled and the cart restored as after a refusal, the customer may pay again
                    $this->cancelUnpaidOrder($order);
                    $this->messageManager->addErrorMessage(__('The payment could not be started. Please try again or use another payment method.'));

                    return $this->resultRedirectFactory->create()->setPath('checkout/cart');
                }
            }

            $alreadyPaid = (float) $order->getTotalPaid() >= (float) $order->getGrandTotal() - 0.0001;

            if ($alreadyPaid) {
                // A paid order needs no request to the gateway
                $response = ['status' => 'approved'];
            } elseif ($payment->getAdditionalInformation('payneteasy_paid_after_cancel')) {
                // Already noted for the merchant: a final answer, the same text for the customer
                $finalAnswer = true;
                $customerText = __('The order was canceled before the payment was received. Please contact the store.');
                throw new LocalizedException($customerText);
            } elseif (!$locked) {
                // Another request holds the order (a sale that waits for its answer, or a
                // notification): a signed gateway notification is answered with an error, so the
                // gateway repeats it; the others are asked later
                if ($signedCallback) {
                    $busy = $this->resultFactory->create(ResultFactory::TYPE_RAW);
                    $busy->setHttpResponseCode(503);
                    $busy->setContents('BUSY');

                    return $busy;
                }
                $response = ['status' => 'processing'];
            } elseif (!$orderLock->allowStatusRequest($orderId)) {
                // Too many requests for this order: the gateway is asked later. A signed gateway
                // notification is answered with an error, so the gateway repeats it.
                if ($signedCallback) {
                    $busy = $this->resultFactory->create(ResultFactory::TYPE_RAW);
                    $busy->setHttpResponseCode(503);
                    $busy->setContents('BUSY');

                    return $busy;
                }
                $response = ['status' => 'processing'];
            } else {
                $response = $payneteasy->getPaymentStatus($order);
            }

            $status = trim((string) $response['status']);

            $this->paynetEasyLogger->log($this, 'debug', __FUNCTION__ . ' > execute', [
                'arguments' => [
                    'orderId' => $orderId,
                    'status' => $status
                ],
            ]);

            // A gateway notification reports a final result: while the status of the payment at the
            // gateway is not final yet, it is answered with an error, so the gateway repeats it
            if ($signedCallback && !in_array($status, ['approved', 'declined', 'error', 'filtered', 'reversed'], true)) {
                throw new LocalizedException(__('Payment status is not final yet.'));
            }

            if ($status === 'reversed') {
                // The money of the payment was returned at the gateway (a refund or a chargeback):
                // the order is not marked as paid. The merchant is told once about an unpaid order.
                if (!$alreadyPaid && !$payment->getAdditionalInformation('payneteasy_reversal_noted')) {
                    $order->addCommentToStatusHistory(__(
                        'PaynetEasy: all or part of the money of the payment %1 was returned at the gateway (refund or chargeback). The order is not marked as paid: check the payment in the PaynetEasy account.',
                        (string) ($response['attempt-paynet-order-id'] ?? '')
                    ))->save();
                    $payment->setAdditionalInformation('payneteasy_reversal_noted', 1);
                    $payment->save();
                }
                // A final answer: the gateway notification is processed, it is not repeated
                $finalAnswer = true;
                throw new LocalizedException(__('Payment status is not Approved.'));
            }

            if (in_array($status, ['declined', 'error', 'filtered'], true)) {
                // Only the customer of the order may cancel it: other requests change nothing
                if ($isCustomer) {
                    $this->cancelDeclinedOrder($order);
                }
                // A final answer: the gateway notification is processed, it is not repeated
                $finalAnswer = true;
                // A new payment is offered only for an order with nothing paid
                $declined = (float) $order->getTotalPaid() <= 0;
                throw new LocalizedException(__('Payment status is not Approved.'));
            } elseif ($status == 'approved') {
                if (!$alreadyPaid && $order->getState() === Order::STATE_CANCELED) {
                    // The money was taken for an order that is canceled already:
                    // the merchant is told once, the customer sees no success
                    // The warning for the merchant first: the mark that ends the repeats of the
                    // notification is saved only after it
                    $order->addCommentToStatusHistory(__(
                        'PaynetEasy: the payment %1 was approved after the order had been canceled. The order is not marked as paid: check the payment and refund it.',
                        (string) ($response['attempt-paynet-order-id'] ?? '')
                    ))->save();
                    $payment->setAdditionalInformation('payneteasy_paid_after_cancel', 1);
                    $payment->save();

                    $finalAnswer = true;
                    $customerText = __('The order was canceled before the payment was received. Please contact the store.');
                    throw new LocalizedException($customerText);
                }

                $endStatus = $this->scopeConfig->getValue(
                    PaynetEasy::PAYMENT_METHOD_PAYNETEASY_XML_PATH . 'payment_payneteasy_transaction_end_status',
                    \Magento\Store\Model\ScopeInterface::SCOPE_STORE, $order->getStoreId()
                );
                // Mark the order paid once: a repeated return or callback, or an
                // order already closed, is left unchanged.
                $finalState = in_array($order->getState(), [Order::STATE_COMPLETE, Order::STATE_CLOSED, Order::STATE_CANCELED], true);

                if (!$alreadyPaid && !$finalState) {
                    // Set the paid amount and the order status
                    $order->setTotalPaid($order->getGrandTotal());
                    $order->setBaseTotalPaid($order->getBaseGrandTotal());
                    $order->setState(Order::STATE_COMPLETE)
                        ->setStatus($endStatus ?: Order::STATE_COMPLETE);

                    // The paid attempt: a refund is sent for it
                    if (!empty($response['attempt-paynet-order-id'])) {
                        $payment->setAdditionalInformation('payneteasy_paid_order_id', (string) $response['attempt-paynet-order-id']);
                    }

                    $this->createTransaction($order, $payment);

                    $this->orderRepository->save($order);
                }

                if ($isCustomer) {
                    $this->messageManager->addSuccessMessage(__('Payment was successful.') . ' Order # ' . $order->getIncrementId());

                    // Redirect to the order view page
                    if ($this->customerSession->isLoggedIn()) {
                        $pathRedirect = 'sales/order/view/order_id/' . $order->getId();
                    } else {
                        $pathRedirect = 'sales/guest/form/';
                    }
                    $result = $this->resultRedirectFactory->create();
                    $result->setPath($pathRedirect);
                }
            } elseif ($isCustomer) {
                $payment_payneteasy_three_d_secure = $this->scopeConfig->getValue(
                    PaynetEasy::PAYMENT_METHOD_PAYNETEASY_XML_PATH . 'payment_payneteasy_three_d_secure',
                    \Magento\Store\Model\ScopeInterface::SCOPE_STORE, $order->getStoreId()
                );

                if ($payment_payneteasy_three_d_secure == true && isset($response['html']) && trim((string) $response['html']) !== '') {
                    // 3-D Secure: the page of the gateway sends the customer to the bank
                    $result = $this->resultFactory->create(ResultFactory::TYPE_RAW);
                    $result->setContents($response['html']);
                } else {
                    // The payment is not finished yet: the page asks again in a few seconds,
                    // a limited number of times
                    $result = $this->resultFactory->create(ResultFactory::TYPE_RAW);
                    $result->setContents($this->getWaitPage($payneteasy->getCustomerReturnUrl($order), $this->getWaitCount()));
                }
            }
        } catch (\Throwable $e) {

            $this->paynetEasyLogger->log($this, 'error', sprintf(
                __FUNCTION__ . ' > PaynetEasy Exception: %s; Order id: %s',
                $e->getMessage(),
                $orderId ?: ''
            ), [
                'code_exception' => $e->getCode(),
                'file_exception' => $e->getFile(),
                'line_exception' => $e->getLine(),
            ]);

            $result = null;

            // A signed gateway notification that could not be processed is answered with an
            // error, so the gateway repeats it
            if ($signedCallback && !$finalAnswer) {
                $failed = $this->resultFactory->create(ResultFactory::TYPE_RAW);
                $failed->setHttpResponseCode(503);
                $failed->setContents('ERROR');

                return $failed;
            }

            if ($isCustomer) {
                $result = $this->resultRedirectFactory->create();

                if ($declined && !($payment && $payment->getAdditionalInformation('payneteasy_unknown_result'))) {
                    // A decline of the gateway: the customer may pay again
                    $this->messageManager->addErrorMessage(__('The payment was declined. Please try again or choose another payment method.'));
                    $result->setPath('checkout/cart');
                } else {
                    // The result is not known (no status, an answer about another payment, a failed
                    // request, a sale without an answer): the payment may be made. The customer is
                    // not told that it failed and is sent to the order, not to the cart.
                    $this->messageManager->addErrorMessage($customerText !== null
                        ? $customerText
                        : __('The result of the payment is not known yet. Please do not pay again: contact the store, which will check the payment.'));
                    // The account view only for the account of the order, the guest form otherwise
                    $ownAccount = $order && $this->customerSession->isLoggedIn() && $order->getCustomerId()
                        && (int) $order->getCustomerId() === (int) $this->customerSession->getCustomerId();
                    $result->setPath($ownAccount ? 'sales/order/view/order_id/' . $order->getId() : 'sales/guest/form/');
                }
            }
        } finally {
            if ($locked) {
                $orderLock->unlock($orderId);
            }
        }

        if ($result === null && $signedCallback) {
            // A processed gateway notification is answered with a plain 200
            $result = $this->resultFactory->create(ResultFactory::TYPE_RAW);
            $result->setContents('OK');
        }

        if ($result === null) {
            // Not the customer of the order: nothing about the order is told
            $result = $this->resultRedirectFactory->create();
            $result->setPath('');
        }

        return $result;
    }


    /**
     * True if the visitor is the customer of the order: he came back from the
     * gateway with the key of the order, has just placed it in this session,
     * or is logged in as its customer.
     *
     * @param Order $order
     * @param PaynetEasy $payneteasy
     *
     * @return bool
     */
    private function isCustomerOfOrder($order, $payneteasy)
    {
        $key = $this->getRequest()->getParam('key');
        if (is_string($key) && $key !== '' && hash_equals($payneteasy->getReturnKey($order), $key)) {
            return true;
        }

        $lastOrder = $this->checkoutSession->getLastRealOrder();
        if ($lastOrder && $lastOrder->getId() && $lastOrder->getId() == $order->getId()) {
            return true;
        }

        return $this->customerSession->isLoggedIn()
            && $order->getCustomerId()
            && $order->getCustomerId() == $this->customerSession->getCustomerId();
    }


    /**
     * The wait page opens the result address again every WAIT_SECONDS seconds, at most
     * WAIT_LIMIT times (two minutes): each opening may ask the gateway for the status of
     * the payment. A payment still not final after that is settled by the gateway
     * notification or by the store; the customer is told not to pay again.
     */
    private const WAIT_SECONDS = 10;
    private const WAIT_LIMIT = 12;

    /**
     * How many times the wait page has been opened again (the counter of its address).
     *
     * @return int
     */
    private function getWaitCount()
    {
        $count = $this->getRequest()->getParam('wait');
        if (!is_scalar($count) || !ctype_digit((string) $count)) {
            return 0;
        }

        return min((int) $count, self::WAIT_LIMIT);
    }

    /**
     * Page for a payment that is still processing: it opens the result address again,
     * until the limit is reached; then it only tells that the result is not known yet.
     *
     * @param string $url
     * @param int $count Times the page has been opened again
     *
     * @return string
     */
    private function getWaitPage($url, $count)
    {
        $final = $count >= self::WAIT_LIMIT;
        // The counter goes with the address; a manual check after the limit keeps it at the limit
        $url = htmlspecialchars($url . '&wait=' . min($count + 1, self::WAIT_LIMIT), ENT_QUOTES, 'UTF-8');
        $text = htmlspecialchars((string) ($final
            ? __('The result of the payment is not known yet. Please do not pay again: contact the store, which will check the payment.')
            : __('Please wait, your payment is being processed. Please do not pay for the order again.')), ENT_QUOTES, 'UTF-8');
        $link = htmlspecialchars((string) __('Check the result'), ENT_QUOTES, 'UTF-8');

        return '<!DOCTYPE html><html><head><meta charset="utf-8">'
            . '<meta name="robots" content="noindex">'
            . ($final ? '' : '<meta http-equiv="refresh" content="' . self::WAIT_SECONDS . ';url=' . $url . '">')
            . '<title>' . $text . '</title></head>'
            . '<body><p>' . $text . '</p><p><a href="' . $url . '">' . $link . '</a></p></body></html>';
    }


    /**
     * Cancels an unpaid order after a final decline and returns its items to
     * the cart, so that the customer can pay again with a new order.
     *
     * @param Order $order
     *
     * @return void
     */
    /**
     * Cancels an unpaid order whose card sale the gateway does not have (also a new order: a sale
     * without an answer leaves it new) and restores the cart of its customer
     *
     * @param Order $order
     */
    private function cancelUnpaidOrder($order)
    {
        if (!in_array($order->getState(), [Order::STATE_NEW, Order::STATE_PENDING_PAYMENT], true) || (float) $order->getTotalPaid() > 0) {
            return;
        }

        if ($order->canCancel()) {
            $order->cancel();
            $order->addCommentToStatusHistory(__('PaynetEasy: the payment did not start, the order is canceled.'));
            $this->orderRepository->save($order);
        }

        $lastOrder = $this->checkoutSession->getLastRealOrder();
        if ($lastOrder && $lastOrder->getId() == $order->getId()) {
            $this->checkoutSession->restoreQuote();
        }
    }

    private function cancelDeclinedOrder($order)
    {
        // Only an unpaid order that waits for payment is canceled, and only once:
        // an approved, paid or already canceled order is never canceled here
        if ($order->getState() !== Order::STATE_PENDING_PAYMENT || (float) $order->getTotalPaid() > 0) {
            return;
        }

        if ($order->canCancel()) {
            $order->cancel();
            $order->addCommentToStatusHistory(__('PaynetEasy: payment declined.'));
            $this->orderRepository->save($order);
        }

        $lastOrder = $this->checkoutSession->getLastRealOrder();
        if ($lastOrder && $lastOrder->getId() == $order->getId()) {
            $this->checkoutSession->restoreQuote();
        }
    }


    /**
     * Creates a capture type transaction for the given order and payment.
     *
     * @param Order $order The order for which the transaction is to be created.
     * @param \Magento\Payment\Model\InfoInterface $payment The payment info instance.
     * 
     * @return void
     */
    private function createTransaction($order, $payment)
    {
        $transaction = $this->transactionBuilder
            ->setPayment($payment)
            ->setOrder($order)
            ->setTransactionId($order->getIncrementId())
            ->setAdditionalInformation(
                [Transaction::RAW_DETAILS => ['method' => $payment->getMethod()]]
            )
            ->setFailSafe(true)
            ->build(Transaction::TYPE_CAPTURE);
            
        $payment->addTransactionCommentsToOrder(
            $transaction,
            __('The payment transaction has been captured.')
        );
    }
}
