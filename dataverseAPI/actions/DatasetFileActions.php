<?php

namespace APP\plugins\generic\dataverse\dataverseAPI\actions;

use APP\plugins\generic\dataverse\classes\entities\DatasetFile;
use APP\plugins\generic\dataverse\classes\exception\DataverseException;
use APP\plugins\generic\dataverse\classes\exception\UploadNotSentException;
use APP\plugins\generic\dataverse\dataverseAPI\actions\interfaces\DatasetFileActionsInterface;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\Utils as GuzzleUtils;
use InvalidArgumentException;
use PKP\config\Config;
use PKP\core\PKPString;
use PKP\file\FileManager;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;

class DatasetFileActions extends DataverseActions implements DatasetFileActionsInterface
{
    protected const INGEST_WAIT_TIMEOUT_SECONDS = 30;

    private const MAX_DOWNLOAD_REDIRECTS = 5;

    private const IPV4_EMBEDDING_PREFIXES = ['::ffff:0:0/96', '64:ff9b::/96'];

    private const NON_GLOBAL_RANGES = [
        '100.64.0.0/10',
        '192.0.0.0/24',
        '198.18.0.0/15',
        '64:ff9b:1::/48',
        '2002::/16',
        'fec0::/10',
        'ff00::/8',
    ];

    public function getByDatasetId(string $persistentId): array
    {
        $uri = $this->createNativeAPIURI(
            ['datasets', ':persistentId', 'versions', ':latest', 'files'],
            ['persistentId' => $persistentId]
        );
        $response = $this->nativeAPIRequest('GET', $uri);

        $jsonContent = json_decode($response->getBody(), true);

        return array_map(function (array $file) {
            $datasetFile = new DatasetFile();
            $datasetFile->setId($file['dataFile']['id']);
            $datasetFile->setFileName($file['label']);
            $datasetFile->setOriginalFileName($file['dataFile']['filename']);

            if (!mb_check_encoding($file['label'], 'UTF-8')) {
                $datasetFile->setFileName(mb_convert_encoding($file['label'], 'UTF-8'));
            }
            if (!mb_check_encoding($file['dataFile']['filename'], 'UTF-8')) {
                $datasetFile->setOriginalFileName(mb_convert_encoding($file['dataFile']['filename'], 'UTF-8'));
            }

            return $datasetFile;
        }, $jsonContent['data']);
    }

    public function add(string $persistentId, string $filename, string $filePath): array
    {
        try {
            $this->waitForIngest($persistentId);
        } catch (DataverseException $e) {
            throw new UploadNotSentException($filename, $e);
        }

        $uri = $this->createNativeAPIURI(
            ['datasets', ':persistentId', 'add'],
            ['persistentId' => $persistentId]
        );
        $options = [
            'multipart' => [
                [
                    'name' => 'file',
                    'contents' => Utils::tryFopen($filePath, 'rb'),
                    'filename' => $filename
                ],
                [
                    'name' => 'jsonData',
                    'contents' => json_encode(['label' => $filename])
                ]
            ],
        ];

        try {
            $response = $this->nativeAPIRequest('POST', $uri, $options);
        } catch (DataverseException $e) {
            if ($e->wasRejected()) {
                throw new UploadNotSentException($filename, $e);
            }
            throw $e;
        }
        $content = json_decode((string) $response->getBody(), true);
        $files = $content['data']['files'] ?? [];
        if (!is_array($files) || !$files) {
            throw new DataverseException(__('plugins.generic.dataverse.error.depositPending'));
        }
        return array_map(function ($file): array {
            if (!is_array($file)) {
                throw new DataverseException(__('plugins.generic.dataverse.error.depositPending'));
            }
            $dataFile = $file['dataFile'] ?? [];
            if (!is_array($dataFile) || !isset($dataFile['id']) || !is_int($dataFile['id']) || $dataFile['id'] < 1) {
                throw new DataverseException(__('plugins.generic.dataverse.error.depositPending'));
            }
            return [
                'id' => $dataFile['id'],
                'checksum' => $dataFile['checksum'] ?? null,
                'size' => $dataFile['filesize'] ?? null,
            ];
        }, $files);
    }

