<?php

use APP\plugins\generic\dataverse\classes\dataverseConfiguration\DataverseConfiguration;
use APP\plugins\generic\dataverse\classes\deposit\DepositRepository;
use APP\plugins\generic\dataverse\classes\deposit\DepositWorkflow;
use APP\plugins\generic\dataverse\classes\exception\DataverseException;
use APP\plugins\generic\dataverse\dataverseAPI\actions\DatasetFileActions;
use APP\plugins\generic\dataverse\classes\exception\UploadNotSentException;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class MemoryDepositRepository extends DepositRepository
{
    public ?array $operation = null;
    public bool $failFinalize = false;

    public function reserve(int $submissionId, array $manifest): array
    {
        if ($this->operation === null || $this->operation['state'] === 'retired') {
            $this->operation = [
                'state' => 'reserved',
                'persistent_id' => null,
                'manifest' => json_encode($manifest),
                'receipts' => '{}',
            ];
        }
        return $this->operation;
    }

    public function transition(int $submissionId, string $from, string $to, array $values = []): void
    {
        if ($this->operation['state'] !== $from) {
            throw new RuntimeException('Concurrent mutation');
        }
        $this->operation = array_merge($this->operation, $values, ['state' => $to]);
    }

    public function complete(int $submissionId, callable $complete): void
    {
        if ($this->failFinalize) {
            throw new RuntimeException('Database unavailable');
        }
        $complete();
        $this->transition($submissionId, 'ready', 'complete');
    }
}

class DepositWorkflowTest extends TestCase
{
    private array $manifest = [['sourceId' => 4, 'sha256' => 'abc', 'size' => 12, 'name' => 'data.zip']];

