<?php

namespace Razorpay\Api;

class Api
{
    protected static $baseUrl = 'https://api.razorpay.com';

    protected static $key = null;

    protected static $secret = null;

    protected static $oauthToken = null;

    /**
     * Keyless (workload identity + DPoP) credential provider, set only by
     * Api::withWorkloadIdentity(). Null for key/secret and OAuth token clients.
     */
    protected static $keyless = null;

    /*
     * App info is to store the Plugin/integration
     * information
     */
    public static $appsDetails = array();

    const VERSION = '2.9.4';

    /**
     * @param string $key
     * @param string $secret
     */
    public function __construct($key, $secret, $oauthToken=null)
    {
        self::$key = $key;
        self::$secret = $secret;
        self::$oauthToken = $oauthToken;
        self::$keyless = null;
    }

    /**
     * Keyless API access: no key secret. The SDK gets a short-lived workload
     * identity token (AWS STS GetWebIdentityToken), exchanges it at
     * POST https://auth.razorpay.com/v3/token for a DPoP-bound credential and
     * signs every request with an in-memory sender key. See README.
     *
     * Options: clientId, mode ('test' | 'live'), scopes, source ('aws' or a
     * callable returning the assertion), awsRegion, awsStsClient and
     * awsGetWebIdentityToken (overrides for source 'aws'), accountId,
     * algorithm ('RS256', the only one accepted), contentHashes (bool, default false),
     * apcu (bool, default on when available), logger (PSR-3), warnWithoutApcu,
     * cache (PSR-16, token only), apiUrl, exchangeUrl, timeout.
     * DPoP refusals by the gateway throw Errors\KeylessError (see getReason()).
     *
     * @return static
     */
    public static function withWorkloadIdentity(array $options)
    {
        foreach (array('key', 'secret', 'key_id', 'key_secret', 'oauthToken') as $k) {
            if (!empty($options[$k])) {
                throw new \InvalidArgumentException('workload identity cannot be combined with a key, secret or OAuth token');
            }
        }
        if (!isset($options['source'])) {
            throw new \InvalidArgumentException("source is mandatory ('aws' or a callable)");
        }
        $provider = new Keyless\CredentialProvider(array_merge($options, array(
            'tokenSource' => Keyless\TokenSources::resolve($options['source'], $options),
        )));

        $api = new static(null, null);
        self::$keyless = $provider;
        if (!empty($options['apiUrl'])) {
            self::$baseUrl = rtrim($options['apiUrl'], '/');
        }
        return $api;
    }

    /** @return Keyless\CredentialProvider|null */
    public static function getKeyless()
    {
        return self::$keyless;
    }

    /*
     *  Set Headers
     */
    public function setHeader($header, $value)
    {
        Request::addHeader($header, $value);
    }

    public function setAppDetails($title, $version = null)
    {
        $app = array(
            'title' => $title,
            'version' => $version
        );

        array_push(self::$appsDetails, $app);
    }

    public function getAppsDetails()
    {
        return self::$appsDetails;
    }

    public function setBaseUrl($baseUrl)
    {
        self::$baseUrl = $baseUrl;
    }

    /**
     * @param string $name
     * @return mixed
     */
    public function __get($name)
    {
        $className = __NAMESPACE__.'\\'.ucwords($name);

        $entity = new $className();

        return $entity;
    }

    public static function getBaseUrl()
    {
        return self::$baseUrl;
    }

    public static function getKey()
    {
        return self::$key;
    }

    public static function getSecret()
    {
        return self::$secret;
    }

    public static function getToken()
    {
        return self::$oauthToken;
    }

    public static function getFullUrl($relativeUrl, $apiVersion = "v1")
    {
        return self::getBaseUrl() . "/". $apiVersion . "/". $relativeUrl;
    }
}
