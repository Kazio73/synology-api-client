<?php

namespace Kazio73\SynologyApiClient\Client {
    // Replace cURL within the client's namespace, so no request can reach the network.
    foreach ([
        'CURLOPT_HEADER' => 42,
        'CURLOPT_HEADERFUNCTION' => 20079,
        'CURLOPT_RETURNTRANSFER' => 19913,
        'CURLOPT_CONNECTTIMEOUT_MS' => 156,
        'CURLOPT_TIMEOUT_MS' => 155,
        'CURLOPT_SSL_VERIFYHOST' => 81,
        'CURLOPT_SSL_VERIFYPEER' => 64,
        'CURLOPT_URL' => 10002,
        'CURLOPT_POST' => 47,
        'CURLOPT_POSTFIELDS' => 10015,
        'CURLOPT_HTTPHEADER' => 10023,
        'CURLOPT_COOKIE' => 10022,
        'CURLINFO_HTTP_CODE' => 2097154,
        'CURLE_OK' => 0,
        'CURLE_OPERATION_TIMEDOUT' => 28,
    ] as $name => $value) {
        if (!defined($name)) {
            define($name, $value);
        }
    }

    class CurlMock
    {
        public static array $responses = [];
        public static array $requests = [];
    }

    function curl_init(): \stdClass
    {
        return new \stdClass();
    }

    function curl_setopt_array(\stdClass $handle, array $options): bool
    {
        $handle->options = $options;
        return true;
    }

    function curl_exec(\stdClass $handle): string|false
    {
        parse_str(parse_url($handle->options[CURLOPT_URL], PHP_URL_QUERY), $params);
        $params['_mock_path'] = parse_url($handle->options[CURLOPT_URL], PHP_URL_PATH);
        $params['_mock_tls'] = [
            $handle->options[CURLOPT_SSL_VERIFYHOST],
            $handle->options[CURLOPT_SSL_VERIFYPEER],
        ];
        CurlMock::$requests[] = $params;
        $handle->response = array_shift(CurlMock::$responses) ?? throw new \RuntimeException('Unexpected cURL request');
        foreach ($handle->response[3] ?? [] as $header) {
            $handle->options[CURLOPT_HEADERFUNCTION]($handle, $header);
        }

        return $handle->response[0];
    }

    function curl_errno(\stdClass $handle): int
    {
        return $handle->response[2] ?? CURLE_OK;
    }

    function curl_getinfo(\stdClass $handle, int $option): int
    {
        if ($option !== CURLINFO_HTTP_CODE) {
            throw new \RuntimeException('Unexpected cURL info option');
        }

        return $handle->response[1] ?? 200;
    }
}

namespace {
    use Kazio73\SynologyApiClient\Client\Client;
    use Kazio73\SynologyApiClient\Client\CurlMock;
    use Kazio73\SynologyApiClient\Client\DriveStationClient;
    use Kazio73\SynologyApiClient\Client\FileStationClient;
    use Kazio73\SynologyApiClient\Client\SynologyException;

    error_reporting(E_ALL);
    ini_set('zend.exception_ignore_args', '0');
    set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
        if ((error_reporting() & $severity) !== 0) {
            throw new ErrorException($message, 0, $severity, $file, $line);
        }

