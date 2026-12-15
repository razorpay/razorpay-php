<?php

namespace Razorpay\Api\Errors;

/**
 * Keyless (workload identity + DPoP) failure: token source, exchange or an
 * unusable credential. Never carries the assertion or the access token.
 */
class KeylessError extends Error
{
    protected $rzpCode;

    protected $retryable;

    /** @var int|null milliseconds from Retry-After, internal */
    public $retryAfterMs = null;

    /** @var bool internal: exchange rejected a stale proof and the clock was corrected */
    public $clockSkew = false;

    public function __construct($message, $code = 'KEYLESS_ERROR', $httpStatusCode = 401, $rzpCode = null, $retryable = false)
    {
        parent::__construct($message, $code, $httpStatusCode);
        $this->rzpCode = $rzpCode;
        $this->retryable = $retryable;
    }

    public function getRzpCode()
    {
        return $this->rzpCode;
    }

    public function isRetryable()
    {
        return $this->retryable;
    }

    public function setRetryable($retryable)
    {
        $this->retryable = (bool) $retryable;
    }
}
