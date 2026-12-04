<?php

use APP\plugins\generic\dataverse\classes\dataverseConfiguration\DataverseConfiguration;
use APP\plugins\generic\dataverse\classes\exception\DataverseException;
use APP\plugins\generic\dataverse\dataverseAPI\actions\DataverseActions;
use APP\plugins\generic\dataverse\dataverseAPI\actions\DataverseCollectionActions;
use GuzzleHttp\Client;
use APP\plugins\generic\dataverse\dataverseAPI\actions\DatasetFileActions;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Cache;
use PKP\tests\PKPTestCase;

class UnreachableDataverseTest extends PKPTestCase
{
    private const CONTEXT_ID = 987654;
    private const CACHE_IDS = [
        DataverseActions::UNREACHABLE_CACHE_ID,
        'dataverse_collection',
        'dataverse_required_metadata',
        'dataverse_required_metadata_field_names',
    ];

    private DataverseConfiguration $configuration;

    protected function setUp(): void
    {
        parent::setUp();
        ini_set('error_log', '/dev/null');
        $this->configuration = new DataverseConfiguration();
        $this->configuration->setDataverseUrl('https://test.dataverse.org/dataverse/testDataverse');
        $this->configuration->setAPIToken('apiToken');
        $this->forgetCache();
    }

    protected function tearDown(): void
    {
        $this->forgetCache();
        parent::tearDown();
    }

    private function forgetCache(): void
    {
        foreach (self::CACHE_IDS as $cacheId) {
            Cache::forget(DataverseActions::getCacheKey($cacheId, self::CONTEXT_ID));
        }
    }

    private function createActions(MockHandler $handler): DataverseCollectionActions
    {
        return new DataverseCollectionActions(
            $this->configuration,
            new Client(['handler' => $handler]),
            self::CONTEXT_ID
        );
    }

    private function unreachable(array $handlerContext = ['errno' => 7]): ConnectException
    {
        return new ConnectException('cURL error', new Request('GET', 'https://test.dataverse.org'), null, $handlerContext);
    }

    public function testReadsAreNotSentForAWhileAfterDataverseCouldNotBeReached(): void
    {
        $handler = new MockHandler([$this->unreachable()]);
        $actions = $this->createActions($handler);

        foreach (range(1, 2) as $attempt) {
            try {
                $actions->get();
                $this->fail('Dataverse is unreachable');
            } catch (DataverseException $e) {
                $this->assertSame(503, $e->getCode());
            }
        }

        $this->assertSame(0, $handler->count());
        $this->assertTrue(Cache::has(DataverseActions::getCacheKey(DataverseActions::UNREACHABLE_CACHE_ID, self::CONTEXT_ID)));
    }

    public function testWritesAreStillSentWhileDataverseIsMarkedUnreachable(): void
    {
        $handler = new MockHandler([$this->unreachable(), new Response(200, [], '{"status": "OK"}')]);
        $actions = $this->createActions($handler);

        try {
            $actions->get();
        } catch (DataverseException $e) {
        }
        $actions->publish();

        $this->assertSame(0, $handler->count());
    }

    public function testUnreachableStorageDoesNotMarkDataverseUnreachable(): void
    {
        $fileActions = new UnreachableTestStorageFileActions(
            $this->configuration,
            new Client(['handler' => HandlerStack::create(new MockHandler([
                new Response(303, ['Location' => 'https://storage.example.org/datafile']),
                new ConnectException('cURL error', new Request('GET', 'https://storage.example.org/datafile'), null, ['errno' => 7]),
            ]))]),
            self::CONTEXT_ID
        );
        try {
            $fileActions->download(2025434, 'Data.csv');
            $this->fail('The storage is unreachable');
        } catch (DataverseException $e) {
        }

        $handler = new MockHandler([new Response(200, [], '{"status": "OK", "data": {"name": "Test"}}')]);
        $this->assertSame('Test', $this->createActions($handler)->get()->getName());
    }

    public function testProxyThatCannotBeResolvedMarksDataverseUnreachable(): void
    {
        $handler = new MockHandler([
            new RequestException('cURL error 5', new Request('GET', 'https://test.dataverse.org'), null, null, ['errno' => 5]),
        ]);
        $actions = $this->createActions($handler);

        foreach (range(1, 2) as $attempt) {
            try {
                $actions->get();
            } catch (DataverseException $e) {
            }
        }

        $this->assertSame(0, $handler->count());
        $this->assertTrue(Cache::has(DataverseActions::getCacheKey(DataverseActions::UNREACHABLE_CACHE_ID, self::CONTEXT_ID)));
    }

    public function testSuccessfulWriteForgetsTheUnreachableMark(): void
    {
        $handler = new MockHandler([
            $this->unreachable(),
            new Response(200, [], '{"status": "OK"}'),
            new Response(200, [], '{"status": "OK", "data": {"name": "Test"}}'),
        ]);
        $actions = $this->createActions($handler);

        try {
            $actions->get();
        } catch (DataverseException $e) {
        }
        $actions->publish();

        $this->assertSame('Test', $actions->get()->getName());
    }

    public function testReadRefusedWhileDataverseIsMarkedUnreachableIsLogged(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'unreachableLog');
        ini_set('error_log', $log);
        $actions = $this->createActions(new MockHandler([$this->unreachable()]));

        foreach (range(1, 2) as $attempt) {
            try {
                $actions->get();
            } catch (DataverseException $e) {
            }
        }

        $this->assertStringContainsString('"category":"unreachable"', file_get_contents($log));
        unlink($log);
    }

    public function testTimeoutAfterTheRequestWasSentDoesNotMarkDataverseUnreachable(): void
    {
        $handler = new MockHandler([
            $this->unreachable(['errno' => 28, 'pretransfer_time' => 0.2]),
            new Response(200, [], '{"status": "OK", "data": {"name": "Test"}}'),
        ]);
        $actions = $this->createActions($handler);

        try {
            $actions->get();
        } catch (DataverseException $e) {
        }

        $this->assertSame('Test', $actions->get()->getName());
    }

    public function testRequiredMetadataFieldNamesOutliveTheMetadataCache(): void
    {
        $metadataBlocks = [[
            'name' => 'citation',
            'displayName' => 'Citation Metadata',
            'fields' => [
                'title' => ['name' => 'title', 'isRequired' => true],
                'alternativeURL' => ['name' => 'alternativeURL', 'isRequired' => true],
            ],
        ]];
        $handler = new MockHandler([new Response(200, [], json_encode(['status' => 'OK', 'data' => $metadataBlocks]))]);
        $actions = $this->createActions($handler);

        $fieldNames = $actions->getRequiredMetadataFieldNames();
        Cache::forget(DataverseActions::getCacheKey('dataverse_required_metadata', self::CONTEXT_ID));

        $this->assertSame(['alternativeURL'], $fieldNames);
        $this->assertSame($fieldNames, $actions->getRequiredMetadataFieldNames());
        $this->assertSame(0, $handler->count());
    }
}

class UnreachableTestStorageFileActions extends DatasetFileActions
{
    protected function queryDnsRecords(string $host, int $recordType): array
    {
        return $recordType === DNS_A ? [['type' => 'A', 'ip' => '93.184.215.14']] : [];
    }
}