        return false;
    });

    require __DIR__ . '/../src/Client/SynologyException.php';
    require __DIR__ . '/../src/Client/Client.php';
    require __DIR__ . '/../src/Client/Traits/FilterData.php';
    require __DIR__ . '/../src/Client/DriveStationClient.php';
    require __DIR__ . '/../src/Client/FileStationClient.php';

    const ACCOUNT = 'mock-account';
    const PASSWORD = 'mock-password & + /';
    const SID = 'mock-sid';
    const OTP = '012345';
    const DEVICE_NAME = 'mock-device-name';
    const DEVICE_ID = 'mock-trusted-device-id';
    const LOGIN_RESPONSE = '{"success":true,"data":{"sid":"mock-sid"}}';
    const SUCCESS_RESPONSE = '{"success":true}';

    function check(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    function expectSynologyException(callable $operation, int $code, string $message): SynologyException
    {
        try {
            $operation();
        } catch (SynologyException $e) {
            check($e->getCode() === $code, 'Unexpected Synology exception code');
            check(str_contains($e->getMessage(), $message), 'Unexpected Synology exception message');
            return $e;
        }

        throw new RuntimeException('Expected SynologyException');
    }

    function verifyNoSecrets(string $output): void
    {
        foreach ([ACCOUNT, PASSWORD, urlencode(PASSWORD), SID, OTP, DEVICE_NAME, DEVICE_ID, 'account=', 'passwd=', 'session=', 'format=', '_sid=', 'otp_code=', 'enable_device_token=', 'device_name=', 'device_id=', 'auth.cgi?', 'entry.cgi?', 'http://'] as $secret) {
            check(!str_contains($output, $secret), 'Diagnostic output contained a request parameter');
        }
    }

    function checkDiagnostics(SynologyException $exception, string $category, ?int $curlErrno, ?int $httpStatus): void
    {
        $diagnostics = [$exception->getCategory(), $exception->getCurlErrno(), $exception->getHttpStatus()];
        check($diagnostics === [$category, $curlErrno, $httpStatus], 'Unexpected exception diagnostics');
        verifyNoSecrets($exception->getMessage() . (string)$exception . json_encode($diagnostics));
    }

    $tests = [
        'TLS verifies hostname and peer for true and legacy 2' => static function (): void {
            CurlMock::$responses = array_fill(0, 3, ['{"success":true,"data":{}}']);
            (new DriveStationClient('nas.example.test', 5001, 'https', verifySSL: true))->getAvailableApi();
            (new FileStationClient('nas.example.test', 5001, 'https', verifySSL: 2))->getAvailableApi();
            (new FileStationClient('nas.example.test'))->getAvailableApi();
            check(array_column(CurlMock::$requests, '_mock_tls') === [[2, true], [2, true], [0, false]], 'Unexpected TLS verification options');
        },
        'certificate verification failure keeps numeric diagnostics and never retries' => static function (): void {
            $client = new DriveStationClient('nas.example.test', 5001, 'https', verifySSL: true);
            CurlMock::$responses = [[false, 0, 60]];
            $exception = expectSynologyException(
                fn () => $client->connect(ACCOUNT, PASSWORD, deviceName: DEVICE_NAME, deviceId: DEVICE_ID),
                0,
                'TLS certificate verification failed'
            );
            checkDiagnostics($exception, SynologyException::CATEGORY_TLS_VERIFICATION, 60, null);
            check(count(CurlMock::$requests) === 1 && CurlMock::$requests[0]['_mock_tls'] === [2, true], 'Certificate failure must not retry or relax verification');
        },
        'custom request without HTTP does not report an invented status' => static function (): void {
            $client = new class ('nas.example.test') extends DriveStationClient {
                protected function request($service, $api, $path, $method, #[\SensitiveParameter] array $params = array(), $version = null, $httpMethod = 'get', $file = null)
                {
                    if ($method === 'login') {
                        return true;
                    }

                    return parent::request($service, $api, $path, $method, $params, $version, $httpMethod, $file);
                }
            };
            CurlMock::$responses = [['{"success":true,"data":{}}']];
            check($client->getAvailableApi() === [], 'Expected the first request to use cURL');
            $error = expectSynologyException(fn () => $client->connect(ACCOUNT, PASSWORD), 0, 'invalid session ID');
            checkDiagnostics($error, SynologyException::CATEGORY_INVALID_RESPONSE, null, null);
        },
        'login and logout use the same default session name' => static function (Client $client): void {
            CurlMock::$responses = [[LOGIN_RESPONSE], [SUCCESS_RESPONSE]];
            check($client->connect(ACCOUNT, PASSWORD) === $client, 'Login must return the client');
            check($client->isConnected() && $client->getSessionId() === SID, 'Expected a validated session ID');
            check($client->getSessionName() === 'FileStation', 'Expected the default session name');
            check($client->disconnect() === $client && !$client->isConnected(), 'Expected logout to clear the session');
            check($client->disconnect() === $client && count(CurlMock::$requests) === 2, 'Expected logout without a session to skip cURL');
            [$login, $logout] = CurlMock::$requests;
            check($login['session'] === 'FileStation' && $logout['session'] === 'FileStation', 'Session name mismatch');
            check($login['format'] === 'sid' && $logout['_sid'] === SID, 'Expected SID authentication');
            check($login['version'] === '3' && $login['_mock_path'] === '/webapi/auth.cgi', 'Expected the existing password-only login endpoint');
            foreach (['otp_code', 'enable_device_token', 'device_name', 'device_id'] as $option) {
                check(!isset($login[$option]), 'Password-only login sent a 2FA parameter');
            }
        },
        'OTP login uses Auth v6 without enabling a device token' => static function (Client $client): void {
            CurlMock::$responses = [
                ['{"success":true,"data":{"sid":"mock-sid","did":"mock-trusted-device-id"}}'],
                [SUCCESS_RESPONSE],
            ];
            check($client->connect(ACCOUNT, PASSWORD, otpCode: OTP) === $client, 'Expected OTP login to return the client');
            check($client->getDeviceId() === null, 'Plain OTP login exposed an unsolicited device ID');
            $client->disconnect();
            [$login, $logout] = CurlMock::$requests;
            check($login['otp_code'] === OTP, 'OTP must retain leading zeroes');
            check(!isset($login['enable_device_token']) && !isset($login['device_id']) && !isset($login['device_name']), 'OTP must not enable a trusted device');
            check($login['_mock_path'] === '/webapi/entry.cgi' && $login['version'] === '6', 'Expected the DSM login endpoint and version');
            check($logout['_mock_path'] === '/webapi/entry.cgi' && $logout['version'] === '6' && $logout['_sid'] === SID, 'Expected matching DSM logout and session ID');
        },
        'trusted device registration and reuse redact all credentials' => static function (Client $client): void {
            CurlMock::$responses = [
                ['{"success":true,"data":{"sid":"mock-sid","did":"mock-trusted-device-id"}}'],
                ['{"success":false,"error":{"code":404,"message":"012345 mock-trusted-device-id mock-sid"}}'],
                [SUCCESS_RESPONSE],
                ['{"success":false,"error":{"code":403,"message":"mock-trusted-device-id"}}'],
                [LOGIN_RESPONSE],
                [SUCCESS_RESPONSE],
            ];
            $client->activateDebug();
            ob_start();
            try {
                $client->connect(ACCOUNT, PASSWORD, otpCode: OTP, enableDeviceToken: true, deviceName: DEVICE_NAME);
                $deviceId = $client->getDeviceId();
                check($deviceId === DEVICE_ID, 'Expected the issued device identifier');
                $error = expectSynologyException(
                    fn () => $client->connect(ACCOUNT, PASSWORD, otpCode: OTP),
                    404,
                    'Failed to authenticate two-step verification code'
                );
                check($client->getDeviceId() === DEVICE_ID && $client->getSessionId() === SID, 'A failed replacement login changed the active enrollment');
                $client->disconnect();
                check($client->getDeviceId() === null, 'Expected logout to clear the device identifier');
                $reuseError = expectSynologyException(
                    fn () => $client->connect(ACCOUNT, PASSWORD, deviceName: DEVICE_NAME, deviceId: $deviceId),
                    403,
                    'Two-step verification code required'
                );
                $client->connect(ACCOUNT, PASSWORD, deviceName: DEVICE_NAME, deviceId: $deviceId);
                check($client->isConnected(), 'Expected trusted device login to establish a session');
                $client->disconnect();
            } finally {
                $debug = ob_get_clean();
            }
            [$enrollment, $rejected, , , $reuse] = CurlMock::$requests;
            check($enrollment['enable_device_token'] === 'yes' && $enrollment['otp_code'] === OTP, 'Expected explicit enrollment with OTP');
            check($enrollment['device_name'] === DEVICE_NAME && !isset($enrollment['device_id']), 'Expected the enrollment device name');
            check($rejected['otp_code'] === OTP, 'Expected the rejected OTP on the wire');
            check($reuse['device_name'] === DEVICE_NAME && $reuse['device_id'] === DEVICE_ID, 'Expected trusted device credentials');
            check(!isset($reuse['otp_code']) && !isset($reuse['enable_device_token']), 'Reuse must not enroll a new device');
            check($reuse['version'] === '6' && $reuse['_mock_path'] === '/webapi/entry.cgi', 'Expected Auth v6 for device reuse');
            check(str_contains($debug, 'SYNO.API.Auth'), 'Expected diagnostic metadata');
            checkDiagnostics($error, SynologyException::CATEGORY_API, null, 200);
            checkDiagnostics($reuseError, SynologyException::CATEGORY_API, null, 200);
            verifyNoSecrets($debug . $error . $reuseError);
        },
        'enrollment with no device ID still establishes the validated session' => static function (Client $client): void {
            CurlMock::$responses = [[LOGIN_RESPONSE], [SUCCESS_RESPONSE]];
            $client->connect(ACCOUNT, PASSWORD, otpCode: OTP, enableDeviceToken: true, deviceName: DEVICE_NAME);
            check($client->isConnected() && $client->getDeviceId() === null, 'Expected a session without an issued device ID');
            $client->disconnect();
        },
        'device ID cannot establish a session without a valid SID' => static function (Client $client): void {
            CurlMock::$responses = [['{"success":true,"data":{"did":"mock-trusted-device-id"}}']];
            $error = expectSynologyException(
                fn () => $client->connect(ACCOUNT, PASSWORD, otpCode: OTP, enableDeviceToken: true, deviceName: DEVICE_NAME),
                0,
                'invalid session ID'
            );
            check(!$client->isConnected() && $client->getDeviceId() === null, 'Incomplete login must not expose a device ID');
            verifyNoSecrets((string)$error);
        },
        'a malformed device ID is rejected before storing the session' => static function (Client $client): void {
            CurlMock::$responses = [['{"success":true,"data":{"sid":"mock-sid","did":[]}}']];
            expectSynologyException(
                fn () => $client->connect(ACCOUNT, PASSWORD, otpCode: OTP, enableDeviceToken: true, deviceName: DEVICE_NAME),
                0,
                'Invalid device ID'
            );
            check(!$client->isConnected() && $client->getDeviceId() === null, 'Invalid device ID must not leave partial login state');
        },
        'invalid combinations never reach cURL' => static function (Client $client): void {
            expectSynologyException(fn () => $client->connect(ACCOUNT, PASSWORD, enableDeviceToken: true, deviceName: DEVICE_NAME), 0, 'requires a one-time');
            expectSynologyException(fn () => $client->connect(ACCOUNT, PASSWORD, deviceId: DEVICE_ID), 0, 'device name is required');
            expectSynologyException(fn () => $client->connect(ACCOUNT, PASSWORD, otpCode: OTP, deviceName: DEVICE_NAME, deviceId: DEVICE_ID), 0, 'without a one-time code');
            check(CurlMock::$requests === [], 'Invalid options started a request');
        },
        'custom session name and safe debugging' => static function (Client $client): void {
            CurlMock::$responses = [[LOGIN_RESPONSE], [SUCCESS_RESPONSE], ['mock response with ' . PASSWORD, 500]];
            $client->activateDebug();
            ob_start();
            try {
                $client->connect(ACCOUNT, PASSWORD, 'CustomSession')->disconnect();
                $e = expectSynologyException(fn () => $client->connect(ACCOUNT, PASSWORD), 0, 'HTTP status: 500');
            } finally {
                $output = ob_get_clean();
            }
            [$login, $logout, $retry] = CurlMock::$requests;
            check($login['account'] === ACCOUNT && $login['passwd'] === PASSWORD, 'Expected unchanged wire credentials');
            check($login['session'] === 'CustomSession' && $logout['session'] === 'CustomSession' && $retry['session'] === 'CustomSession', 'Expected the custom session name on the wire');
            check(str_contains($output, 'SYNO.API.Auth') && str_contains($output, '500'), 'Expected useful request metadata');
            verifyNoSecrets($output . $e);
            check(!str_contains($output . $e, 'CustomSession'), 'Diagnostic output contained the session name');
        },
        'failed replacement login keeps the existing session' => static function (Client $client): void {
            CurlMock::$responses = [[LOGIN_RESPONSE], ['{"success":false,"error":{"code":403}}'], [SUCCESS_RESPONSE]];
            $client->connect(ACCOUNT, PASSWORD, 'ActiveSession');
            expectSynologyException(fn () => $client->connect(ACCOUNT, PASSWORD, 'Replacement'), 403, 'Two-step verification');
            check($client->getSessionId() === SID && $client->getSessionName() === 'ActiveSession', 'Existing session changed after failed login');
            $client->disconnect();
            check(!isset(CurlMock::$requests[1]['_sid']), 'Login sent the existing session ID');
            check(CurlMock::$requests[2]['session'] === 'ActiveSession', 'Logout did not use the active session');
        },
        'Drive and File Station return data arrays and reject missing payloads' => static function (Client $client): void {
            $fileStation = new FileStationClient('nas.example.test');
            CurlMock::$responses = [
                ['{"success":true,"data":{"items":[]}}'],
                ['{"success":true,"data":{"shares":[]}}'],
                [SUCCESS_RESPONSE],
                ['{"success":true,"data":false}'],
                ['{"success":false,"error":{"code":404}}'],
            ];
            check($client->getDir() === ['items' => []], 'Expected unwrapped Drive data');
            check(json_decode(CurlMock::$requests[0]['path'], true) === '/mydrive', 'Expected the default Drive root');
            check($fileStation->getShares() === ['shares' => []], 'Expected unwrapped File Station data');
            expectSynologyException(fn () => $client->getAvailableApi(), 0, 'Missing data');
            expectSynologyException(fn () => $fileStation->getList(), 0, 'Invalid data');
            $error = expectSynologyException(fn () => $fileStation->getShares(), 404, 'Permission denied');
            checkDiagnostics($error, SynologyException::CATEGORY_API, null, 200);
        },
        'a mutation returns true and a download returns file bytes' => static function (Client $client): void {
            $fileStation = new FileStationClient('nas.example.test');
            $jsonFile = '{"success":false,"error":{"code":408}}';
            CurlMock::$responses = [
                [SUCCESS_RESPONSE],
                ["mock file\x00"],
                [''],
                [$jsonFile, 200, CURLE_OK, ["Content-Disposition: attachment; filename=test.json\r\n"]],
                [$jsonFile],
            ];
            check($fileStation->delete('/mock') === true, 'Expected a success acknowledgement');
            check($fileStation->download('/mock') === "mock file\x00", 'Expected the original file bytes');
            check($fileStation->download('/empty') === '', 'Expected support for empty files');
            check($fileStation->download('/fixture.json', 'download') === $jsonFile, 'Expected JSON attachments to remain intact');
            expectSynologyException(fn () => $fileStation->download('/missing'), 408, 'No such file');
        },
        'File Station path lookup and upload use the normal request path' => static function (): void {
            $fileStation = new FileStationClient('nas.example.test');
            $file = tmpfile();
            check($file !== false, 'Unable to create the upload fixture');
            try {
                fwrite($file, 'mock file contents');
                $path = 'php://filter/read=string.toupper/resource=' . stream_get_meta_data($file)['uri'];
                CurlMock::$responses = [
                    [LOGIN_RESPONSE],
                    ['{"success":true,"data":{"files":[]}}'],
                    [SUCCESS_RESPONSE],
                    [SUCCESS_RESPONSE],
                ];
                $fileStation->connect(ACCOUNT, PASSWORD);
                check($fileStation->getPathInfo(['/mock']) === ['files' => []], 'Expected path data');
                check($fileStation->uploadFile($path, 'mock.txt') === true, 'Expected an upload acknowledgement for a readable PHP stream');
                expectSynologyException(fn () => $fileStation->uploadFile('', 'mock.txt'), 0, 'Unable to read');
                $fileStation->disconnect();
                check(CurlMock::$requests[2]['_sid'] === SID, 'Expected the active session on upload');
            } finally {
                fclose($file);
            }
        },
        'explicit logout reports failures and permits retry' => static function (Client $client): void {
            CurlMock::$responses = [
                [LOGIN_RESPONSE],
                ['{"success":false,"error":{"code":106}}'],
                ['{"success":false,"error":{"code":402}}'],
                [SUCCESS_RESPONSE],
            ];
            $client->connect(ACCOUNT, PASSWORD);
            expectSynologyException(fn () => $client->disconnect(), 106, 'Session timeout');
            expectSynologyException(fn () => $client->disconnect(), 402, 'Permission denied');
            check($client->isConnected(), 'Expected the session state to survive a failed logout');
            $client->disconnect();
        },
    ];

    $loginFailures = [
        'OTP required' => [['{"success":false,"error":{"code":403}}'], 403, 'Two-step verification code required'],
        'authentication declined' => [['{"success":false,"error":{"code":400,"message":"mock-sid mock-account"}}'], 400, 'incorrect password'],
        'expired password uses the authentication error map' => [['{"success":false,"error":{"code":408}}'], 408, 'Expired password'],
        'unknown API error' => [['{"success":false,"error":{"code":"9876","message":"mock-sid"}}'], 9876, 'Unknown Synology API error'],
        'missing error code' => [['{"success":false,"error":{}}'], 0, 'invalid error code'],
        'invalid error code' => [['{"success":false,"error":{"code":[]}}'], 0, 'invalid error code'],
        'missing SID' => [[SUCCESS_RESPONSE], 0, 'invalid session ID'],
        'empty SID' => [['{"success":true,"data":{"sid":""}}'], 0, 'invalid session ID'],
        'wrong SID type' => [['{"success":true,"data":{"sid":123}}'], 0, 'invalid session ID'],
        'SID with control characters' => [['{"success":true,"data":{"sid":"mock\r\nsid"}}'], 0, 'invalid session ID'],
        'conflicting success and error fields' => [['{"success":true,"data":{"sid":"mock-sid"},"error":{"code":403}}'], 0, 'Invalid Synology response'],
        'malformed success payload' => [['{"success":true,"data":"mock-sid"}'], 0, 'Invalid data'],
        'malformed response structure' => [['{"success":"true","data":{"sid":"mock-sid"}}'], 0, 'Invalid Synology response'],
        'JSON scalar' => [['true'], 0, 'Invalid Synology response'],
        'invalid JSON' => [['{"success":'], 0, 'Invalid Synology response'],
        'empty API response' => [[''], 0, 'Invalid Synology response'],
        'cURL failure' => [[false, 0, 7], 0, 'Connection error', SynologyException::CATEGORY_TRANSPORT, 7],
        'cURL timeout after HTTP headers' => [[false, 200, CURLE_OPERATION_TIMEDOUT], 0, 'Connection timeout', SynologyException::CATEGORY_TIMEOUT, CURLE_OPERATION_TIMEDOUT],
        'unexpected HTTP response' => [['upstream error', 502], 0, 'HTTP status: 502', SynologyException::CATEGORY_HTTP_STATUS],
        'HTTP 403 without DSM error code' => [[PASSWORD . OTP . SID . DEVICE_ID, 403], 0, 'HTTP status: 403', SynologyException::CATEGORY_HTTP_STATUS],
        'missing HTTP status' => [['', 0], 0, 'HTTP status: 0', SynologyException::CATEGORY_HTTP_STATUS],
        'HTTP 404 without DSM error code' => [['not found', 404], 0, 'HTTP status: 404', SynologyException::CATEGORY_HTTP_STATUS],
        'API code on an HTTP error' => [['{"success":false,"error":{"code":404}}', 403], 404, 'two-step verification code'],
    ];

    foreach ($loginFailures as $name => $case) {
        [$response, $code, $message] = $case;
        $category = $case[3] ?? ($code === 0 ? SynologyException::CATEGORY_INVALID_RESPONSE : SynologyException::CATEGORY_API);
        $curlErrno = $case[4] ?? null;
        $httpStatus = ($response[1] ?? 200) ?: null;
        $tests[$name] = static function (Client $client) use ($response, $code, $message, $category, $curlErrno, $httpStatus): void {
            CurlMock::$responses = [$response];
            $e = expectSynologyException(fn () => $client->connect(ACCOUNT, PASSWORD), $code, $message);
            checkDiagnostics($e, $category, $curlErrno, $httpStatus);
            check(!$client->isConnected(), 'Failed login established a session');
            expectSynologyException(fn () => $client->getSessionId(), 0, 'Missing session');
        };
    }

    foreach ($tests as $name => $test) {
        CurlMock::$requests = [];
        $client = new DriveStationClient('nas.example.test');
        $test($client);
        unset($client);
        check(CurlMock::$responses === [], 'Not all responses were used');
        echo "PASS: $name" . PHP_EOL;
    }

    echo count($tests) . ' tests passed.' . PHP_EOL;
}
