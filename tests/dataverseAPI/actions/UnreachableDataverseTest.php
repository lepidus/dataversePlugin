<?php

use APP\plugins\generic\dataverse\classes\dataverseConfiguration\DataverseConfiguration;
use APP\plugins\generic\dataverse\classes\exception\DataverseException;
use APP\plugins\generic\dataverse\dataverseAPI\actions\DataverseActions;
use APP\plugins\generic\dataverse\dataverseAPI\actions\DataverseCollectionActions;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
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
