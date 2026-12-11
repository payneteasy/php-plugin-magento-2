<?php
namespace Paynet\PaynetEasy\Gateway\Http\Client;

/**
 * The request to the gateway never left: no connection, a refused or unreachable address, a
 * request the gateway did not accept (HTTP 4xx). The payment is not made.
 */
class RequestNotSentException extends \RuntimeException
{
}
