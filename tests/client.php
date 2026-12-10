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
        foreach ([ACCOUNT, PASSWORD, urlencode(PASSWORD), SID, 'account=', 'passwd=', 'session=', 'format=', '_sid=', 'auth.cgi?', 'http://'] as $secret) {
            check(!str_contains($output, $secret), 'Diagnostic output contained a request parameter');
        }
    }

    $tests = [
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
            expectSynologyException(fn () => $fileStation->getShares(), 404, 'Permission denied');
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
            CurlMock::$responses = [[LOGIN_RESPONSE], ['{"success":false,"error":{"code":106}}'], [SUCCESS_RESPONSE]];
            $client->connect(ACCOUNT, PASSWORD);
            expectSynologyException(fn () => $client->disconnect(), 106, 'Session timeout');
            check($client->isConnected(), 'Expected the session state to survive a failed logout');
            $client->disconnect();
        },
    ];

    $loginFailures = [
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
        'cURL failure' => [[false, 0, 7], 0, 'Connection error'],
        'cURL timeout' => [[false, 0, CURLE_OPERATION_TIMEDOUT], 0, 'Connection timeout'],
        'unexpected HTTP response' => [['upstream error', 502], 0, 'HTTP status: 502'],
        'API code on an HTTP error' => [['{"success":false,"error":{"code":404}}', 403], 404, 'two-step verification code'],
    ];

    foreach ($loginFailures as $name => [$response, $code, $message]) {
        $tests[$name] = static function (Client $client) use ($response, $code, $message): void {
            CurlMock::$responses = [$response];
            $e = expectSynologyException(fn () => $client->connect(ACCOUNT, PASSWORD), $code, $message);
            verifyNoSecrets((string)$e);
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
