<?php

namespace Paynet\PaynetEasy\Model;

use Magento\Framework\Exception\LocalizedException;

/**
 * An error of the payment start whose text is meant for the customer.
 *
 * Only this module throws it, and only with one of the fixed texts below: the
 * start of the payment shows its text to the customer. The text of any other
 * exception (of Magento or of another module) goes to the log only.
 */
class CustomerMessageException extends LocalizedException
{
    public const NOT_STARTED = 'The payment could not be started. Please try again or use another payment method.';
    public const RESULT_UNKNOWN = 'The result of the payment is not known yet. Please do not pay again: contact the store, which will check the payment.';

    /**
     * @var bool
     */
    private $resultUnknown = false;

    /**
     * No sale was made at the gateway: the customer may pay again.
     *
     * @return self
     */
    public static function notStarted(): self
    {
        return new self(__(self::NOT_STARTED));
    }

    /**
     * The sale may have been made: the customer must not pay again.
     *
     * @return self
     */
    public static function resultUnknown(): self
    {
        $e = new self(__(self::RESULT_UNKNOWN));
        $e->resultUnknown = true;

        return $e;
    }

    /**
     * True if the sale may have been made at the gateway.
     *
     * @return bool
     */
    public function isResultUnknown(): bool
    {
        return $this->resultUnknown;
    }
}
