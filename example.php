<?php

/**
 * This file is an example of how to use DriveStationClient.
 */
require 'vendor/autoload.php';

use Kazio73\SynologyApiClient\Client\DriveStationClient;
use Kazio73\SynologyApiClient\Client\SynologyException;

$synology = new DriveStationClient('nas.example.test', 5001, 'https', 1, true);

// Replace these placeholders with credentials supplied by the calling application.
$username = 'example-user';
$password = 'example-password';
try {
    $synology->connect($username, $password);
    print_r($synology->getDir('private', '/Projects'));
    $synology->disconnect();
} catch (SynologyException $e) {
    fprintf(STDERR, 'Synology error %d: %s%s', $e->getCode(), $e->getMessage(), PHP_EOL);
}
