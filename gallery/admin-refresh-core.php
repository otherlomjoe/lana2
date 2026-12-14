<?php
// gallery/admin-refresh-core.php
// Core token refresh helper for gallery admin tools.

function gallery_refresh_instagram_token(string $tokenFile, array $opts = []): array
{
    $logFile = $opts['logFile'] ?? __DIR__ . '/refresh.log';
    $timeoutConnect = $opts['connect_timeout'] ?? 5;
    $timeout = $opts['timeout'] ?? 10;

    $log = function ($m) use ($logFile) {
        $line = '[' . date('c') . '] ' . $m . "\n";
        @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
    };

    if (!is_file($tokenFile)) {
        return ['ok' => false, 'message' => 'token file missing', 'payload' => null];
    }
    $current = trim(@file_get_contents($tokenFile));
    if ($current === '') {
        return ['ok' => false, 'message' => 'token file empty', 'payload' => null];
    }

    $refreshUrl = 'https://graph.instagram.com/refresh_access_token'
        . '?grant_type=ig_refresh_token&access_token=' . urlencode($current);

    $response = false;
    $httpCode = 0;
    $curlErr = null;

    if (function_exists('curl_init')) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $refreshUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $timeoutConnect);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_USERAGENT, 'GalleryTokenRefresher/1.0');
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);
        if ($response === false) {
            $log('cURL error: ' . $curlErr);
        }
    } else {
        $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'header' => "User-Agent: GalleryTokenRefresher/1.0\r\n"]]);
        $response = @file_get_contents($refreshUrl, false, $ctx);
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $matches)) {
            $httpCode = (int) $matches[1];
        }
        if ($response === false) {
            $err = error_get_last();
            $log('file_get_contents error: ' . ($err['message'] ?? 'unknown'));
        }
    }

    if ($response === false) {
        return ['ok' => false, 'message' => 'No response from refresh endpoint', 'payload' => null];
    }

    $payload = json_decode($response, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        $log('JSON parse error: ' . json_last_error_msg());
        return [
            'ok' => false,
            'message' => 'Invalid JSON from refresh endpoint (HTTP ' . $httpCode . ')',
            'payload' => null,
        ];
    }
    if (!is_array($payload)) {
        return [
            'ok' => false,
            'message' => 'Unexpected refresh response format (HTTP ' . $httpCode . ')',
            'payload' => null,
        ];
    }

    if (!empty($payload['access_token'])) {
        $newToken = trim($payload['access_token']);
        unset($payload['access_token']);
    } elseif (!empty($payload['expires_in'])) {
        // treat as success; keep current token
        $newToken = $current;
    } elseif (!empty($payload['error'])) {
        $apiError = is_array($payload['error']) ? $payload['error'] : [];
        $apiMessage = trim((string) ($apiError['message'] ?? 'Instagram rejected the token refresh request'));
        $apiMessage = str_replace($current, '[redacted]', $apiMessage);
        $apiType = trim((string) ($apiError['type'] ?? ''));
        $apiCode = $apiError['code'] ?? null;
        $details = array_filter([
            $apiType !== '' ? $apiType : null,
            $apiCode !== null ? 'code ' . (int) $apiCode : null,
        ]);
        if ($details) {
            $apiMessage .= ' (' . implode(', ', $details) . ')';
        }
        $message = 'Instagram API error (HTTP ' . $httpCode . '): ' . $apiMessage;
        $log($message);
        $safeError = ['message' => $apiMessage];
        if ($apiType !== '') {
            $safeError['type'] = $apiType;
        }
        if ($apiCode !== null) {
            $safeError['code'] = (int) $apiCode;
        }
        return ['ok' => false, 'message' => $message, 'payload' => ['error' => $safeError]];
    } else {
        $log('Unexpected refresh response; http_code=' . $httpCode);
        return [
            'ok' => false,
            'message' => 'Unexpected refresh response (HTTP ' . $httpCode . ')',
            'payload' => null,
        ];
    }

    $tmp = $tokenFile . '.' . uniqid('tmp', true);
    if (@file_put_contents($tmp, $newToken, LOCK_EX) === false) {
        $log("Failed to write temp token file $tmp");
        @unlink($tmp);
        return ['ok' => false, 'message' => 'Failed to write temp token file', 'payload' => null];
    }
    if (!@rename($tmp, $tokenFile)) {
        $log('Failed to rename temp to token file');
        @unlink($tmp);
        return ['ok' => false, 'message' => 'Failed to replace token file', 'payload' => null];
    }
    @chmod($tokenFile, 0640);
    @file_put_contents($tokenFile . '.lastrefresh', (string) time(), LOCK_EX);
    $log('SUCCESS: refreshed token; http_code=' . $httpCode);
    return ['ok' => true, 'message' => 'Token refreshed', 'payload' => $payload];
}
