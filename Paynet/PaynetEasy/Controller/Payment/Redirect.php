<?php
namespace Paynet\PaynetEasy\Controller\Payment;

use Exception,
    Magento\Checkout\Model\Session,
    Magento\Framework\App\Action\Action,
    Magento\Framework\App\Action\Context,
    Magento\Framework\Controller\Result\JsonFactory,
    Magento\Framework\Message\ManagerInterface,
    Magento\Sales\Api\OrderRepositoryInterface,
    Magento\Sales\Model\Order,
    Magento\Framework\App\Action\HttpPostActionInterface,
    Magento\Framework\App\CsrfAwareActionInterface,
    Magento\Framework\App\Request\InvalidRequestException,
    Magento\Framework\App\RequestInterface,
    Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator,
    Paynet\PaynetEasy\Model\PaynetEasy,
    Paynet\PaynetEasy\Model\CustomerMessageException,
    Paynet\PaynetEasy\Model\OrderLock,
    Paynet\PaynetEasy\Helper\PaynetEasyLogger;


/**
 * Class Redirect
 *
 * This class is used to handle the redirection of the customer to the Paynet payment system.
 * After a customer confirms their order and selects Paynet payment method, they are redirected to this controller.
 * This controller then fetches the order based on the checkout session and retrieves the redirect URL from the payment method.
 * The order's status is updated to pending payment, and the customer is then redirected to the Paynet payment system for payment.
 * If an error occurs, the customer's quote is restored, an error message is displayed, and the customer is redirected back to the checkout page.
 *
 * @package Paynet\PaynetEasy\Controller\Payment
 */
