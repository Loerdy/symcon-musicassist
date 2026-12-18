<?php
declare(strict_types=1);

// HTTP-Fehlerantwort von Music Assistant; die Meldung bleibt unverändert, HTTP-Code und Begründung kommen hinzu.
class MusicAssistantApiException extends Exception
{
    private int $httpCode;
    private string $details;

    public function __construct(string $message, int $httpCode, string $details)
    {
        parent::__construct($message);
        $this->httpCode = $httpCode;
        $this->details = $details;
    }

    public function getHttpCode(): int
    {
        return $this->httpCode;
    }

    public function getDetails(): string
    {
        return $this->details;
    }
}

trait MusicAssistantApi
{
    private const MA_ERROR_DETAILS_MAX_LENGTH = 200;

    // IPv6-Literale müssen in HTTP- und WebSocket-URLs geklammert werden.
    private function maUrlHost(): string
    {
        $host = trim($this->ReadPropertyString('Host'));
        if (strpos($host, ':') !== false && $host[0] !== '[') {
            $host = '[' . $host . ']';
        }
        return $host;
    }

    private function maBaseUrl(): string
    {
        $port = (int)$this->ReadPropertyInteger('Port');
        return sprintf('http://%s:%d', $this->maUrlHost(), $port);
    }

    private function maApiUrl(): string
    {
        return $this->maBaseUrl() . '/api';
    }

    private function maNextMessageId(): string
    {
        if (!IPS_SemaphoreEnter($this->maMessageIdSemaphoreName(), 1000)) {
            throw new Exception('MA message ID semaphore timeout');
        }
        try {
            $id = (int)$this->GetBuffer('MsgId');
            $id++;
            $this->SetBuffer('MsgId', (string)$id);
            return (string)$id;
        } finally {
            IPS_SemaphoreLeave($this->maMessageIdSemaphoreName());
        }
    }

    private function maMessageIdSemaphoreName(): string
    {
        return 'MA_MESSAGE_ID_' . (string)$this->InstanceID;
    }

    /**
     * @return array{raw:mixed, result:mixed, success:bool, http_code:int, body:string}
     */
    protected function maCall(
        string $command,
        array $args = [],
        int $timeoutMs = 20000,
        bool $debugResponseBody = false
    ): array
    {
        $payload = [
            'message_id' => $this->maNextMessageId(),
            'command'    => $command,
            'args'       => (object)$args
        ];

        $token = trim($this->ReadPropertyString('Token'));
        $headers = [
            'Content-Type: application/json',
            'Accept: application/json'
        ];
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        $reqJson = json_encode($payload, JSON_UNESCAPED_SLASHES);
        $this->SendDebug(
            'MA Request',
            'MessageID=' . $payload['message_id'] . ' Command=' . $command . ' ArgCount=' . count($args),
            0
        );

        $response = $this->maHttpPost($this->maApiUrl(), $headers, $reqJson, $timeoutMs);
        $respBody = $response['body'];
        $httpCode = $response['http_code'];
        $err      = $response['error'];

        if ($respBody === false || $respBody === null) {
            throw new Exception('HTTP request failed: ' . $err);
        }

        $body = (string)$respBody;

        // Debug Body nicht komplett loggen (kann riesig werden) -> nur Snippet
        $trim = trim($body);
        $snippet = substr($trim, 0, 800);
        if ($debugResponseBody) {
            $this->SendDebug('MA HTTP', 'Code=' . $httpCode . ' BodySnippet=' . $snippet, 0);
        } else {
            $this->SendDebug('MA HTTP', 'Code=' . $httpCode, 0);
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            $message = 'HTTP request failed with status ' . $httpCode;
            if ($snippet !== '') {
                $message .= ' Body: ' . $snippet;
            }
            // Nur Ablehnungen (4xx) enthalten eine für Benutzer bestimmte Begründung; 5xx kann interne Details enthalten.
            $details = $httpCode >= 400 && $httpCode < 500
                ? $this->maErrorDetails(json_decode($trim, true))
                : '';
            throw new MusicAssistantApiException($message, $httpCode, $details);
        }

        if (($trim === '' && ($httpCode === 200 || $httpCode === 204)) || $trim === 'null') {
            return [
                'raw' => ['result' => null],
                'result' => null,
                'success' => true,
                'http_code' => $httpCode,
                'body' => $body
            ];
        }

        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new Exception('Invalid JSON response from Music Assistant. HTTP ' . $httpCode . ' Body: ' . $snippet);
        }

        $success = !isset($data['error']);
        $result = array_key_exists('result', $data)
            ? $data['result']
            : $data;

        return [
            'raw' => $data,
            'result' => $result,
            'success' => $success,
            'http_code' => $httpCode,
            'body' => $body
        ];
    }

    /**
     * Begründung einer Fehlerantwort (`details`, bei älteren Servern `error`) als kurze, einzeilige Klartextangabe.
     */
    private function maErrorDetails($data): string
    {
        if (!is_array($data)) {
            return '';
        }
        $details = $data['details'] ?? $data['error'] ?? null;
        if (!is_string($details)) {
            return '';
        }
        $details = preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $details);
        if (!is_string($details)) {
            return ''; // Kein gültiges UTF-8.
        }
        $details = trim($details);
        $token = trim($this->ReadPropertyString('Token'));
        if ($token !== '') {
            $details = str_replace($token, '***', $details);
        }
        if (mb_strlen($details) > self::MA_ERROR_DETAILS_MAX_LENGTH) {
            $details = rtrim(mb_substr($details, 0, self::MA_ERROR_DETAILS_MAX_LENGTH)) . '…';
        }
        return $details;
    }

    /**
     * Reiner HTTP-Transport ohne Auswertung; in Tests ersetzbar, damit maCall() ohne Netzwerk prüfbar ist.
     *
     * @return array{body:string|false, http_code:int, error:string}
     */
    protected function maHttpPost(string $url, array $headers, string|false $postFields, int $timeoutMs): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new Exception('HTTP request could not be initialized');
        }
        try {
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER     => true,
                CURLOPT_POST               => true,
                CURLOPT_HTTPHEADER         => $headers,
                CURLOPT_POSTFIELDS         => $postFields,
                CURLOPT_TIMEOUT_MS         => $timeoutMs,
                CURLOPT_CONNECTTIMEOUT_MS  => 5000,
                CURLOPT_FOLLOWLOCATION     => false
            ]);

            $respBody = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err      = (string)curl_error($ch);
        } finally {
            // curl_close() ist seit PHP 8.0 wirkungslos und ab PHP 8.5 veraltet; das Handle wird mit unset freigegeben.
            unset($ch);
        }

        return [
            'body'      => $respBody,
            'http_code' => $httpCode,
            'error'     => $err
        ];
    }
}
