<?php

namespace Razorpay\Tests;

use Razorpay\Api\Api;
use Razorpay\Api\Errors\SignatureVerificationError;
use Razorpay\Api\Utility;

class UtilityTest extends TestCase
{
    /**
     * An empty or null secret has no secret material in it, so anyone who can
     * compute the payload can also compute the HMAC. Verification must fail
     * closed instead of comparing against a publicly derivable signature.
     */
    public static function emptySecretProvider()
    {
        return array(
            'empty string'     => array(''),
            'null'             => array(null),
            'non-string int'   => array(0),
            'non-string array' => array(array()),
        );
    }

    /**
     * A "0" secret is unusual but non-empty, so it must still verify rather
     * than being swept up by a loose empty() check.
     */
    public function testVerifySignatureAcceptsZeroStringSecret()
    {
        $payload = 'order_IEIaMR65cu6nz3|pay_IH4NVgf4Dreq1l';
        $signature = hash_hmac(Utility::SHA256, $payload, '0');

        $this->assertNull((new Utility())->verifySignature($payload, $signature, '0'));
    }

    /**
     * @dataProvider emptySecretProvider
     */
    public function testVerifySignatureRejectsEmptySecret($secret)
    {
        $payload = 'order_IEIaMR65cu6nz3|pay_IH4NVgf4Dreq1l';

        // Use a dummy signature. The test verifies that our guard rejects
        // empty/null/non-string secrets before attempting HMAC computation.
        // On PHP 8, hash_hmac() throws ValueError for empty key, but our
        // guard should reject before reaching hash_hmac().
        $signature = 'dummy_signature_for_test';

        $this->expectException(SignatureVerificationError::class);

        (new Utility())->verifySignature($payload, $signature, $secret);
    }

    /**
     * Pins existing behaviour: a correct signature over a real secret still
     * verifies, and returns void rather than throwing.
     */
    public function testVerifySignatureAcceptsValidSignatureWithRealSecret()
    {
        $payload = 'order_IEIaMR65cu6nz3|pay_IH4NVgf4Dreq1l';
        $secret = 'test_secret_value';
        $signature = hash_hmac(Utility::SHA256, $payload, $secret);

        $this->assertNull((new Utility())->verifySignature($payload, $signature, $secret));
    }

    /**
     * Pins existing behaviour: a wrong signature over a real secret still throws.
     */
    public function testVerifySignatureRejectsIncorrectSignature()
    {
        $payload = 'order_IEIaMR65cu6nz3|pay_IH4NVgf4Dreq1l';

        $this->expectException(SignatureVerificationError::class);

        (new Utility())->verifySignature($payload, str_repeat('a', 64), 'test_secret_value');
    }
    /**
     * A callback without a signature used to reach the HMAC comparison with a
     * null signature, which is an "Undefined array key" warning on PHP 8. It
     * must fail with the exception the method already uses for its other
     * missing fields.
     */
    public function testVerifyPaymentSignatureRejectsMissingSignature()
    {
        $this->expectException(SignatureVerificationError::class);

        (new Utility())->verifyPaymentSignature(array(
            'razorpay_payment_id' => 'pay_ABC123',
            'razorpay_order_id'   => 'order_ABC123',
        ));
    }

    /**
     * reference_id is optional on a Payment Link, so a callback for a link
     * created without one is valid: the API signs an empty value in that
     * position. The callback must verify against that payload rather than be
     * rejected for the missing field.
     */
    public function testVerifyPaymentSignatureAcceptsPaymentLinkWithoutReferenceId()
    {
        $secret = 'test_secret_value';

        new Api('test_key_id', $secret);

        $attributes = array(
            'razorpay_payment_id'          => 'pay_ABC123',
            'razorpay_payment_link_id'     => 'plink_ABC123',
            'razorpay_payment_link_status' => 'paid',
        );

        $payload = $attributes['razorpay_payment_link_id'] . '|'
            . '|'
            . $attributes['razorpay_payment_link_status'] . '|'
            . $attributes['razorpay_payment_id'];

        $attributes['razorpay_signature'] = hash_hmac(Utility::SHA256, $payload, $secret);

        $this->assertNull((new Utility())->verifyPaymentSignature($attributes));

        new Api(getenv('RAZORPAY_API_KEY') ?: '', getenv('RAZORPAY_API_SECRET') ?: '');
    }

    public function testVerifyPaymentSignatureRejectsPaymentLinkWithoutStatus()
    {
        $this->expectException(SignatureVerificationError::class);

        (new Utility())->verifyPaymentSignature(array(
            'razorpay_payment_id'                  => 'pay_ABC123',
            'razorpay_payment_link_id'             => 'plink_ABC123',
            'razorpay_payment_link_reference_id'   => 'REF-1',
            'razorpay_signature'                   => str_repeat('a', 64),
        ));
    }

    /**
     * Pins that a complete payment-link callback still verifies, so the guards
     * do not change the payload the method hashes.
     */
    public function testVerifyPaymentSignatureAcceptsCompletePaymentLinkCallback()
    {
        $secret = 'test_secret_value';

        // verifyPaymentSignature reads the secret from static Api state.
        new Api('test_key_id', $secret);

        $attributes = array(
            'razorpay_payment_id'                => 'pay_ABC123',
            'razorpay_payment_link_id'           => 'plink_ABC123',
            'razorpay_payment_link_reference_id' => 'REF-1',
            'razorpay_payment_link_status'       => 'paid',
        );

        $payload = $attributes['razorpay_payment_link_id'] . '|'
            . $attributes['razorpay_payment_link_reference_id'] . '|'
            . $attributes['razorpay_payment_link_status'] . '|'
            . $attributes['razorpay_payment_id'];

        $attributes['razorpay_signature'] = hash_hmac(Utility::SHA256, $payload, $secret);

        $this->assertNull((new Utility())->verifyPaymentSignature($attributes));

        // Leave the static credentials as the rest of the suite expects them.
        new Api(getenv('RAZORPAY_API_KEY') ?: '', getenv('RAZORPAY_API_SECRET') ?: '');
    }
}