class Redirect extends Action implements HttpPostActionInterface, CsrfAwareActionInterface
{
    /**
     * The request starts a payment for the last order of the customer session.
     * A form key sent with it must be valid. A request without a form key is
     * still accepted: a shop may serve the previous version of the checkout
     * script from its static files for some time after the update.
     */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        // Every POST that starts a payment needs a valid form key
        return $this->_objectManager->get(FormKeyValidator::class)->validate($request);
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        // The request comes from the checkout script, which expects an address to open
        return new InvalidRequestException(
            $this->jsonFactory->create()->setData(['url' => $this->_url->getUrl('checkout/cart')]),
            [__('Invalid Form Key. Please refresh the page.')]
        );
    }

    /**
     * @var Session
     */
    protected $checkoutSession;

    /**
     * @var ManagerInterface
     */
    protected $messageManager;

    /**
     * @var JsonFactory
     */
    protected $jsonFactory;

    /**
     * @var OrderRepositoryInterface
     */
    protected $orderRepository;

    /**
     * @var PaynetEasyLogger
     */
    protected $paynetEasyLogger;


    /**
     * Redirect constructor.
     *
     * @param Context $context
     * @param Session $checkoutSession
     * @param ManagerInterface $messageManager
     * @param JsonFactory $jsonFactory
     * @param OrderRepositoryInterface $orderRepository
     * @param PaynetEasyLogger $paynetEasyLogger
     */
    public function __construct(
        Context $context,
        Session $checkoutSession,
        ManagerInterface $messageManager,
        JsonFactory $jsonFactory,
        OrderRepositoryInterface $orderRepository,
        PaynetEasyLogger $paynetEasyLogger
    ) {
        parent::__construct($context);

        $this->checkoutSession = $checkoutSession;
        $this->messageManager = $messageManager;
        $this->jsonFactory = $jsonFactory;
        $this->orderRepository = $orderRepository;
        $this->paynetEasyLogger = $paynetEasyLogger;
    }


    /**
     * Executes when a user clicks on the "proceed to payment" button.
     * 
     * This method is responsible for handling the redirection of the customer to the Paynet payment system.
     * It fetches the order, retrieves the redirect URL from the payment method, updates the order status to pending payment,
     * and redirects the customer to the Paynet payment system. If an error occurs, the customer is redirected back to the checkout page.
     *
     * @return ResponseInterface|Json|ResultInterface
     */
    public function execute()
    {
        $session = $this->checkoutSession;
        /**
         * @var Order
         */
        $order = $session->getLastRealOrder();
        $orderId = $order->getId();

        // Start a payment only for an unpaid order of this method that waits
        // for payment: a repeated request must not reopen a paid or canceled order.
        if (empty($orderId)
            || !in_array($order->getState(), [Order::STATE_NEW, Order::STATE_PENDING_PAYMENT], true)
            || (float) $order->getTotalPaid() > 0
            || $order->getPayment()->getMethod() !== PaynetEasy::PAYMENT_METHOD_PAYNETEASY_CODE
        ) {
            return $this->jsonFactory->create()->setData([
                'url' => $this->_url->getUrl('checkout/cart'),
            ]);
        }

        $saleStarted = false;

        // Repeated requests for one order are handled one after another
        $orderLock = $this->_objectManager->get(OrderLock::class);
        $locked = false;

        try {
            $locked = $orderLock->lock($orderId);

            // The order is read again: a request that held the lock may have changed it
            $order = $this->orderRepository->get($orderId);
            if (!in_array($order->getState(), [Order::STATE_NEW, Order::STATE_PENDING_PAYMENT], true)
                || (float) $order->getTotalPaid() > 0
            ) {
                return $this->jsonFactory->create()->setData([
                    'url' => $this->_url->getUrl('checkout/cart'),
                ]);
            }

            /**
             * @var PaynetEasy
             */
            $payneteasy = $order->getPayment()->getMethodInstance();

            // A card sale without an answer: the gateway is asked for it by the order number
            if ($locked && $payneteasy->hasLostSaleMark($order) && $orderLock->allowStatusRequest($orderId)) {
                $payneteasy->resolveLostSale($order);
            }

            // A repeated request does not start a second sale while an earlier
            // attempt is approved or still processing: the customer goes on with it.
            if (!$locked || $this->hasActiveAttempt($payneteasy, $order, $orderLock)) {
                $saleStarted = true;
                $started = (array) $session->getPaynetEasyStartedSale();

                return $this->jsonFactory->create()->setData([
                    'url' => isset($started['order_id'], $started['url']) && (int) $started['order_id'] === (int) $orderId
                        ? $started['url']
                        : $payneteasy->getCustomerReturnUrl($order),
                ]);
            }

            $url = $payneteasy->getCheckoutRedirect($order);
            $saleStarted = true;
            $session->setPaynetEasyStartedSale(['order_id' => (int) $orderId, 'url' => $url]);

            // The order is read again: if a notification has paid it while the sale request was
            // waiting, the stale copy must not write it back as unpaid
            $fresh = $this->orderRepository->get($orderId);
            if (in_array($fresh->getState(), [Order::STATE_NEW, Order::STATE_PENDING_PAYMENT], true)
                && (float) $fresh->getTotalPaid() <= 0
            ) {
                $fresh->setStatus(Order::STATE_PENDING_PAYMENT);
                $fresh->setState(Order::STATE_PENDING_PAYMENT);
                $this->orderRepository->save($fresh);
            }

            $result = $this->jsonFactory->create();

            return $result->setData([
                'url' => $url,
            ]);
        } catch (\Throwable $e) {
          
            // The cart is given back only if no sale may have been made: with an unknown result the
            // customer must not place the order again
            $saleMayExist = $saleStarted
                || ($e instanceof CustomerMessageException && $e->isResultUnknown())
                || $order->getPayment()->getAdditionalInformation('payneteasy_unknown_result');
            if (!$saleMayExist) {
                try {
                    $saleMayExist = (bool) array_filter($order->getPayment()->getMethodInstance()->getPaymentAttempts($order), function ($id) {
                        return $id !== '0';
                    });
                } catch (\Throwable $attemptsError) {
                    $saleMayExist = true;
                }
            }
            if (!$saleMayExist) {
                $session->restoreQuote();
            }
            
            $this->paynetEasyLogger->log($this, 'error', sprintf(
                __FUNCTION__ . ' > PaynetEasy Exception: %s; Order id: %s',
                $e->getMessage(), 
                $orderId ?: ''
            ), [
                'code_exception' => $e->getCode(),
                'file_exception' => $e->getFile(),
                'line_exception' => $e->getLine(),
            ]);

            // No sale was created at the gateway, the order cannot be paid: cancel it,
            // so the stock is released. An order with a started sale is left as it is.
            try {
                // Only an unpaid order that waits for payment (new or pending payment) is canceled
                if (!$saleMayExist
                    && in_array($order->getState(), [Order::STATE_NEW, Order::STATE_PENDING_PAYMENT], true)
                    && (float) $order->getTotalPaid() <= 0
                    && $order->canCancel()
                ) {
                    $order->cancel();
                    $order->addCommentToStatusHistory(__('PaynetEasy: the payment request was not accepted.'));
                    $this->orderRepository->save($order);
                }
            } catch (\Throwable $cancelError) {
                $this->paynetEasyLogger->log($this, 'error', __FUNCTION__ . ' > order ' . $orderId . ' was not canceled: ' . $cancelError->getMessage());
            }

            // Only a fixed text of this module is shown, never the text of another exception
            // (of Magento or of another module, which may be technical).
            // A sale may exist: the customer is not told to try again, whatever failed afterwards
            if ($e instanceof CustomerMessageException && ($e->isResultUnknown() || !$saleMayExist)) {
                $this->messageManager->addErrorMessage($e->getMessage());
            } else {
                $this->messageManager->addErrorMessage($saleMayExist
                    ? __(CustomerMessageException::RESULT_UNKNOWN)
                    : __(CustomerMessageException::NOT_STARTED));
            }

            // The request comes from the checkout script, which expects an address to open
            return $this->jsonFactory->create()->setData([
                'url' => $this->_url->getUrl('checkout/cart'),
            ]);
        } finally {
            if ($locked) {
                $orderLock->unlock($orderId);
            }
        }
    }


    /**
     * True if the order has a payment attempt that is approved or still
     * processing, or whose status cannot be read now.
     *
     * @param PaynetEasy $payneteasy
     * @param Order $order
     * @param OrderLock $orderLock
     *
     * @return bool
     */
    private function hasActiveAttempt($payneteasy, $order, $orderLock)
    {
        if (!$payneteasy->getPaymentAttempts($order)) {
            return false;
        }

        if (!$orderLock->allowStatusRequest($order->getId())) {
            return true;
        }

        try {
            $response = $payneteasy->getPaymentStatus($order);
        } catch (\Throwable $e) {
            return true;
        }

        // The money of a reversed attempt was returned: no new sale until the shop has checked it
        return in_array(trim($response['status']), ['approved', 'processing', 'reversed'], true);
    }
}