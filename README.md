# razorpay-php

[![Build Status](https://travis-ci.org/razorpay/razorpay-php.svg?branch=master)](https://travis-ci.org/razorpay/razorpay-php) [![Stable](https://img.shields.io/badge/stable-v2.8.0-blue.svg)](https://packagist.org/packages/razorpay/razorpay#2.8.0) [![License](https://poser.pugx.org/razorpay/razorpay/license.svg)](https://packagist.org/packages/razorpay/razorpay)

Official PHP library for [Razorpay API](https://docs.razorpay.com/docs/payments).

Read up here for getting started and understanding the payment flow with Razorpay: <https://docs.razorpay.com/docs/getting-started>

### Prerequisites
- A minimum of PHP 7.3 upto 8.1


## Installation

-   If your project using composer, run the below command

```
composer require razorpay/razorpay:2.*
```

- If you are not using composer, download the latest release from [the releases section](https://github.com/razorpay/razorpay-php/releases).
    **You should download the `razorpay-php.zip` file**.
    After that, include `Razorpay.php` in your application and you can use the API as usual.

##Note:
This PHP library follows the following practices:

- Namespaced under `Razorpay\Api`
- API throws exceptions instead of returning errors
- Options are passed as an array instead of multiple arguments wherever possible
- All requests and responses are communicated over JSON

## Documentation

Documentation of Razorpay's API and their usage is available at <https://docs.razorpay.com>

## Basic Usage

Instantiate the razorpay php instance with `key_id` & `key_secret`. You can obtain the keys from the dashboard app ([https://dashboard.razorpay.com/#/app/keys](https://dashboard.razorpay.com/#/app/keys))

```php
use Razorpay\Api\Api;

$api = new Api($api_key, $api_secret);
```

### Using Access Token
Instantiate the razorpay instance with `access_token`. The `access_token` can be obtained only in case if you are a platform partner. For more information, refer page - https://razorpay.com/docs/partners/platform/.

```php
use Razorpay\Api\Api;

$api = new Api(null, null, "<ACCESS_TOKEN>");
```

The resources can be accessed via the `$api` object. All the methods invocations follows the following pattern

```php
    // $api->class->function() to access the API
    //Example
    $api->payment->fetch($paymentId);
```
## Keyless API access (workload identity + DPoP, preview)

No key secret: the SDK gets a short-lived AWS identity token, exchanges it at
`POST https://auth.razorpay.com/v3/token` for a 5-15 minute DPoP-bound credential,
renews it at about two-thirds of its lifetime, and signs each request with a sender
key that lives only in memory (RS256, the only DPoP algorithm Razorpay accepts; generating the RSA-2048 key takes tens of ms, signing each request about 1 ms; with APCu the key is shared by every worker, so it is generated once per host rather than once per worker). Key material is never written to
disk and never logged.

```bash
composer require razorpay/razorpay aws/aws-sdk-php   # aws-sdk-php is only needed for source 'aws'
pecl install apcu                                     # strongly recommended under PHP-FPM / mod_php
```

```php
use Razorpay\Api\Api;

$api = Api::withWorkloadIdentity([
    'clientId' => '<client id>',
    'mode' => 'test',
    'scopes' => ['orders_create', 'orders_read'],
    'source' => 'aws',
]);
$api->order->all(['count' => 10]);
```

`source => 'aws'` calls `Aws\Sts\StsClient::getWebIdentityToken` (aws/aws-sdk-php, a suggested
package) with `Audience` `['https://auth.razorpay.com']`, `SigningAlgorithm` `RS256`,
`DurationSeconds` 60 and `Tags` `[['Key' => 'rzp_jkt', 'Value' => <sender key thumbprint>]]`, on the
regional STS endpoint (region from `awsRegion`, `AWS_REGION` or `AWS_DEFAULT_REGION`; the API is not
on the global endpoint). Credentials come from the AWS SDK's default chain (IRSA, instance role, ...).
If aws/aws-sdk-php is missing, or too old to have `GetWebIdentityToken`, you get a `KeylessError`
saying so. Overrides: `awsStsClient` (your own `StsClient`) or `awsGetWebIdentityToken` (a callable
that receives those parameters and returns the token or the STS result). `source` may also be a
callable returning the assertion.

Other options: `contentHashes => true` (adds `rzp_bh` / `rzp_qh` body and query
hashes to each proof), `timeout`, `logger` (PSR-3), `apcu => false`, `cache` (PSR-16, see below).
`accountId` is sent as `account_id`, which the exchange does not accept yet (`invalid_request`); leave
it unset for now.

### IAM policy (source `aws`)

```json
{
  "Version": "2012-10-17",
  "Statement": [{
    "Effect": "Allow",
    "Action": ["sts:GetWebIdentityToken", "sts:TagGetWebIdentityToken"],
    "Resource": "*",
    "Condition": {
      "ForAllValues:StringEquals": {
        "sts:IdentityTokenAudience": "https://auth.razorpay.com",
        "aws:TagKeys": ["rzp_jkt"]
      },
      "Null": { "sts:IdentityTokenAudience": "false" },
      "NumericLessThanEquals": { "sts:DurationSeconds": 60 },
      "StringEquals": { "sts:SigningAlgorithm": "RS256" }
    }
  }]
}
```

Outbound identity federation is off by default; enable it for the AWS account first
(`aws iam enable-outbound-web-identity-federation`).

### PHP-FPM / mod_php: install APCu

PHP-FPM and mod_php start every request with empty static memory. Without a shared cache each
request creates a sender key and makes **two extra network calls** (AWS STS, then `/v3/token`) before
the API call: more latency per payment and load on the exchange. The SDK logs a warning when it runs
under FPM / mod_php without APCu (to the PSR-3 `logger` if given, else `error_log`). It is given once per
process, which under FPM means once per request that exchanges: PHP keeps no state between requests
without APCu. `warnWithoutApcu => false` silences it.

With APCu enabled (`extension=apcu.so`; nothing else to configure) the workers of a pool share one
credential per (client, mode, account, scopes, algorithm):

- the sender key and the token bound to it are stored together, as one APCu entry that expires
  with the token, so a worker can never use a token with another key; readers also check that the
  key's thumbprint equals the token's `cnf.jkt`, and drop the entry if not;
- at about two-thirds of the lifetime one worker renews, holding an APCu lock (`apcu_add`, short
  TTL); the others keep using the current token until it expires. If the renewing worker dies the
  lock expires (30 s) and another worker takes over. A failed renewal keeps the current token and
  backs off for the whole pool;
- the entry is never written to disk: the SDK does not use APCu when `apc.mmap_file_mask` maps it to
  a file (the default anonymous mapping and POSIX shm are memory).

APCu is readable by any PHP code in the same FPM pool. That is the same trust boundary as the process
itself: such code can already read this process's memory, its environment and the AWS role credentials
that mint new tokens. Run untrusted code in a separate pool (separate APCu segment, separate IAM role).

Long-running workers (Swoole, RoadRunner, queue workers) keep the credential in process memory and use
APCu only if it is enabled for their SAPI (`apc.enable_cli=1` for CLI workers). Without APCu they are
fine as they are: one key and one exchange per process, renewed in place.

`cache` (PSR-16) holds the access token only, never the key, keyed by the key thumbprint; a token from
it is used only if its `jkt` and `cnf.jkt` are this process's key. It is used only when APCu is not.

### Errors and troubleshooting

Keyless failures throw `Razorpay\Api\Errors\KeylessError`: `getReason()` is the machine-readable
reason, `getDescription()` the server's text, `getHttpStatusCode()` the status, `isRetryable()` whether
the same call may succeed later. A request rejected with `dpop_clock_skew` is retried once with the
server's clock (`Date` header); nothing else is retried, so a write is never replayed.

| Reason | Status | Meaning / fix |
|---|---|---|
| `invalid_client` | 401 (exchange) | The AWS token was refused: check the client's registered role ARN, audience, that outbound identity federation is on, and the `rzp_jkt` tag permission. |
| `invalid_dpop_proof` | 400 (exchange) | Proof refused. Retried once if the server clock differs; otherwise check the host clock (NTP). |
| `invalid_request`, `invalid_scope`, `unsupported_grant_type` | 400 (exchange) | Bad request: unknown or too many scopes (max 20), `accountId` set, wrong `mode`. |
| `temporarily_unavailable` | 503 (exchange) | Retried with backoff; the current token is kept until it expires. |
| `dpop_clock_skew` | 401 | Host clock is off by more than 60 s; retried once automatically. Fix NTP if it persists. |
| `dpop_replay` | 401 | The proof was reused. Each request needs a new proof; do not replay requests by hand. |
| `dpop_binding_mismatch` | 401 | Token and key do not match; the SDK drops the credential, the next call exchanges again. |
| `dpop_malformed`, `dpop_invalid_signature`, `dpop_htm_htu_mismatch`, `dpop_content_mismatch` | 401 | Proof does not match the request. A proxy rewriting the URL or body is the usual cause; check `apiUrl`. |
| `dpop_required` | 401 | The API needs a DPoP token and proof (do not send the token as Bearer). |
| `identity_suspended` | 401 | The workload identity is not active (suspended, or not yet enabled). Contact Razorpay. |
| `ip_not_allowed` | 401 | The caller IP is outside the identity's allowed ranges (egress NAT changed?). |
| `scope_not_allowed` | 403 | This API is not available to keyless credentials yet. |
| `temporarily_unavailable` (`SERVER_ERROR`) | 503 | Gateway check unavailable. Every write is refused (it was not executed), with or without an `Idempotency-Key`; reads continue. Retry once the service recovers. |
| `KEYLESS_TOKEN_SOURCE` (code) | | STS call failed; `getReason()` is the AWS error code (e.g. `AccessDenied`). |

`new Api($key, $secret)` behaves as before.

## Supported Resources
- [Account](documents/account.md)
- [Customer](documents/customer.md)
- [Dispute](documents/dispute.md)
- [Document](documents/document.md)
- [Token](documents/token.md)
- [Order](documents/order.md)
- [Payments](documents/payment.md)
- [Settlements](documents/settlement.md)
- [Refunds](documents/refund.md)
- [Fund](documents/fund.md)
- [Invoice](documents/invoice.md)
- [Iin](documents/Iin.md)
- [Plan](documents/plan.md)
- [Item](documents/item.md)
- [Subscriptions](documents/subscription.md)
- [Add-on](documents/addon.md)
- [Payment Links](documents/paymentLink.md)
- [Product Configuration](documents/productConfiguration.md)
- [Smart Collect](documents/virtualaccount.md)
- [Stakeholder](documents/stakeholder.md)
- [Transfer](documents/transfer.md)
- [QR Code](documents/qrcode.md)
- [Emandate](documents/emandate.md)
- [Cards](documents/card.md)
- [Paper NACH](documents/papernach.md)
- [UPI](documents/upi.md)
- [Register Emandate and Charge First Payment Together](documents/registeremandate.md)
- [Register NACH and Charge First Payment Together](documents/registernach.md)
- [Payment Verification](documents/paymentVerfication.md)
- [Webhook](documents/webhook.md)
- [OAuthTokenClient](documents/oAuthTokenClient.md)


## Development

See the [doc.md](doc.md) file for getting started with development.

## Release

Steps to follow for a release:

0. Merge the branch with the new code to master.
1. Bump the Version in `src/Api.php`.
2. Rename Unreleased to the new tag in `CHANGELOG.md`
3. Add a new empty "Unreleased" section at the top of `CHANGELOG.md`
4. Fix links at bottom in `CHANGELOG.md`
5. Commit
6. Tag the release and push to GitHub
7. A release should automatically be created once the travis build passes. Edit the release to add some description.

## License

The Razorpay PHP SDK is released under the MIT License. See [LICENSE](LICENSE) file for more details.
