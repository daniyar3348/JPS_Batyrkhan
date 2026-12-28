<?php

/**
 * Talks to Halyk Bank's ePay service: a token for one payment, and the status of a payment.
 *
 * Written from the bank's documentation at https://epayment.kz/en-US/docs (pages "Payment page",
 * "Transaction status", "Test credentials") and checked against its test service.
 *
 * The documentation names testepay.homebank.kz for the test status check, but that host does not answer;
 * the test payment page itself uses test-epay-api.epayment.kz, which serves the same path as the
 * production host, so the test mode uses that.
 */

namespace APP\plugins\paymethod\halykEpay;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;

class HalykEpayBank
{
    private const ENDPOINTS = [
        'test' => [
            'token' => 'https://test-epay-oauth.epayment.kz/oauth2/token',
            'script' => 'https://test-epay.epayment.kz/payform/payment-api.js',
            'status' => 'https://test-epay-api.epayment.kz/check-status/payment/transaction/',
        ],
        'production' => [
            'token' => 'https://epay-oauth.homebank.kz/oauth2/token',
            'script' => 'https://epay.homebank.kz/payform/payment-api.js',
            'status' => 'https://epay-api.homebank.kz/check-status/payment/transaction/',
        ],
    ];

    /** The bank's public test merchant, from its "Test credentials" page. No real money moves. */
    public const TEST_MERCHANT = [
        'clientId' => 'test',
        'clientSecret' => 'yF587AV9Ms94qN2QShFzVR3vFnWkhjbAK3sG',
        'terminalId' => '67e34d63-102f-4bd1-898e-370781d0074d',
    ];

    /** Scope the documentation gives for the status check. */
    private const STATUS_SCOPE = 'webapi usermanagement email_send verification statement statistics payment';

    private readonly array $endpoints;

    public function __construct(
        bool $testMode,
        public readonly string $clientId,
        private readonly string $clientSecret,
        public readonly string $terminalId,
        private readonly Client $http,
    ) {
        $this->endpoints = self::ENDPOINTS[$testMode ? 'test' : 'production'];
    }

    /** The bank's script that opens its payment page. */
    public function scriptUrl(): string
    {
        return $this->endpoints['script'];
    }

    /**
     * Gets the token for one payment. The bank binds it to the order number, amount and currency, and
     * returns $secretHash in its notification about the payment.
     *
     * @return array the bank's reply, passed to its payment page as it is
     */
    public function paymentToken(string $invoiceId, string $amount, string $currency, string $secretHash, string $postLink): array
    {
        return $this->token([
            'scope' => 'payment',
            'invoiceID' => $invoiceId,
            'secret_hash' => $secretHash,
            'amount' => $amount,
            'currency' => $currency,
            'terminal' => $this->terminalId,
            'postLink' => $postLink,
            'failurePostLink' => $postLink,
        ]);
    }

    /**
     * The bank's record of a payment.
     *
     * @return array{resultCode: string, resultMessage: string, transaction: ?array}
     *   resultCode 100: found, 101: rejected, 102: not found (yet); others: try again later.
     */
    public function transactionStatus(string $invoiceId): array
    {
        $token = $this->token(['scope' => self::STATUS_SCOPE, 'terminal' => $this->terminalId]);
        try {
            $response = $this->http->get($this->endpoints['status'] . rawurlencode($invoiceId), [
                'headers' => ['Authorization' => 'Bearer ' . $token['access_token'], 'Accept' => 'application/json'],
                'timeout' => 30,
                'http_errors' => false,
            ]);
        } catch (GuzzleException $e) {
            throw new RuntimeException('Halyk ePay status request failed: ' . $e->getMessage(), 0, $e);
        }
        $status = json_decode((string) $response->getBody(), true);
        if (!is_array($status) || !isset($status['resultCode'])) {
            throw new RuntimeException("Halyk ePay status request returned HTTP {$response->getStatusCode()} without a result.");
        }
        $status['resultCode'] = (string) $status['resultCode'];
        return $status;
    }

    private function token(array $fields): array
    {
        $fields = ['grant_type' => 'client_credentials', 'client_id' => $this->clientId, 'client_secret' => $this->clientSecret] + $fields;
        try {
            $response = $this->http->post($this->endpoints['token'], [
                'multipart' => array_map(fn ($name, $value) => ['name' => $name, 'contents' => (string) $value], array_keys($fields), $fields),
                'timeout' => 30,
                'http_errors' => false,
            ]);
        } catch (GuzzleException $e) {
            throw new RuntimeException('Halyk ePay token request failed: ' . $e->getMessage(), 0, $e);
        }
        $token = json_decode((string) $response->getBody(), true);
        if ($response->getStatusCode() !== 200 || !is_array($token) || empty($token['access_token'])) {
            // The reply names the problem (for example "Secret incorrect") and holds no secrets.
            throw new RuntimeException("Halyk ePay refused the token request (HTTP {$response->getStatusCode()}): " . substr((string) $response->getBody(), 0, 300));
        }
        return $token;
    }
}
