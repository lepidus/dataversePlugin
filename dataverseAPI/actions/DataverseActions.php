<?php

namespace APP\plugins\generic\dataverse\dataverseAPI\actions;

use APP\core\Application;
use PKP\config\Config;
use PKP\db\DAORegistry;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TooManyRedirectsException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriComparator;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\Utils as GuzzleUtils;
use InvalidArgumentException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Illuminate\Support\Facades\Cache;
use APP\plugins\generic\dataverse\classes\entities\DataverseResponse;
use APP\plugins\generic\dataverse\classes\exception\DataverseException;
use APP\plugins\generic\dataverse\classes\dataverseConfiguration\DataverseConfiguration;
use APP\plugins\generic\dataverse\dataverseAPI\DataverseClient;

abstract class DataverseActions
{
    protected $contextId;
    protected $configuration;
    protected $serverURL;
    protected $apiToken;
    protected $dataverseAlias;
    protected $client;

    protected const ONE_DAY_SECONDS = 24 * 60 * 60;
    public const UNREACHABLE_CACHE_ID = 'dataverse_unreachable';
    private const UNREACHABLE_SECONDS = 5 * 60;
    private const MAX_DOWNLOAD_REDIRECTS = 5;
    private const DEFAULT_REQUEST_TIMEOUTS = [
        'read' => 15,
        'download' => 60,
        'create' => 30,
        'upload' => 60,
        'write' => 30,
    ];
    private const MIN_REQUEST_TIMEOUT = 1;
    private const NAT64_PREFIX = '0064ff9b0000000000000000';
    private const TRANSLATED_IPV4_PREFIXES = ['0064ff9b0001', '2002'];
    private const MAX_REQUEST_TIMEOUT = 300;

    public function __construct(
        ?DataverseConfiguration $configuration = null,
        ?\GuzzleHttp\Client $client = null,
        ?int $contextId = null
    ) {
        $this->contextId = $contextId;

        if (is_null($configuration)) {
            $this->contextId ??= Application::get()->getRequest()->getContext()->getId();
            $configuration = DAORegistry::getDAO('DataverseConfigurationDAO')->get($this->contextId);
        }

        if (is_null($client)) {
            $client = Application::get()->getHttpClient();
        }

        $this->configuration = $configuration;
        $this->serverURL = $configuration->getDataverseServerUrl();
        $this->apiToken = $configuration->getAPIToken();
        $this->dataverseAlias = $configuration->getDataverseCollection();
        $this->client = $client;
    }

    protected function createDataverseClient(): DataverseClient
    {
        return new DataverseClient($this->configuration, $this->contextId, $this->client);
    }

    public static function getCacheKey(string $cacheId, int $contextId): string
    {
        return $cacheId . '_' . $contextId;
    }

    protected function getCached(string $cacheId)
    {
        return is_null($this->contextId)
            ? null
            : Cache::get(self::getCacheKey($cacheId, $this->contextId));
    }

    protected function putCached(string $cacheId, $contents, ?int $seconds = self::ONE_DAY_SECONDS): void
    {
        if (is_null($this->contextId)) {
            return;
        }

        $key = self::getCacheKey($cacheId, $this->contextId);
        if (is_null($seconds)) {
            Cache::forever($key, $contents);
            return;
        }

        Cache::put($key, $contents, $seconds);
    }

    protected function forgetCached(string $cacheId): void
    {
        if (is_null($this->contextId)) {
            return;
        }

        Cache::forget(self::getCacheKey($cacheId, $this->contextId));
    }

    public function createNativeAPIURI(array $pathParams, array $queryParams = []): string
    {
        $uri = $this->serverURL . '/api/' . join('/', $pathParams);
        if (!empty($queryParams)) {
            $uri .= '?' . http_build_query($queryParams);
        }

        return $uri;
    }

    public function createSWORDAPIURI(string ...$pathParams): string
    {
        return $this->serverURL . '/dvn/api/data-deposit/v1.1/swordv2/' . join('/', $pathParams);
    }

    public function getCurrentDataverseURI(): string
    {
        return $this->createNativeAPIURI(['dataverses', $this->dataverseAlias]);
    }

    public function getRootDataverseURI(): string
    {
        return $this->createNativeAPIURI(['dataverses', ':root']);
    }

    public function nativeAPIRequest(string $method, string $uri, array $options = [], bool $returnResponse = true): ?DataverseResponse
    {
        $options['headers']['X-Dataverse-key'] = $this->apiToken;
        $options['allow_redirects'] = ['strict' => true, 'on_redirect' => $this->refuseRedirectOutsideServer(...)];
        $response = $this->sendRequest($method, $uri, $options);

        if (!$returnResponse) {
            return null;
        }

        return $this->createDataverseResponse($response);
    }

