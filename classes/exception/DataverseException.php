<?php

namespace APP\plugins\generic\dataverse\classes\exception;

use Exception;
use GuzzleHttp\Exception\TransferException;

class DataverseException extends Exception
{
    public const AUTH_ERROR_STATUS_CODE = 401;
    private const CURL_TIMEOUT_ERRNO = 28;
    private const CURL_ERRNOS_BEFORE_SENDING = [5, 6, 7, 35];
    private const UNAVAILABLE_STATUS_CODE = 503;
    private const API_ERROR_STATUS_CODES = [400, 403, 404, 409, 422];
    private const AUTHENTICATION_ERROR_MESSAGE = 'plugins.generic.dataverse.error.exception.invalidToken';
    private const SERVICE_UNAVAILABLE_MESSAGE = 'plugins.generic.dataverse.error.exception.unavailable';

    private bool $hasApiMessage = false;

    public static function fromTransferException(TransferException $exception): self
    {
        if (!method_exists($exception, 'hasResponse') || !$exception->hasResponse()) {
            return self::serviceUnavailable($exception);
        }

        $response = $exception->getResponse();
        $statusCode = $response->getStatusCode();
        $message = self::getJsonErrorMessage($response);

        if (self::isAuthenticationError($statusCode, $message)) {
            return new self(
                __(self::AUTHENTICATION_ERROR_MESSAGE),
                self::AUTH_ERROR_STATUS_CODE,
                $exception
            );
        }

        if (!is_null($message) && in_array($statusCode, self::API_ERROR_STATUS_CODES, true)) {
            $apiError = new self($message, $statusCode, $exception);
            $apiError->hasApiMessage = true;

            return $apiError;
        }

        return self::serviceUnavailable($exception);
    }

    public static function unreachable(): self
    {
        return new self(__(self::SERVICE_UNAVAILABLE_MESSAGE), self::UNAVAILABLE_STATUS_CODE);
    }

    private static function serviceUnavailable(TransferException $exception): self
    {
        return new self(
            __(self::SERVICE_UNAVAILABLE_MESSAGE),
            self::UNAVAILABLE_STATUS_CODE,
            $exception
        );
    }

    public function wasRejected(): bool
    {
        return $this->hasClientErrorResponse() || $this->wasNotSent();
    }

    private function hasClientErrorResponse(): bool
    {
        $previous = $this->getPrevious();
        if (
            !$previous instanceof TransferException
            || !method_exists($previous, 'hasResponse')
            || !$previous->hasResponse()
        ) {
            return false;
        }

        $statusCode = $previous->getResponse()->getStatusCode();

        return $statusCode >= 400 && $statusCode < 500;
    }

    public function wasNotSent(): bool
    {
        $previous = $this->getPrevious();
        if (
            !$previous instanceof TransferException
            || !method_exists($previous, 'getHandlerContext')
            || (method_exists($previous, 'hasResponse') && $previous->hasResponse())
        ) {
            return false;
        }

        $handlerContext = $previous->getHandlerContext();
        $errno = $handlerContext['errno'] ?? null;
        if (in_array($errno, self::CURL_ERRNOS_BEFORE_SENDING, true)) {
            return true;
        }

        return $errno === self::CURL_TIMEOUT_ERRNO
            && isset($handlerContext['pretransfer_time'])
            && (float) $handlerContext['pretransfer_time'] === 0.0;
    }

    public function getFailureCategory(): string
    {
        $previous = $this->getPrevious();

        if ($previous instanceof TransferException) {
            $handlerContext = method_exists($previous, 'getHandlerContext') ? $previous->getHandlerContext() : [];
            if (($handlerContext['errno'] ?? null) === self::CURL_TIMEOUT_ERRNO) {
                return 'timeout';
            }

            if (!method_exists($previous, 'hasResponse') || !$previous->hasResponse()) {
                return 'connection';
            }
        }

        return $this->getCode() === self::AUTH_ERROR_STATUS_CODE ? 'authentication' : 'http';
    }

    public function getUserMessageKey(): string
    {
        return $this->getCode() === self::AUTH_ERROR_STATUS_CODE
            ? 'plugins.generic.dataverse.error.invalidToken'
            : 'plugins.generic.dataverse.error.unavailable';
    }

    public function getUserMessage(): string
    {
        return $this->hasApiMessage
            ? $this->getMessage()
            : __($this->getUserMessageKey());
    }

    private static function getJsonErrorMessage($response): ?string
    {
        $responseBody = json_decode((string) $response->getBody(), true);
        if (!is_array($responseBody) || !isset($responseBody['message']) || !is_string($responseBody['message'])) {
            return null;
        }

        return $responseBody['message'];
    }

    private static function isAuthenticationError(int $statusCode, ?string $message): bool
    {
        if (is_null($message) || !in_array($statusCode, [401, 403], true)) {
            return false;
        }

        if ($statusCode === 401) {
            return true;
        }

        return (bool) preg_match(
            '/(?:bad|invalid|expired).*(?:api key|token)|(?:api key|token).*(?:bad|invalid|expired)/i',
            $message
        );
    }
}
