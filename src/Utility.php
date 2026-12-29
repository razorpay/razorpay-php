<?php

namespace Razorpay\Api;

class Utility
{
    const SHA256 = 'sha256';

    public function verifyPaymentSignature($attributes)
    {
        if (isset($attributes['razorpay_signature']) === false)
        {
            throw new Errors\SignatureVerificationError(
                'razorpay_signature must be present.');
        }

        $actualSignature = $attributes['razorpay_signature'];

        if (isset($attributes['razorpay_payment_id']) === false)
        {
            throw new Errors\SignatureVerificationError(
                'razorpay_payment_id must be present.');
        }

        $paymentId = $attributes['razorpay_payment_id'];

        if (isset($attributes['razorpay_order_id']) === true)
        {
            $orderId = $attributes['razorpay_order_id'];

            $payload = $orderId . '|' . $paymentId;
        }
        else if (isset($attributes['razorpay_subscription_id']) === true)
        {
            $subscriptionId = $attributes['razorpay_subscription_id'];

            $payload = $paymentId . '|' . $subscriptionId;
        }
        else if (isset($attributes['razorpay_payment_link_id']) === true)
        {
            // The status is always part of the payload, so a callback without
            // it cannot be verified. Reading it unchecked hashed an empty value
            // and reported the result as a signature mismatch.
            if (isset($attributes['razorpay_payment_link_status']) === false)
            {
                throw new Errors\SignatureVerificationError(
                    'razorpay_payment_link_status must be present when razorpay_payment_link_id is present.');
            }

            $paymentLinkId     = $attributes['razorpay_payment_link_id'];

            // reference_id is optional when the Payment Link was created
            // without one. The API signs an empty value in that position, so a
            // missing field is hashed as an empty string, not rejected.
            $paymentLinkRefId  = $attributes['razorpay_payment_link_reference_id'] ?? '';

            $paymentLinkStatus = $attributes['razorpay_payment_link_status'];

            $payload = $paymentLinkId . '|'. $paymentLinkRefId . '|' . $paymentLinkStatus . '|' . $paymentId;
        }
        else
        {
            throw new Errors\SignatureVerificationError(
                'Either razorpay_order_id or razorpay_subscription_id or razorpay_payment_link_id must be present.');
        }

        $secret = Api::getSecret();

        self::verifySignature($payload, $actualSignature, $secret);
    }

    public function verifyWebhookSignature($payload, $actualSignature, $secret)
    {
        self::verifySignature($payload, $actualSignature, $secret);
    }

    public function verifySignature($payload, $actualSignature, $secret)
    {
        if ((is_string($secret) === false) || ($secret === ''))
        {
            throw new Errors\SignatureVerificationError(
                'Secret must be a non-empty string to verify a signature.');
        }

        if ((is_string($actualSignature) === false) || ($actualSignature === ''))
        {
            throw new Errors\SignatureVerificationError(
                'Signature must be a non-empty string.');
        }

        $expectedSignature = hash_hmac(self::SHA256, $payload, $secret);

        if (function_exists('hash_equals'))
        {
            $verified = hash_equals($expectedSignature, $actualSignature);
        }
        else
        {
            $verified = $this->hashEquals($expectedSignature, $actualSignature);
        }

        if ($verified === false)
        {
            throw new Errors\SignatureVerificationError(
                'Invalid signature passed');
        }
    }

    public function generateOnboardingSignature($data, $secret){
        $jsonStr = json_encode($data);
        return $this->encrypt($jsonStr, $secret);
    }
    
    private function encrypt($dataToEncrypt, $secret) {
        try {
            $key = substr($secret, 0, 16);

            // Generate a fresh random 12-byte nonce per call (fixes AES-GCM nonce reuse).
            // A static IV derived from the key allows keystream recovery and tag forgery
            // (NIST SP 800-38D §8.3 Forbidden Attack) using only two captured ciphertexts.
            $iv = random_bytes(12);

            $cipher = 'aes-128-gcm';
            $tag = '';
            $encryptedData = openssl_encrypt($dataToEncrypt, $cipher, $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);

            if ($encryptedData === false) {
                throw new \Exception('Encryption failed');
            }

            // Output format: iv (12 bytes) || ciphertext || tag (16 bytes), hex-encoded.
            // Receiver must read the first 24 hex chars as the IV before decrypting.
            return bin2hex($iv . $encryptedData . $tag);
        } catch (\Exception $e) {
            throw new \Exception('Encryption failed: ' . $e->getMessage());
        }
    }

    private function hashEquals($expectedSignature, $actualSignature)
    {
        if (strlen($expectedSignature) === strlen($actualSignature))
        {
            $res = $expectedSignature ^ $actualSignature;
            $return = 0;

            for ($i = strlen($res) - 1; $i >= 0; $i--)
            {
                $return |= ord($res[$i]);
            }

            return ($return === 0);
        }

        return false;
    }
}
