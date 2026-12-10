Synology FileStation Client API
=================

This PHP library uses the Synology File Station and Synology Drive APIs.

* SYNO.API:
  * connect
  * disconnect
  * getAvailableApi

* SYNO.FileStation:
  * connect
  * disconnect
  * getInfo
  * getShares
  * getObjectInfo
  * getList
  * getPathInfo
  * search
  * createFolder
  * uploadFile
  * download
  * delete
* SYNO.SynologyDrive:
  * connect
  * disconnect
  * getInfo
  * getTeamFolders
  * getMyDrive
  * getDir
  * createFolder
  * deleteFolder

Requirements
------------

Version 0.4.0 requires PHP 8.2 or newer and the cURL and JSON extensions.
Load Composer's autoloader before using either client.

Both clients accept the NAS hostname or IP address, port, protocol, default API
version and whether to verify TLS certificates. Pass the address without a
scheme or path. The default settings are HTTP, port 80, API version 1 and TLS
verification disabled. For HTTPS, pass the HTTPS port and enable certificate
verification explicitly, as in the examples below.

Connecting and disconnecting
-----------------------------

Call `connect($username, $password, $sessionName = null)` before authenticated
operations. It returns the client after validating the session ID returned by
Synology. The initial session name is `FileStation`. If you supply a custom
name, subsequent calls without a name reuse the last successful login's name.
`disconnect()` logs out of the same session, clears the session ID after success
and returns the client. If no session is open, it returns the client immediately.
Call it explicitly to handle logout failures. The destructor attempts cleanup
with any open session.

`isConnected()` reports whether the client holds a session ID locally.
`getSessionName()` returns the configured session name. `getSessionId()` returns
the ID as a string, or throws `SynologyException` if there is no session.
Treat the ID as a credential.

Results and errors
------------------

The API sends a JSON envelope containing `success` and, for operations that
return data, `data`. The client unwraps `data` into a PHP array. The keys
depend on the DSM API and version. For example, `getAvailableApi()` returns
the map keyed by API name, and Drive's `getTeamFolders()` returns the list
payload with its `items` field. Read and sharing methods expecting an array
require that payload. `createFolder()`, `delete()`, `uploadFile()` and Drive's
`deleteFolder()` return the data array or `true` for a success acknowledgement
without data. `download()` returns a string containing the file or archive bytes.
Use `download($path, 'download')` to request an attachment when downloading JSON
files that can contain a Synology error envelope.

Catch `SynologyException` for failed authentication, API errors, malformed
responses, unexpected HTTP status, cURL failures and timeouts. `getCode()`
returns the Synology error code when available, or `0` for errors without an
API code. `getMessage()` returns a locally defined message. As of 0.4.0,
replace checks for an `error_code` or `error_message` result with exception
handling.

Debugging
---------

Call `activateDebug()` before the requests you want to inspect. Debugging
writes the API name, HTTP status and API method to standard output. It omits
request URLs, parameter values and response bodies. Enable it when the caller
can accept diagnostic output on stdout.

Usage for FileStationClient Synology Api:

```php
require 'vendor/autoload.php';

use Kazio73\SynologyApiClient\Client\FileStationClient;
use Kazio73\SynologyApiClient\Client\SynologyException;

$synology = new FileStationClient('nas.example.test', 5001, 'https', 1, true);

// $username and $password are supplied by the calling application.
try {
    $synology->connect($username, $password);
    print_r($synology->getAvailableApi());
    $synology->disconnect();
} catch (SynologyException $e) {
    fprintf(STDERR, 'Synology error %d: %s%s', $e->getCode(), $e->getMessage(), PHP_EOL);
}
```

Usage for DriveStationClient Synology Api:

```php
require 'vendor/autoload.php';

use Kazio73\SynologyApiClient\Client\DriveStationClient;
use Kazio73\SynologyApiClient\Client\SynologyException;

$synology = new DriveStationClient('nas.example.test', 5001, 'https', 1, true);

// $username and $password are supplied by the calling application.
try {
    $synology->connect($username, $password);
    print_r($synology->getInfo('private'));
    print_r($synology->getDir('team', '/Projects', 0, 25));
    $synology->disconnect();
} catch (SynologyException $e) {
    fprintf(STDERR, 'Synology error %d: %s%s', $e->getCode(), $e->getMessage(), PHP_EOL);
}
```

Tests
-----

Run `php tests/client.php` to exercise the client with synthetic responses
and a local cURL mock.
