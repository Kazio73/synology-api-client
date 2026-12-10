<?php

namespace Kazio73\SynologyApiClient\Client;

/**
 * Abstract Class Client.
 */
abstract class Client
{

    public const PROTOCOL_HTTP = 'http';

    public const PROTOCOL_HTTPS = 'https';

    public const API_NAMESPACE = 'SYNO';

    public const API_SERVICE_NAME = 'API';

    public const MY = '/mydrive';

    public const TEAM = '/team-folders';

    public const CONNECT_TIMEOUT = 2000;
    public const REQUEST_TIMEOUT = 300000;

    private $_protocol = self::PROTOCOL_HTTP;

    private $_port = 80;

    private $_sid;

    private ?string $_deviceId = null;

    private bool $_usesModernAuth = false;

    private $_sessionName = 'FileStation';

    private $_address = '';

    private $_version = 1;

    private $_serviceName;

    private $_namespace;

    private $_debug = false;

    private bool $_verifySSL;

    private ?int $_responseHttpStatus = null;

    // CURLE_PEER_FAILED_VERIFICATION in libcurl.
    private const CURL_PEER_VERIFICATION_ERROR = 60;

    public static $_errorCodes = [
        100 => 'Unknown error',
        101 => 'No parameter of API, method or version',
        102 => 'The requested API does not exist',
        103 => 'The requested method does not exist',
        104 => 'The requested version does not support the functionality',
        105 => 'The logged in session does not have permission',
        106 => 'Session timeout',
        107 => 'Session interrupted by duplicate login',
        400 => 'No such account or incorrect password',
        401 => 'Guest account disabled',
        402 => 'Account disabled',
        403 => 'Wrong password',
        404 => 'Permission denied',
        408 => 'No such file or directory'
    ];

    private const AUTH_ERROR_MESSAGES = [
        400 => 'No such account or incorrect password',
        401 => 'Account disabled',
        402 => 'Permission denied',
        403 => 'Two-step verification code required',
        404 => 'Failed to authenticate two-step verification code',
        406 => 'Two-step verification is enforced',
        407 => 'Source IP address is blocked',
        408 => 'Expired password cannot be changed',
        409 => 'Password has expired',
        410 => 'Password must be changed',
    ];

    /**
     * Setup API
     *
     * @param string $serviceName
     * @param string $namespace
     * @param string $address
     * @param int $port
     * @param string $protocol
     * @param int $version
     * @param bool|int $verifySSL Enable TLS verification with true or legacy value 2.
     */
    public function __construct(
        $serviceName,
        $namespace,
        $address,
        $port = null,
        $protocol = self::PROTOCOL_HTTP,
        $version = 1,
        $verifySSL = false
    )
    {
        $this->_serviceName = $serviceName;
        $this->_namespace = $namespace;
        $this->_address = $address;
        $this->_verifySSL = (bool)$verifySSL;
        if ($port !== null && is_numeric($port)) {
            $this->_port = (int)$port;
        }

        if (!empty($protocol)) {
            $this->_protocol = $protocol;
        }

        $this->_version = $version;
    }

    /**
     * Get the base URL
     *
     * @return string
     */
    protected function getBaseUrl(): string
    {
        return $this->_protocol . '://' . $this->_address . ':' . $this->_port . '/webapi/';
    }