    public function testFailedIngestWaitCanBeRetriedWithoutCreatingAnotherDataset(): void
    {
        $configuration = new DataverseConfiguration();
        $configuration->setDataverseUrl('https://example.test/dataverse/test');
        $configuration->setAPIToken('test-token');
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(401, [], '{"message":"Invalid API token"}'),
            new Response(200, [], '{"data":[]}'),
            new Response(200, [], '{"data":{"files":[{"dataFile":{"id":10}}]}}'),
        ]));
        $stack->push(Middleware::history($history));
        $actions = new DatasetFileActions(
            $configuration,
            new Client(['handler' => $stack])
        );
        $repository = new MemoryDepositRepository();
        $workflow = new DepositWorkflow($repository);
        $creates = 0;
        $create = function () use (&$creates): string {
            $creates++;
            return 'doi:10.1234/ABC';
        };
        $upload = fn ($doi) => $actions->add($doi, 'data.zip', __FILE__);

        try {
            $workflow->run(1, $this->manifest, $create, $upload, fn () => $this->fail('Complete'));
            $this->fail('The ingest lookup must fail');
        } catch (DataverseException $e) {
            $this->assertSame('ready', $repository->operation['state']);
        }
        $workflow->run(1, $this->manifest, $create, $upload, fn () => null);

        $this->assertSame('complete', $repository->operation['state']);
        $this->assertSame(1, $creates);
        $this->assertSame(['GET', 'GET', 'POST'], array_map(fn ($entry) => $entry['request']->getMethod(), $history));
    }

    public function testUploadRejectedByDataverseCanBeTriedAgainOnTheSameDataset(): void
    {
        $configuration = new DataverseConfiguration();
        $configuration->setDataverseUrl('https://example.test/dataverse/test');
        $configuration->setAPIToken('test-token');
        $actions = new DatasetFileActions($configuration, new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(200, [], '{"data":[]}'),
            new Response(400, [], '{"message":"File exceeds the size limit"}'),
            new Response(200, [], '{"data":[]}'),
            new Response(200, [], '{"data":{"files":[{"dataFile":{"id":10}}]}}'),
        ]))]));
        $repository = new MemoryDepositRepository();
        $workflow = new DepositWorkflow($repository);
        $creates = 0;
        $create = function () use (&$creates): string {
            $creates++;
            return 'doi:10.1234/ABC';
        };
        $upload = fn ($doi) => $actions->add($doi, 'data.zip', __FILE__);

        try {
            $workflow->run(1, $this->manifest, $create, $upload, fn () => $this->fail('Complete'));
            $this->fail('Dataverse rejected the upload');
        } catch (UploadNotSentException $e) {
            $this->assertSame('ready', $repository->operation['state']);
        }
        $workflow->run(1, $this->manifest, $create, $upload, fn () => null);

        $this->assertSame('complete', $repository->operation['state']);
        $this->assertSame(1, $creates);
    }

    public static function creationsThatDidNotCreateADataset(): array
    {
        $request = new Request('POST', 'https://example.test/api/dataverses/test/datasets');

        return [
            'rejected by Dataverse' => [
                new ClientException('rejected', $request, new Response(400, [], '{"message":"Invalid license"}')),
            ],
            'Dataverse unreachable' => [new ConnectException('refused', $request, null, ['errno' => 7])],
        ];
    }

    /** @dataProvider creationsThatDidNotCreateADataset */
    public function testCreationThatDidNotCreateADatasetCanBeTriedAgain(Throwable $failure): void
    {
        $repository = new MemoryDepositRepository();
        $workflow = new DepositWorkflow($repository);
        $creates = 0;
        $create = function () use (&$creates, $failure): string {
            $creates++;
            if ($creates === 1) {
                throw DataverseException::fromTransferException($failure);
            }
            return 'doi:10.1234/ABC';
        };

        try {
            $workflow->run(1, $this->manifest, $create, fn () => [['id' => 10]], fn () => $this->fail('Complete'));
            $this->fail('The dataset was not created');
        } catch (DataverseException $e) {
            $this->assertSame('retired', $repository->operation['state']);
        }
        $workflow->run(1, $this->manifest, $create, fn () => [['id' => 10]], fn () => null);

        $this->assertSame('complete', $repository->operation['state']);
        $this->assertSame(2, $creates);
    }

    public function testTimeoutAfterTheCreationWasSentNeedsReconciliation(): void
    {
        $repository = new MemoryDepositRepository();
        $workflow = new DepositWorkflow($repository);
        $request = new Request('POST', 'https://example.test/api/dataverses/test/datasets');
        $create = fn () => throw DataverseException::fromTransferException(
            new ConnectException('timeout', $request, null, ['errno' => 28, 'pretransfer_time' => 0.2])
        );

        try {
            $workflow->run(1, $this->manifest, $create, fn () => $this->fail('Upload'), fn () => $this->fail('Complete'));
        } catch (DataverseException $e) {
        }

        $this->assertSame('creating', $repository->operation['state']);
    }

    public function testLostCreateResponseDoesNotCreateAgain(): void
    {
        $repository = new MemoryDepositRepository();
        $workflow = new DepositWorkflow($repository);
        $creates = 0;
        $create = function () use (&$creates): string {
            $creates++;
            throw new RuntimeException('Response lost after remote creation');
        };
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $workflow->run(1, $this->manifest, $create, fn () => $this->fail('Upload'), fn () => $this->fail('Complete'));
                $this->fail('Must require reconciliation');
            } catch (RuntimeException $e) {
                $this->assertSame('creating', $repository->operation['state']);
            }
        }
        $this->assertSame(1, $creates);
    }

    public function testLostUploadResponsePreservesDoiAndNeverRepeatsUpload(): void
    {
        $repository = new MemoryDepositRepository();
        $workflow = new DepositWorkflow($repository);
        $uploads = 0;
        $upload = function () use (&$uploads): array {
            $uploads++;
            throw new RuntimeException('Response lost after ZIP extraction');
        };
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $workflow->run(1, $this->manifest, fn () => 'doi:10.1234/ABC', $upload, fn () => $this->fail('Complete'));
                $this->fail('Must require reconciliation');
            } catch (RuntimeException $e) {
                $this->assertSame('uploading', $repository->operation['state']);
                $this->assertSame('doi:10.1234/ABC', $repository->operation['persistent_id']);
            }
        }
        $this->assertSame(1, $uploads);
    }

    public function testRetryAfterLocalFailureUsesSameDoiAndConfirmedReceipts(): void
    {
        $repository = new MemoryDepositRepository();
        $repository->failFinalize = true;
        $workflow = new DepositWorkflow($repository);
        try {
            $workflow->run(1, $this->manifest, fn () => 'doi:10.1234/ABC', fn () => [['id' => 10], ['id' => 11]], fn () => null);
            $this->fail('Database error expected');
        } catch (RuntimeException $e) {
            $this->assertSame('ready', $repository->operation['state']);
        }
        $repository->failFinalize = false;
        $workflow->run(
            1,
            $this->manifest,
            fn () => $this->fail('Duplicate dataset'),
            fn () => $this->fail('Duplicate upload'),
            fn ($doi) => $this->assertSame('doi:10.1234/ABC', $doi)
        );
        $this->assertSame('complete', $repository->operation['state']);
        $workflow->run(1, $this->manifest, fn () => $this->fail(), fn () => $this->fail(), fn () => $this->fail());
    }

    public function testCompletedOperationRejectsDifferentUnsentSelection(): void
    {
        $repository = new MemoryDepositRepository();
        $workflow = new DepositWorkflow($repository);
        $workflow->run(1, $this->manifest, fn () => 'doi:10.1234/ABC', fn () => [['id' => 10]], fn () => null);
        $this->expectException(RuntimeException::class);
        $workflow->run(1, [['sourceId' => 99]], fn () => $this->fail(), fn () => $this->fail(), fn () => $this->fail());
    }

    public function testChangedSourceSelectionIsAdoptedBeforeTheDatasetIsCreated(): void
    {
        $repository = new MemoryDepositRepository();
        $repository->reserve(1, $this->manifest);
        $workflow = new DepositWorkflow($repository);
        $changedManifest = [['sourceId' => 8, 'sha256' => 'def', 'size' => 3, 'name' => 'other.csv']];

        $workflow->run(1, $changedManifest, fn () => 'doi:10.1234/ABC', fn () => [['id' => 10]], fn () => null);

        $this->assertSame('complete', $repository->operation['state']);
        $this->assertSame($changedManifest, json_decode($repository->operation['manifest'], true));
    }

    public function testFileReplacedAfterARejectedUploadReplacesThePartialDataset(): void
    {
        $repository = new MemoryDepositRepository();
        $workflow = new DepositWorkflow($repository);
        $discarded = [];
        $persistentIds = ['doi:10.1234/FIRST', 'doi:10.1234/SECOND'];
        $create = function () use (&$persistentIds): string {
            return array_shift($persistentIds);
        };
        $changedManifest = [['sourceId' => 8, 'sha256' => 'def', 'size' => 3, 'name' => 'other.csv']];
        $discard = function (string $persistentId) use (&$discarded): void {
            $discarded[] = $persistentId;
        };

        try {
            $workflow->run(
                1,
                $this->manifest,
                $create,
                fn () => throw new UploadNotSentException('data.zip', new DataverseException('File too large')),
                fn () => null,
                $discard
            );
        } catch (UploadNotSentException $e) {
        }
        $workflow->run(1, $changedManifest, $create, fn () => [['id' => 11]], fn () => null, $discard);

        $this->assertSame(['doi:10.1234/FIRST'], $discarded);
        $this->assertSame('complete', $repository->operation['state']);
        $this->assertSame('doi:10.1234/SECOND', $repository->operation['persistent_id']);
    }

    public function testDiscardWithLostResponseIsFinishedByTheNextAttempt(): void
    {
        $repository = new MemoryDepositRepository();
        $workflow = new DepositWorkflow($repository);
        try {
            $workflow->run(
                1,
                $this->manifest,
                fn () => 'doi:10.1234/FIRST',
                fn () => throw new UploadNotSentException('data.zip', new DataverseException('File too large')),
                fn () => null
            );
        } catch (UploadNotSentException $e) {
        }
        $changedManifest = [['sourceId' => 8, 'sha256' => 'def', 'size' => 3, 'name' => 'other.csv']];
        try {
            $workflow->run(
                1,
                $changedManifest,
                fn () => $this->fail('Created before the discard finished'),
                fn () => $this->fail('Upload'),
                fn () => $this->fail('Complete'),
                fn () => throw new DataverseException('Response lost after the remote deletion')
            );
        } catch (DataverseException $e) {
        }
        $this->assertSame('discarding', $repository->operation['state']);
        $discarded = [];

        $workflow->run(
            1,
            $this->manifest,
            fn () => 'doi:10.1234/SECOND',
            fn () => [['id' => 11]],
            fn () => null,
            function (string $persistentId) use (&$discarded): void {
                $discarded[] = $persistentId;
            }
        );

        $this->assertSame(['doi:10.1234/FIRST'], $discarded);
        $this->assertSame('complete', $repository->operation['state']);
    }

    public function testChangedSelectionInAnotherRepositoryNeedsReconciliation(): void
    {
        $repository = new MemoryDepositRepository();
        $workflow = new DepositWorkflow($repository);
        $manifest = [['sourceId' => 4, 'repository' => 'https://a.example/dataverse/x']];
        try {
            $workflow->run(
                1,
                $manifest,
                fn () => 'doi:10.1234/ABC',
                fn () => throw new UploadNotSentException('data.zip', new DataverseException('File too large')),
                fn () => null
            );
        } catch (UploadNotSentException $e) {
        }

        $this->expectException(RuntimeException::class);
        $workflow->run(
            1,
            [['sourceId' => 8, 'repository' => 'https://b.example/dataverse/y']],
            fn () => $this->fail('Created'),
            fn () => $this->fail('Upload'),
            fn () => $this->fail('Complete'),
            fn () => $this->fail('Discarded a dataset of another repository')
        );
    }

    public function testRejectionIsReportedWhenTheDepositCannotBeRetired(): void
    {
        $repository = new class () extends MemoryDepositRepository {
            public function transition(int $submissionId, string $from, string $to, array $values = []): void
            {
                if ($to === 'retired') {
                    throw new RuntimeException('Concurrent mutation');
                }
                parent::transition($submissionId, $from, $to, $values);
            }
        };
        $rejection = DataverseException::fromTransferException(new ClientException(
            'rejected',
            new Request('POST', 'https://example.test/api/dataverses/test/datasets'),
            new Response(400, [], '{"message":"Invalid license"}')
        ));

        try {
            (new DepositWorkflow($repository))->run(
                1,
                $this->manifest,
                fn () => throw $rejection,
                fn () => $this->fail('Upload'),
                fn () => $this->fail('Complete')
            );
            $this->fail('Dataverse rejected the dataset');
        } catch (Throwable $e) {
            $this->assertSame($rejection, $e);
        }
    }

    public function testCreationIsPreparedOnlyWhileTheDepositIsReserved(): void
    {
        $repository = new MemoryDepositRepository();
        $workflow = new DepositWorkflow($repository);
        $preparations = 0;
        $prepare = function () use (&$preparations): void {
            $preparations++;
        };
        $upload = fn () => throw new UploadNotSentException('data.zip', new DataverseException('Ingest still running'));

        try {
            $workflow->run(1, $this->manifest, fn () => 'doi:10.1234/ABC', $upload, fn () => null, null, $prepare);
        } catch (UploadNotSentException $e) {
        }
        $workflow->run(1, $this->manifest, fn () => $this->fail('Created again'), fn () => [['id' => 10]], fn () => null, null, $prepare);

        $this->assertSame(1, $preparations);
    }
}