    public function nativeAPIDownload(string $uri, string $filePath): void
    {
        $leftServer = false;

        for ($redirects = 0; $redirects <= self::MAX_DOWNLOAD_REDIRECTS; $redirects++) {
            $leftServer = $leftServer || !$this->isServerOrigin(new Uri($uri));
            $options = [
                'allow_redirects' => false,
                'sink' => Utils::tryFopen($filePath, 'w'),
                'timeout' => $this->getRequestTimeout('download'),
            ];
            if (!$leftServer) {
                $options['headers']['X-Dataverse-key'] = $this->apiToken;
            } else {
                $options += $this->getStorageRequestOptions(new Uri($uri));
            }

            $response = $leftServer
                ? $this->sendStorageRequest($uri, $options)
                : $this->sendRequest('GET', $uri, $options);

            if (!$this->isRedirect($response)) {
                return;
            }

            $uri = $this->resolveRedirect($uri, $response);
        }

        throw $this->failedDownloadRedirect(
            new TooManyRedirectsException('Too many redirects downloading a Dataverse file', new Request('GET', $uri))
        );
    }

    private function sendStorageRequest(string $uri, array $options): ResponseInterface
    {
        try {
            return $this->sendRequest('GET', $uri, $options);
        } catch (DataverseException $e) {
            if ($e->getCode() === DataverseException::AUTH_ERROR_STATUS_CODE) {
                throw DataverseException::fromTransferException(
                    new TransferException('The storage server refused a Dataverse file download', 0, $e)
                );
            }

            throw $e;
        }
    }

    private function getStorageRequestOptions(UriInterface $uri): array
    {
        if ($uri->getScheme() !== 'https') {
            throw $this->refusedStorageRedirect('Dataverse redirected a file download to a storage without HTTPS');
        }

        $host = trim($uri->getHost(), '[]');
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $this->assertPublicAddresses([$host]);
            return [];
        }

        $addresses = $this->resolveHostAddresses($host);
        if (empty($addresses) && $this->sendsThroughHttpsProxy($host)) {
            return [];
        }
        if (empty($addresses)) {
            throw $this->refusedStorageRedirect('The storage host of a Dataverse file download could not be resolved');
        }
        $this->assertPublicAddresses($addresses);

        $port = $uri->getPort() ?? 443;
        $pinnedAddresses = array_map(
            fn (string $address): string => str_contains($address, ':') ? '[' . $address . ']' : $address,
            $addresses
        );

