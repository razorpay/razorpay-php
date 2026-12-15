<?php

namespace Razorpay\Api\Errors;

/**
 * Keyless (workload identity + DPoP) failure: token source, token exchange,
 * an unusable credential, or a DPoP refusal by Razorpay's API gateway.
 * Never carries the assertion, the access token, the proof or key material.
 *
 * getCode():   exchange errors: the OAuth error (invalid_client, invalid_dpop_proof,
 *              invalid_request, invalid_scope, unsupported_grant_type,
 *              temporarily_unavailable); gateway refusals: the Razorpay error code
 *              (BAD_REQUEST_ERROR, SERVER_ERROR); SDK errors: KEYLESS_*.
 * getReason(): the machine-readable reason. Gateway: error.reason (dpop_clock_skew,
 *              dpop_replay, identity_suspended, ip_not_allowed, scope_not_allowed, ...);
 *              exchange: the OAuth error. See README "Troubleshooting".
 */
class KeylessError extends Error
{
    protected $rzpCode;

    protected $retryable;

    protected $reason;

    protected $description;

    /** @var int|null milliseconds from Retry-After, internal */
    public $retryAfterMs = null;

    /** @var bool internal: exchange rejected a stale proof and the clock was corrected */
    public $clockSkew = false;

    public function __construct($message, $code = 'KEYLESS_ERROR', $httpStatusCode = 401, $rzpCode = null,
                                $retryable = false, $reason = null, $description = null)
    {
        parent::__construct($message, $code, $httpStatusCode);
        $this->rzpCode = $rzpCode;
        $this->retryable = $retryable;
        $this->reason = $reason;
        $this->description = $description;
    }

    public function getRzpCode()
    {
        return $this->rzpCode;
    }

    /** @return string|null */
    public function getReason()
    {
        return $this->reason;
    }

    /** @return string|null the server's error_description / error.description */
    public function getDescription()
    {
        return $this->description;
    }

    /** True when the same call may succeed later (exchange 429 / 5xx, gateway 503). */
    public function isRetryable()
    {
        return $this->retryable;
    }

    public function setRetryable($retryable)
    {
        $this->retryable = (bool) $retryable;
    }
}
