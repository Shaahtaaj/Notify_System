<?php
declare(strict_types=1);

namespace App\Services;

use RuntimeException;

class SmsGatewayService
{
    public function __construct(private readonly array $config)
    {
    }

    public function gatewayUrl(): string
    {
        $baseUrl = rtrim((string) ($this->config['base_url'] ?? ''), '/');
        $endpoint = '/' . ltrim((string) ($this->config['endpoint'] ?? '/send-sms'), '/');

        return $baseUrl . $endpoint;
    }

    public function send(string $phoneNumber, string $message): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('The PHP cURL extension is required for SMS dispatch.');
        }

        $method = strtoupper((string) ($this->config['method'] ?? 'POST'));
        $payloadFormat = strtolower((string) ($this->config['payload_format'] ?? 'form'));
        $payload = array_merge(
            (array) ($this->config['extra_payload'] ?? []),
            [
                (string) ($this->config['phone_field'] ?? 'phone') => $phoneNumber,
                (string) ($this->config['message_field'] ?? 'message') => $message,
            ]
        );

        $url = $this->gatewayUrl();
        $headers = ['Accept: application/json, text/plain, */*'];
        $body = null;

        if ($payloadFormat === 'json') {
            $headers[] = 'Content-Type: application/json';
            $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } else {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            $body = http_build_query($payload);
        }

        $authHeader = trim((string) ($this->config['auth_header'] ?? ''));
        $authToken = trim((string) ($this->config['auth_token'] ?? ''));

        if ($authHeader !== '' && $authToken !== '') {
            $headers[] = sprintf('%s: %s', $authHeader, $authToken);
        } elseif ($authToken !== '') {
            $headers[] = sprintf('Authorization: Bearer %s', $authToken);
        }

        $curlHandle = curl_init($url);

        curl_setopt_array(
            $curlHandle,
            [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_TIMEOUT => (int) ($this->config['request_timeout'] ?? 20),
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => $headers,
            ]
        );

        $responseBody = curl_exec($curlHandle);
        $curlError = curl_error($curlHandle);
        $httpCode = (int) curl_getinfo($curlHandle, CURLINFO_RESPONSE_CODE);
        curl_close($curlHandle);

        $successCodes = array_map('intval', (array) ($this->config['success_http_codes'] ?? [200]));
        $isSuccessful = $curlError === '' && in_array($httpCode, $successCodes, true);

        return [
            'success' => $isSuccessful,
            'http_code' => $httpCode,
            'response_body' => (string) ($responseBody ?: ''),
            'error_message' => $curlError !== '' ? $curlError : null,
        ];
    }
}