    private function waitForIngest(string $persistentId): void
    {
        $deadline = hrtime(true) / 1_000_000_000 + static::INGEST_WAIT_TIMEOUT_SECONDS;
        $locksUri = $this->createNativeAPIURI(
            ['datasets', ':persistentId', 'locks'],
            ['persistentId' => $persistentId, 'type' => 'Ingest']
        );

        while (true) {
            $remainingSeconds = $deadline - hrtime(true) / 1_000_000_000;
            // cURL receives whole milliseconds: a value below 1 ms becomes an unlimited timeout.
            if ($remainingSeconds < 0.001) {
                throw new DataverseException(__('plugins.generic.dataverse.error.ingestTimeout'));
            }

            $response = $this->nativeAPIRequest('GET', $locksUri, [
                'connect_timeout' => min(5.0, $remainingSeconds),
                'timeout' => $remainingSeconds,
            ]);
            $content = json_decode((string) $response->getBody());
            $locks = $content->data ?? null;

            if (!is_array($locks)) {
                throw new DataverseException(__('plugins.generic.dataverse.error.depositPending'));
            }

            if ($locks === []) {
                return;
            }

            $remainingSeconds = max(0, $deadline - hrtime(true) / 1_000_000_000);
            $sleepMicroseconds = min(250_000, $remainingSeconds * 1_000_000);
            usleep((int) $sleepMicroseconds);
        }
    }

    public function delete(int $datasetFileId): void
    {
        $uri = $this->createSWORDAPIURI('edit-media', 'file', $datasetFileId);
        $this->swordAPIRequest('DELETE', $uri);
    }

    public function download(int $datasetFileId, string $filename): void
    {
        $filesDir = Config::getVar('files', 'files_dir');
        $datasetFileDir = tempnam($filesDir, 'datasetFile');
        unlink($datasetFileDir);
        mkdir($datasetFileDir);

        $filePath = $datasetFileDir . DIRECTORY_SEPARATOR . 'datasetFile';
        $uri = $this->createNativeAPIURI(['access', 'datafile', $datasetFileId]);
        $fileManager = new FileManager();

        try {
            touch($filePath);
            $this->transferFile($uri, $filePath);

            $mediaType = PKPString::mime_content_type($filePath, pathinfo($filename, PATHINFO_EXTENSION));
            $downloadName = preg_replace('/["\\\\[:cntrl:]]/', '', $filename);
            $fileManager->downloadByPath($filePath, $mediaType, false, $downloadName);
        } finally {
            $fileManager->rmtree($datasetFileDir);
        }
    }

    private function transferFile(string $uri, string $filePath): void
    {
        $isRedirect = false;
        $redirectUri = '';
        $options = [
            'sink' => $filePath,
            'allow_redirects' => false,
            'connect_timeout' => 5,
            'timeout' => $this->getRequestTimeout('download'),
            'on_headers' => function (ResponseInterface $response) use (&$isRedirect, &$redirectUri): void {
                $isRedirect = $response->getStatusCode() >= 300 && $response->getStatusCode() < 400;
                $redirectUri = $response->getHeaderLine('Location');
            },
        ];

        $currentUri = new Uri($uri);
        $leftServer = false;

        for ($transfer = 0; $transfer <= self::MAX_DOWNLOAD_REDIRECTS; $transfer++) {
            $leftServer = $leftServer || !$this->isServerOrigin($currentUri);

            if ($leftServer) {
                $this->sendStorageRequest((string) $currentUri, $options + ['curl' => $this->getStorageCurlOptions($currentUri)]);
            } else {
                $this->nativeAPIRequest('GET', (string) $currentUri, $options, false);
            }

            if (!$isRedirect) {
                return;
            }

            if ($redirectUri === '') {
                break;
            }

            try {
                $currentUri = UriResolver::resolve($currentUri, new Uri($redirectUri));
            } catch (InvalidArgumentException $e) {
                break;
            }
        }

        throw new DataverseException(__(self::UNAVAILABLE_MESSAGE), self::UNAVAILABLE_STATUS_CODE);
    }

    private function getStorageCurlOptions(UriInterface $uri): array
    {
        if ($uri->getScheme() !== 'https') {
            throw $this->refusedStorageRedirect('https_required');
        }

        $host = trim($uri->getHost(), '[]');
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $this->assertPublicAddresses([$host]);
            return [];
        }