        return ['curl' => [CURLOPT_RESOLVE => [$host . ':' . $port . ':' . implode(',', $pinnedAddresses)]]];
    }

    private function sendsThroughHttpsProxy(string $host): bool
    {
        $proxy = $this->client->getConfig('proxy');
        $configuredProxy = is_array($proxy) ? ($proxy['https'] ?? null) : $proxy;
        $environmentProxy = $this->getEnvironmentVariable('https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY');
        if (empty($configuredProxy) && empty($environmentProxy)) {
            return false;
        }

        $noProxyHosts = array_merge(
            is_array($proxy) ? (array) ($proxy['no'] ?? []) : [],
            array_map('trim', explode(',', (string) $this->getEnvironmentVariable('no_proxy', 'NO_PROXY')))
        );

        return !GuzzleUtils::isHostInNoProxy($host, array_values(array_filter($noProxyHosts)));
    }

    private function getEnvironmentVariable(string ...$names): ?string
    {
        foreach ($names as $name) {
            $value = getenv($name);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    private function assertPublicAddresses(array $addresses): void
    {
        foreach ($addresses as $address) {
            if (!$this->isPublicAddress($address)) {
                throw $this->refusedStorageRedirect('Dataverse redirected a file download to a non-public address');
            }
        }
    }

    private function isPublicAddress(string $address): bool
    {
        if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
            return false;
        }

        $hexAddress = bin2hex(inet_pton($address));
        if (str_starts_with($hexAddress, self::NAT64_PREFIX)) {
            return $this->isPublicAddress(inet_ntop(hex2bin(substr($hexAddress, strlen(self::NAT64_PREFIX)))));
        }

        foreach (self::TRANSLATED_IPV4_PREFIXES as $prefix) {
            if (str_starts_with($hexAddress, $prefix)) {
                return false;
            }
        }

        return true;
    }

    private function resolveHostAddresses(string $host): array
    {
        $addresses = [];
        foreach ([DNS_A => 'ip', DNS_AAAA => 'ipv6'] as $recordType => $addressField) {
            foreach ($this->queryDnsRecords($host, $recordType) as $record) {
                if (isset($record[$addressField])) {
                    $addresses[] = $record[$addressField];
                }
            }
        }

        return array_values(array_unique($addresses));
    }

    protected function queryDnsRecords(string $host, int $recordType): array
    {
        return @dns_get_record($host, $recordType) ?: [];
    }

    private function refusedStorageRedirect(string $reason): DataverseException
    {
        return $this->failedDownloadRedirect(new TransferException($reason), 'redirect_refused');
    }

    private function failedDownloadRedirect(TransferException $exception, string $category = 'redirect'): DataverseException
    {
        error_log(json_encode([
            'component' => 'dataverse',
            'operation' => 'download',
            'category' => $category,
            'reason' => $exception->getMessage(),
        ]));

        return DataverseException::fromTransferException($exception);
    }

    private function resolveRedirect(string $uri, ResponseInterface $response): string
    {
        try {
            $location = new Uri($response->getHeaderLine('Location'));
        } catch (InvalidArgumentException $e) {
            $location = new Uri();
        }

        if ((string) $location === '') {
            throw $this->failedDownloadRedirect(
                new TransferException('Dataverse redirected a file download without a valid destination')
            );
        }

        return (string) UriResolver::resolve(new Uri($uri), $location);
    }

    private function refuseRedirectOutsideServer(RequestInterface $request, ResponseInterface $response, UriInterface $redirectUri): void
    {
        if (!$this->isServerOrigin($redirectUri)) {
            throw new RequestException('Dataverse redirected an authenticated request to another origin', $request, $response);
        }
    }

    private function isServerOrigin(UriInterface $uri): bool
    {
        return !UriComparator::isCrossOrigin(new Uri($this->serverURL), $uri);
    }

    private function isRedirect(ResponseInterface $response): bool
    {
        $statusCode = $response->getStatusCode();

        return $statusCode >= 300 && $statusCode < 400;
    }

    public function swordAPIRequest(string $method, string $uri, array $options = []): DataverseResponse
    {
        $options['auth'] = [$this->apiToken, ''];
        $options['allow_redirects'] = ['strict' => true, 'on_redirect' => $this->refuseRedirectOutsideServer(...)];

        return $this->createDataverseResponse($this->sendRequest($method, $uri, $options));
    }

    private function sendRequest(string $method, string $uri, array $options): ResponseInterface
    {
        $operation = $this->getRequestOperation($method, $uri);
        $options += ['connect_timeout' => 5, 'timeout' => $this->getRequestTimeout($operation)];
        $isServerRequest = $this->isServerOrigin(new Uri($uri));

        if ($isServerRequest && $operation === 'read' && $this->getCached(self::UNREACHABLE_CACHE_ID)) {
            $this->logFailure($operation, 'unreachable', null);
            throw DataverseException::unreachable();
        }

        try {
            $response = $this->client->request($method, $uri, $options);
        } catch (TransferException $e) {
            $exception = DataverseException::fromTransferException($e);
            if ($isServerRequest && $exception->wasNotSent()) {
                $this->putCached(self::UNREACHABLE_CACHE_ID, true, self::UNREACHABLE_SECONDS);
            }
            $this->logFailure($operation, $exception->getFailureCategory(), $this->getResponseStatus($e));
            throw $exception;
        }

        if ($isServerRequest && $operation !== 'read' && $this->getCached(self::UNREACHABLE_CACHE_ID)) {
            $this->forgetCached(self::UNREACHABLE_CACHE_ID);
        }

        return $response;
    }

    private function logFailure(string $operation, string $category, ?int $status): void
    {
        error_log(json_encode([
            'component' => 'dataverse',
            'operation' => $operation,
            'category' => $category,
            'status' => $status,
        ]));
    }

    private function getResponseStatus(TransferException $e): ?int
    {
        if (!method_exists($e, 'hasResponse') || !$e->hasResponse()) {
            return null;
        }

        return $e->getResponse()->getStatusCode();
    }

    private function createDataverseResponse(ResponseInterface $response): DataverseResponse
    {
        return new DataverseResponse(
            $response->getStatusCode(),
            $response->getReasonPhrase(),
            $response->getBody()
        );
    }

    private function getRequestOperation(string $method, string $uri): string
    {
        $path = (string) parse_url($uri, PHP_URL_PATH);

        if ($method === 'POST' && str_ends_with($path, '/add')) {
            return 'upload';
        }

        if ($method === 'POST' && str_ends_with($path, '/datasets')) {
            return 'create';
        }

        if ($method === 'GET' && str_contains($path, '/access/datafile/')) {
            return 'download';
        }

        return $method === 'GET' ? 'read' : 'write';
    }

    private function getRequestTimeout(string $operation): int
    {
        $timeout = Config::getVar('dataverse', $operation . '_timeout');

        if (!is_int($timeout) || $timeout < self::MIN_REQUEST_TIMEOUT || $timeout > self::MAX_REQUEST_TIMEOUT) {
            return self::DEFAULT_REQUEST_TIMEOUTS[$operation];
        }

        return $timeout;
    }
}