    /**
     * Process a request and return its data, a success flag or downloaded bytes.
     *
     * @param string $service
     * @param string $api
     * @param string $path
     * @param string $method
     * @param array $params
     * @param int|null $version
     * @param string $httpMethod
     * @param string|null $file
     * @return array|true|string
     * @throws SynologyException
     */
    protected function request($service, $api, $path, $method, #[\SensitiveParameter] array $params = array(), $version = null, $httpMethod = 'get', $file = null)
    {
        $isAuthRequest = $service === 'API' && $api === 'Auth';
        if ($this->isConnected() && !($isAuthRequest && $method === 'login')) {
            $params['_sid'] = $this->getSessionId();
        }

        $params['api'] = $this->_namespace . '.' . $service . '.' . $api;
        $params['version'] = ((int)$version > 0) ? (int)$version : $this->_version;
        $params['method'] = $method;

        $options = [
            CURLOPT_HEADER => 0,
            CURLOPT_RETURNTRANSFER => 1,
            CURLOPT_CONNECTTIMEOUT_MS => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT_MS => self::REQUEST_TIMEOUT,
            CURLOPT_SSL_VERIFYHOST => $this->_verifySSL ? 2 : 0,
            CURLOPT_SSL_VERIFYPEER => $this->_verifySSL,
        ];

        $apiName = $params['api'];
        if ($httpMethod !== 'post') {
            $options[CURLOPT_URL] = $this->getBaseUrl() . $path . '?' . http_build_query($params);
        } else {
            $sid = $this->getSessionId();
            try {
                $contents = $file ? @file_get_contents($file) : false;
            } catch (\TypeError | \ValueError) {
                $contents = false;
            }
            if ($contents === false) {
                throw new SynologyException('Unable to read the file for upload');
            }

            $apiName = 'SYNO.FileStation.Upload';
            $getParam = [
                'api' => $apiName,
                'method' => $params['method'],
                'version' => $params['version'],
                '_sid' => $sid,
            ];
            $options[CURLOPT_URL] = $this->getBaseUrl() . $path . '?' . http_build_query($getParam);

            unset($params['method'], $params['api'], $params['version'], $params['_sid']);
            $params['size'] = strlen($contents);
            $boundary = uniqid();
            $delimiter = '--' . $boundary;
            $postData = $this->buildDataFiles($boundary, $params, [$params['filename'] => $contents]);
            $options[CURLOPT_POST] = 1;
            $options[CURLOPT_POSTFIELDS] = $postData;
            $options[CURLOPT_HTTPHEADER] = [
                "Content-Type: multipart/form-data; boundary=" . $delimiter,
                "Content-Length: " . strlen($postData),
            ];
            $options[CURLOPT_COOKIE] = 'sid=' . $sid;
        }

        $isDownload = $method === 'download';
        $isAttachment = false;
        if ($isDownload) {
            $options[CURLOPT_HEADERFUNCTION] = static function ($handle, string $header) use (&$isAttachment): int {
                if (str_starts_with($header, 'HTTP/')) {
                    $isAttachment = false;
                } elseif (preg_match('/^Content-Disposition:\s*attachment\b/i', $header)) {
                    $isAttachment = true;
                }

                return strlen($header);
            };
        }

        $this->log($apiName, 'Requested API');
        $this->log($method, 'Method');

        $ch = curl_init();
        if ($ch === false) {
            throw new SynologyException('Unable to initialize the connection', category: SynologyException::CATEGORY_TRANSPORT);
        }

        try {
            if (!curl_setopt_array($ch, $options)) {
                throw new SynologyException(
                    'Unable to configure the connection',
                    category: SynologyException::CATEGORY_TRANSPORT,
                    curlErrno: curl_errno($ch) ?: null
                );
            }
            $result = curl_exec($ch);
            $error = curl_errno($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE) ?: null;
        } catch (\ValueError) {
            throw new SynologyException('Unable to configure the connection', category: SynologyException::CATEGORY_TRANSPORT);
        } finally {
            unset($ch);
        }

        $this->log($status ?? 0, 'Response code');
        if ($result === false || $error !== CURLE_OK) {
            [$message, $category] = match ($error) {
                self::CURL_PEER_VERIFICATION_ERROR => ['TLS certificate verification failed', SynologyException::CATEGORY_TLS_VERIFICATION],
                CURLE_OPERATION_TIMEDOUT => ['Connection timeout', SynologyException::CATEGORY_TIMEOUT],
                default => ['Connection error', SynologyException::CATEGORY_TRANSPORT],
            };
            throw new SynologyException($message, category: $category, curlErrno: $error ?: null, httpStatus: $status);
        }

        // An attachment can contain JSON that resembles an API error.
        $data = null;
        if (!$isDownload || ((!$isAttachment || $status !== 200) && str_starts_with(ltrim($result), '{'))) {
            $data = json_decode($result, true);
            if (($data['success'] ?? null) === false) {
                $this->parseRequest($data, $isAuthRequest, $status);
            }
        }

        if ($status !== 200) {
            throw new SynologyException(
                'Unexpected HTTP status: ' . ($status ?? 0),
                category: SynologyException::CATEGORY_HTTP_STATUS,
                httpStatus: $status
            );
        }

        $payload = $isDownload ? $result : $this->parseRequest($data, $isAuthRequest, $status);
        $this->_responseHttpStatus = $status;

        return $payload;
    }

    /**
     * Request data for an operation that requires an array payload.
     *
     * @return array
     * @throws SynologyException
     */
    protected function requestArray($service, $api, $path, $method, #[\SensitiveParameter] array $params = array(), $version = null): array
    {
        $this->_responseHttpStatus = null;
        $data = $this->request($service, $api, $path, $method, $params, $version);
        if (!is_array($data)) {
            throw new SynologyException('Missing data in the Synology response', category: SynologyException::CATEGORY_INVALID_RESPONSE, httpStatus: $this->_responseHttpStatus);
        }

        return $data;
    }

    /**
     * @param $boundary
     * @param $fields
     * @param $files
     *
     * @return string
     */
    private function buildDataFiles($boundary, $fields, $files): string
    {
        $data = '';
        $eol = "\r\n";

        $delimiter = '--' . $boundary;

        foreach ($fields as $name => $content) {
            $data .= "--" . $delimiter . $eol
                . 'Content-Disposition: form-data; name="' . $name . "\"" . $eol . $eol
                . $content . $eol;
        }

        foreach ($files as $name => $content) {
            $data .= "--" . $delimiter . $eol
                . 'Content-Disposition: form-data; name="file"; filename="' . $name . '"' . $eol
                //. 'Content-Type: image/png'.$eol
                . 'Content-Type: application/octet-stream' . $eol;

            $data .= $eol;
            $data .= $content . $eol;
        }
        $data .= "--" . $delimiter . "--" . $eol;

        return $data;
    }

    /**
     * Validate the decoded API response and unwrap its payload.
     *
     * @return array|true
     * @throws SynologyException
     */
    private function parseRequest(#[\SensitiveParameter] mixed $data, bool $isAuthRequest, ?int $status): array|true
    {
        if (!is_array($data) || !is_bool($data['success'] ?? null)) {
            throw new SynologyException('Invalid Synology response', category: SynologyException::CATEGORY_INVALID_RESPONSE, httpStatus: $status);
        }

        if (!$data['success']) {
            $code = $data['error']['code'] ?? null;
            if (is_string($code) && (string)(int)$code === $code) {
                $code = (int)$code;
            }
            if (!is_int($code)) {
                throw new SynologyException('Missing or invalid error code in the Synology response', category: SynologyException::CATEGORY_INVALID_RESPONSE, httpStatus: $status);
            }

            $message = $isAuthRequest && $code >= 400
                ? (self::AUTH_ERROR_MESSAGES[$code] ?? 'Unknown Synology API error')
                : (self::$_errorCodes[$code] ?? null);
            throw new SynologyException($message, $code, SynologyException::CATEGORY_API, httpStatus: $status);
        }

        if (isset($data['error'])) {
            throw new SynologyException('Invalid Synology response', category: SynologyException::CATEGORY_INVALID_RESPONSE, httpStatus: $status);
        }

        $payload = $data['data'] ?? true;
        if ($payload !== true && !is_array($payload)) {
            throw new SynologyException('Invalid data in the Synology response', category: SynologyException::CATEGORY_INVALID_RESPONSE, httpStatus: $status);
        }

        return $payload;
    }

    /**
     * Escape param string
     *
     * @param string $param
     * @return string
     */
    protected function escapeParam(string $param) :string
    {
        // Escape backslashes and commas.
        $param = str_replace('\\', '\\\\', $param);
        $param = str_replace(',', '\,', $param);

        return $param;
    }

    /**
     * Activate the debug mode
     *
     * @return Client
     */
    public function activateDebug(): Client
    {
        $this->_debug = true;

        return $this;
    }

    /**
     * Log different data
     *
     * @param mixed $value
     * @param string $key
     */
    protected function log($value, $key = null): void
    {
        if ($this->_debug) {
            if ($key != null) {
                echo $key . ': ';
            }

            if (is_object($value) || is_array($value)) {
                $value = PHP_EOL . print_r($value, true);
            }

            echo $value . PHP_EOL;
        }
    }

    /**
     * Get a list of Service and Apis
     *
     * @return array
     * @throws SynologyException
     */
    public function getAvailableApi(): array
    {
        return $this->requestArray('API', 'Info', 'query.cgi', 'query', array('query' => 'all'));
    }

    /**
     * Connect to Synology
     *
     * @param string $username
     * @param string $password
     * @param string|null $sessionName Defaults to the current session name, initially FileStation.
     * @param string|null $otpCode A one-time code, including any leading zeroes.
     * @param bool $enableDeviceToken Register a trusted device during an OTP login.
     * @param string|null $deviceName The device name used to register or reuse a trusted device.
     * @param string|null $deviceId The identifier returned when the trusted device was registered.
     * @return Client The connected client.
     * @throws SynologyException
     */
    public function connect(
        #[\SensitiveParameter] $username,
        #[\SensitiveParameter] $password,
        #[\SensitiveParameter] $sessionName = null,
        #[\SensitiveParameter] ?string $otpCode = null,
        bool $enableDeviceToken = false,
        #[\SensitiveParameter] ?string $deviceName = null,
        #[\SensitiveParameter] ?string $deviceId = null
    ): Client
    {
        if ($otpCode !== null && trim($otpCode) === '') {
            throw new SynologyException('The one-time authentication code must not be empty');
        }

        if ($enableDeviceToken || $deviceId !== null) {
            if ($deviceName === null || trim($deviceName) === '') {
                throw new SynologyException('A trusted device name is required');
            }
            if ($enableDeviceToken && ($otpCode === null || $deviceId !== null)) {
                throw new SynologyException('Registering a trusted device requires a one-time authentication code');
            }
            if ($deviceId !== null && ($otpCode !== null || trim($deviceId) === '')) {
                throw new SynologyException('Reusing a trusted device requires its device ID without a one-time code');
            }
        } elseif ($deviceName !== null) {
            throw new SynologyException('A device name requires trusted device registration or a device ID');
        }

        $sessionName = empty($sessionName) ? $this->_sessionName : $sessionName;
        $options = array(
            'account' => $username,
            'passwd' => $password,
            'session' => $sessionName,
            'format' => 'sid'
        );
        if ($otpCode !== null) {
            $options['otp_code'] = $otpCode;
        }
        if ($enableDeviceToken) {
            $options['enable_device_token'] = 'yes';
            $options['device_name'] = $deviceName;
        } elseif ($deviceId !== null) {
            $options['device_name'] = $deviceName;
            $options['device_id'] = $deviceId;
        }

        // The DSM guide documents trusted device parameters from Auth version 6.
        $usesModernAuth = $otpCode !== null || $deviceId !== null;
        $this->_responseHttpStatus = null;
        $data = $this->request('API', 'Auth', $usesModernAuth ? 'entry.cgi' : 'auth.cgi', 'login', $options, $usesModernAuth ? 6 : 3);

        $sid = is_array($data) ? ($data['sid'] ?? null) : null;
        if (!is_string($sid) || $sid === '' || preg_match('/[\s\x00-\x1f\x7f]/', $sid)) {
            throw new SynologyException('Missing or invalid session ID in the Synology login response', category: SynologyException::CATEGORY_INVALID_RESPONSE, httpStatus: $this->_responseHttpStatus);
        }

        $did = $enableDeviceToken ? ($data['did'] ?? null) : null;
        if ($did === '') {
            $did = null;
        }
        if ($did !== null && (!is_string($did) || preg_match('/[\s\x00-\x1f\x7f]/', $did))) {
            throw new SynologyException('Invalid device ID in the Synology login response', category: SynologyException::CATEGORY_INVALID_RESPONSE, httpStatus: $this->_responseHttpStatus);
        }

        $this->_sid = $sid;
        $this->_sessionName = $sessionName;
        $this->_deviceId = $did;
        $this->_usesModernAuth = $usesModernAuth;

        return $this;
    }

    /**
     * Logout from Synology and clear the session after a successful response.
     *
     * @return Client The same client, also when no session is open.
     * @throws SynologyException
     */
    public function disconnect(): Client
    {
        if (!$this->isConnected()) {
            return $this;
        }

        $this->request('API', 'Auth', $this->_usesModernAuth ? 'entry.cgi' : 'auth.cgi', 'logout', array(
            'session' => $this->_sessionName
        ), $this->_usesModernAuth ? 6 : null);
        $this->_sid = null;
        $this->_deviceId = null;
        $this->_usesModernAuth = false;

        return $this;
    }

    /**
     * Return the device ID issued during explicit registration for the current session.
     *
     * @return string|null The issued device ID, if Synology returned one.
     */
    public function getDeviceId(): ?string
    {
        return $this->_deviceId;
    }

    /**
     * Return Session Id
     *
     * @return string
     * @throws SynologyException
     */
    public function getSessionId(): string
    {
        if ($this->_sid !== null) {
            return $this->_sid;
        }

        throw new SynologyException('Missing session');
    }

    /**
     * Return true if connected
     *
     * @return boolean
     */
    public function isConnected(): bool
    {
        return null !== $this->_sid;
    }

    /**
     * Return Session Name
     *
     * @return string
     */
    public function getSessionName(): string
    {
        return $this->_sessionName;
    }

    /**
     * Attempt logout during cleanup. Explicit disconnect() reports logout errors.
     */
    public function __destruct()
    {
        if ($this->_sid !== null) {
            try {
                $this->disconnect();
            } catch (SynologyException) {
                // Cleanup can run after an explicit logout has already failed.
            }
        }
    }
}
