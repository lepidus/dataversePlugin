<?php

use APP\plugins\generic\dataverse\classes\exception\DataverseException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PKP\tests\PKPTestCase;

class DataverseExceptionTest extends PKPTestCase
{
    public static function transportErrors(): array
    {
        return [
            'proxy not resolved' => [['errno' => 5], true],
            'host not resolved' => [['errno' => 6], true],
            'connection refused' => [['errno' => 7], true],
            'TLS handshake failed' => [['errno' => 35], true],
            'connection timed out' => [['errno' => 28, 'pretransfer_time' => 0.0], true],
            'timed out after the request was sent' => [['errno' => 28, 'pretransfer_time' => 0.12], false],
            'timed out without transfer times' => [['errno' => 28], false],
            'server closed the connection after the request' => [['errno' => 52], false],
            'no handler context' => [[], false],
        ];
    }

    #[DataProvider('transportErrors')]
    public function testOnlyRequestsThatNeverReachedDataverseCountAsRejected(array $handlerContext, bool $rejected): void
    {
        $exception = DataverseException::fromTransferException(
            new ConnectException('cURL error', new Request('POST', 'https://example.com'), null, $handlerContext)
        );

        $this->assertSame($rejected, $exception->wasRejected());
    }

    public function testProxyThatCannotBeResolvedCountsAsRejected(): void
    {
        $exception = DataverseException::fromTransferException(
            new RequestException('cURL error 5', new Request('POST', 'https://example.com'), null, null, ['errno' => 5])
        );

        $this->assertTrue($exception->wasRejected());
    }

    public function testClientErrorResponseCountsAsRejected(): void
    {
        $request = new Request('POST', 'https://example.com');

        $clientError = DataverseException::fromTransferException(
            new RequestException('bad request', $request, new Response(400, [], '{"message": "Invalid field"}'))
        );
        $serverError = DataverseException::fromTransferException(
            new RequestException('server error', $request, new Response(500))
        );

        $this->assertTrue($clientError->wasRejected());
        $this->assertFalse($serverError->wasRejected());
    }
}
