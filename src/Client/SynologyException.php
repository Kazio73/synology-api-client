<?php

namespace Kazio73\SynologyApiClient\Client;

use Exception;

/**
 * Class SynologyException.
 */
class SynologyException extends Exception
{
    public const CATEGORY_CLIENT = 'client';
    public const CATEGORY_API = 'api';
    public const CATEGORY_TLS_VERIFICATION = 'tls_verification';
    public const CATEGORY_TIMEOUT = 'timeout';
    public const CATEGORY_TRANSPORT = 'transport';
    public const CATEGORY_HTTP_STATUS = 'http_status';
    public const CATEGORY_INVALID_RESPONSE = 'invalid_response';

    /**
     * Create an exception with a local message, an optional DSM code and safe diagnostics.
     */
    public function __construct(
        $message = null,
        $code = null,
        private string $category = self::CATEGORY_CLIENT,
        private ?int $curlErrno = null,
        private ?int $httpStatus = null
    )
    {
        if (empty($message)) {
            switch ($code) {
                case 101:
                    $message = 'Invalid parameter';
                    break;
                case 102:
                    $message = 'The requested API does not exist';
                    break;
                case 103:
                    $message = 'The requested method does not exist';
                    break;
                case 104:
                    $message = 'The requested version does not support the functionality';
                    break;
                case 105:
                    $message = 'The logged in session does not have permission';
                    break;
                case 106:
                    $message = 'Session timeout';
                    break;
                case 107:
                    $message = 'Session interrupted by duplicate login';
                    break;
                case 400:
                    $message = 'No such account or incorrect password';
                    break;
                case 401:
                    $message = 'Guest account disabled';
                    break;
                case 402:
                    $message = 'Account disabled';
                    break;
                case 403:
                    $message = 'Wrong password';
                    break;
                case 404:
                    $message = 'Permission denied';
                    break;
                case 407:
                    $message = 'Operation not permitted';
                    break;
                case 408:
                    $message = 'No such file or directory';
                    break;
                case 1003;
                    $message = 'Cannot overwrite or skip the existing file because no overwrite parameter is given';
                    break;
                default:
                    $message = 'Unknown Synology API error';
                    break;
            }
        }
        parent::__construct($message, $code ?? 0);
    }

    /**
     * Return a CATEGORY_* value identifying the failure.
     */
    public function getCategory(): string
    {
        return $this->category;
    }

    /**
     * Return the cURL error number, or null if cURL supplied no error number.
     */
    public function getCurlErrno(): ?int
    {
        return $this->curlErrno;
    }

    /**
     * Return the HTTP status, or null when no HTTP response was received.
     */
    public function getHttpStatus(): ?int
    {
        return $this->httpStatus;
    }
}
