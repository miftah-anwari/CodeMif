<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Env;
use RuntimeException;

final class WhatsAppPaymentNotifier
{
    public static function notifyNewPayment(string $schoolName, string $planLabel): string
    {
        if (!(bool)Env::get('WHATSAPP_ENABLED', false)) {
            return 'disabled';
        }

        if (!function_exists('curl_init')) {
            throw new RuntimeException('Ekstensi PHP cURL belum aktif.');
        }

        $accessToken = trim((string)Env::get('WHATSAPP_ACCESS_TOKEN', ''));
        $phoneNumberId = trim((string)Env::get('WHATSAPP_PHONE_NUMBER_ID', ''));
        $recipient = trim((string)Env::get('WHATSAPP_ADMIN_PHONE', ''));
        $apiVersion = trim((string)Env::get('WHATSAPP_GRAPH_API_VERSION', ''));
        $templateName = trim((string)Env::get('WHATSAPP_TEMPLATE_NAME', ''));
        $language = trim((string)Env::get('WHATSAPP_TEMPLATE_LANGUAGE', 'id'));

        if (
            $accessToken === ''
            || !preg_match('/\A[0-9]+\z/', $phoneNumberId)
            || !preg_match('/\A[1-9][0-9]{7,14}\z/', $recipient)
            || !preg_match('/\Av[0-9]+\.[0-9]+\z/', $apiVersion)
            || !preg_match('/\A[a-z0-9_]{1,512}\z/', $templateName)
            || !preg_match('/\A[a-z]{2,3}(?:_[A-Z]{2})?\z/', $language)
        ) {
            throw new RuntimeException('Konfigurasi WhatsApp belum lengkap atau tidak valid.');
        }

        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $recipient,
            'type' => 'template',
            'template' => [
                'name' => $templateName,
                'language' => ['code' => $language],
                'components' => [[
                    'type' => 'body',
                    'parameters' => [
                        ['type' => 'text', 'text' => mb_substr($schoolName, 0, 100)],
                        ['type' => 'text', 'text' => mb_substr($planLabel, 0, 50)],
                    ],
                ]],
            ],
        ];
        $encodedPayload = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!\is_string($encodedPayload)) {
            throw new RuntimeException('Pesan WhatsApp tidak dapat disiapkan.');
        }

        $curl = curl_init('https://graph.facebook.com/' . $apiVersion . '/' . $phoneNumberId . '/messages');
        if ($curl === false) {
            throw new RuntimeException('Permintaan WhatsApp tidak dapat disiapkan.');
        }

        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $encodedPayload,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $accessToken,
                'Content-Type: application/json',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $response = curl_exec($curl);
        $httpStatus = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError = curl_error($curl);
        unset($curl);

        if ($response === false) {
            throw new RuntimeException('Koneksi ke WhatsApp API gagal: ' . $curlError);
        }

        $decodedResponse = json_decode($response, true);
        if (
            $httpStatus < 200
            || $httpStatus >= 300
            || !\is_array($decodedResponse)
            || empty($decodedResponse['messages'][0]['id'])
        ) {
            $apiMessage = \is_array($decodedResponse)
                ? (string)($decodedResponse['error']['message'] ?? 'API tidak menerima pesan.')
                : 'Respons API tidak valid.';
            throw new RuntimeException('WhatsApp API menolak pesan (HTTP ' . $httpStatus . '): ' . mb_substr($apiMessage, 0, 300));
        }

        return 'sent';
    }
}