        $addresses = $this->resolveHostAddresses($host);
        if (empty($addresses) && $this->sendsThroughProxy($host)) {
            return [];
        }
        if (empty($addresses)) {
            throw $this->refusedStorageRedirect('unresolved_host');
        }

        $this->assertPublicAddresses($addresses);
        $pinnedAddresses = array_map(
            fn (string $address): string => str_contains($address, ':') ? '[' . $address . ']' : $address,
            $addresses
        );

        return [CURLOPT_RESOLVE => [$host . ':' . ($uri->getPort() ?? 443) . ':' . implode(',', $pinnedAddresses)]];
    }

    private function sendsThroughProxy(string $host): bool
    {
        $clientProxy = $this->client->getConfig('proxy');
        $configuredProxy = Config::getVar('proxy', 'https_proxy')
            ?: (is_array($clientProxy) ? ($clientProxy['https'] ?? null) : $clientProxy);
        $environmentProxy = $this->getEnvironmentVariable('https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY');
        if (empty($configuredProxy) && empty($environmentProxy)) {
            return false;
        }

        $noProxyHosts = array_merge(
            is_array($clientProxy) ? (array) ($clientProxy['no'] ?? []) : [],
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
                throw $this->refusedStorageRedirect('non_public_address');
            }
        }
    }

    protected function resolveHostAddresses(string $host): array
    {
        $records = array_merge(@dns_get_record($host, DNS_A) ?: [], @dns_get_record($host, DNS_AAAA) ?: []);

        return array_values(array_unique(array_filter(array_map(
            fn (array $record): ?string => $record['ip'] ?? $record['ipv6'] ?? null,
            $records
        ))));
    }

    private function isPublicAddress(string $address): bool
    {
        $packedAddress = inet_pton($address);
        if ($packedAddress === false) {
            return false;
        }

        foreach (self::IPV4_EMBEDDING_PREFIXES as $prefix) {
            if (strlen($packedAddress) === 16 && $this->isInRange($packedAddress, $prefix)) {
                return $this->isPublicAddress(inet_ntop(substr($packedAddress, 12)));
            }
        }

        foreach (self::NON_GLOBAL_RANGES as $range) {
            if ($this->isInRange($packedAddress, $range)) {
                return false;
            }
        }

        $flags = defined('FILTER_FLAG_GLOBAL_RANGE')
            ? FILTER_FLAG_GLOBAL_RANGE
            : FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;

        return filter_var($address, FILTER_VALIDATE_IP, $flags) !== false;
    }

    private function isInRange(string $packedAddress, string $range): bool
    {
        [$network, $prefixLength] = explode('/', $range);
        $packedNetwork = inet_pton($network);
        if (strlen($packedNetwork) !== strlen($packedAddress)) {
            return false;
        }

        $fullBytes = intdiv((int) $prefixLength, 8);
        $remainingBits = (int) $prefixLength % 8;
        if (substr($packedAddress, 0, $fullBytes) !== substr($packedNetwork, 0, $fullBytes)) {
            return false;
        }
        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xff << (8 - $remainingBits)) & 0xff;

        return (ord($packedAddress[$fullBytes]) & $mask) === (ord($packedNetwork[$fullBytes]) & $mask);
    }

    private function refusedStorageRedirect(string $reason): DataverseException
    {
        error_log(json_encode([
            'component' => 'dataverse',
            'operation' => 'download',
            'category' => 'redirect_refused',
            'reason' => $reason,
        ]));

        return new DataverseException(__(self::UNAVAILABLE_MESSAGE), self::UNAVAILABLE_STATUS_CODE);
    }

    private function sendStorageRequest(string $uri, array $options): void
    {
        try {
            $this->sendRequest('GET', $uri, $options, 'download');
        } catch (DataverseException $e) {
            if ($e->getCode() === DataverseException::AUTH_ERROR_STATUS_CODE) {
                throw new DataverseException(__(self::UNAVAILABLE_MESSAGE), self::UNAVAILABLE_STATUS_CODE, $e);
            }

            throw $e;
        }
    }
}
