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
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PKP\cache\CacheManager;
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
        $this->flushCache();
    }

    protected function tearDown(): void
    {
        $this->flushCache();
        parent::tearDown();
    }

    private function flushCache(): void
    {
        foreach (self::CACHE_IDS as $cacheId) {
            CacheManager::getManager()->getFileCache(self::CONTEXT_ID, $cacheId, static fn () => null)->flush();
        }
    }

    private function createActions(MockHandler $handler): DataverseCollectionActions
    {
        $actions = new DataverseCollectionActions($this->configuration, new Client(['handler' => $handler]));
        (new ReflectionProperty(DataverseActions::class, 'contextId'))->setValue($actions, self::CONTEXT_ID);

        return $actions;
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

    private function storageHandler(array $results): callable
    {
        return function ($request, array $options) use (&$results) {
            $result = array_shift($results);
            if ($result instanceof Throwable) {
                return Create::rejectionFor($result);
            }
            if (isset($options['on_headers'])) {
                $options['on_headers']($result);
            }

            return Create::promiseFor($result);
        };
    }

    public function testUnreachableStorageDoesNotMarkDataverseUnreachable(): void
    {
        $fileActions = new UnreachableTestStorageFileActions(
            $this->configuration,
            new Client(['handler' => HandlerStack::create($this->storageHandler([
                new Response(303, ['Location' => 'https://storage.example.org/datafile']),
                new ConnectException('cURL error', new Request('GET', 'https://storage.example.org/datafile'), null, ['errno' => 7]),
            ]))])
        );
        (new ReflectionProperty(DataverseActions::class, 'contextId'))->setValue($fileActions, self::CONTEXT_ID);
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

    public function testActionsWithoutContextDoNotReuseACollectionCachedForAnotherJournal(): void
    {
        $sharedCache = CacheManager::getManager()->getFileCache(null, 'dataverse_collection', static fn () => null);
        $sharedCache->setEntireCache(['name' => 'Collection of another journal']);
        try {
            $handler = new MockHandler([new Response(401, [], '{"status": "ERROR", "message": "Bad API key"}')]);
            $actions = new DataverseCollectionActions($this->configuration, new Client(['handler' => HandlerStack::create($handler)]));

            $this->expectException(DataverseException::class);
            $actions->get();
        } finally {
            $sharedCache->flush();
        }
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
        CacheManager::getManager()->getFileCache(self::CONTEXT_ID, 'dataverse_required_metadata', static fn () => null)->flush();

        $this->assertSame(['alternativeURL'], $fieldNames);
        $this->assertSame($fieldNames, $actions->getRequiredMetadataFieldNames());
        $this->assertSame(0, $handler->count());
    }
}

class UnreachableTestStorageFileActions extends DatasetFileActions
{
    protected function resolveHostAddresses(string $host): array
    {
        return ['93.184.215.14'];
    }
}
