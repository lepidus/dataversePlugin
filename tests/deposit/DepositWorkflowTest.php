<?php

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

import('plugins.generic.dataverse.classes.deposit.DepositRepository');
import('plugins.generic.dataverse.classes.deposit.DepositWorkflow');
import('plugins.generic.dataverse.classes.dataverseConfiguration.DataverseConfiguration');
import('plugins.generic.dataverse.classes.exception.DataverseException');
import('plugins.generic.dataverse.classes.exception.UploadNotSentException');
import('plugins.generic.dataverse.dataverseAPI.actions.DatasetFileActions');

class MemoryDepositRepository extends DepositRepository
{
    /** @var array|null */
    public $operation = null;

    /** @var bool */
    public $failFinalize = false;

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
    /** @var array<int, array<string, int|string>> */
    private $manifest = [['sourceId' => 4, 'sha256' => 'abc', 'size' => 12, 'name' => 'data.zip']];

    public function testUploadRejectedByDataverseCanBeTriedAgainOnTheSameDataset(): void
    {
        $configuration = new DataverseConfiguration();
        $configuration->setDataverseUrl('https://example.test/dataverse/test');
        $configuration->setAPIToken('test-token');
        $actions = new DatasetFileActions($configuration, new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(400, [], '{"message":"File exceeds the size limit"}'),
            new Response(200, [], '{"data":{"files":[{"dataFile":{"id":10}}]}}'),
        ]))]));
        $repository = new MemoryDepositRepository();
        $workflow = new DepositWorkflow($repository);
        $creates = 0;
        $create = function () use (&$creates): string {
            $creates++;
            return 'doi:10.1234/ABC';
        };
        $upload = function ($doi) use ($actions): array {
            return $actions->add($doi, 'data.zip', __FILE__);
        };

        try {
            $workflow->run(1, $this->manifest, $create, $upload, function () {
                $this->fail('Complete');
            });
            $this->fail('Dataverse rejected the upload');
        } catch (UploadNotSentException $e) {
            $this->assertSame('ready', $repository->operation['state']);
            $this->assertSame('data.zip', $e->getFileName());
        }
        $workflow->run(1, $this->manifest, $create, $upload, function () {
        });

        $this->assertSame('complete', $repository->operation['state']);
        $this->assertSame(1, $creates);
    }

    public function creationsThatDidNotCreateADataset(): array
    {
        $request = new Request('POST', 'https://example.test/api/dataverses/test/datasets');

        return [
            'rejected by Dataverse' => [
                new ClientException('rejected', $request, new Response(400, [], '{"message":"Invalid license"}')),
            ],
            'Dataverse unreachable' => [new ConnectException('refused', $request, null, ['errno' => 7])],
        ];
    }

    /**
     * @dataProvider creationsThatDidNotCreateADataset
     */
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
        $upload = function (): array {
            return [['id' => 10]];
        };

        try {
            $workflow->run(1, $this->manifest, $create, $upload, function () {
                $this->fail('Complete');
            });
            $this->fail('The dataset was not created');
        } catch (DataverseException $e) {
            $this->assertSame('retired', $repository->operation['state']);
        }
        $workflow->run(1, $this->manifest, $create, $upload, function () {
        });

        $this->assertSame('complete', $repository->operation['state']);
        $this->assertSame(2, $creates);
    }

    public function testTimeoutAfterTheCreationWasSentNeedsReconciliation(): void
    {
        $repository = new MemoryDepositRepository();
        $workflow = new DepositWorkflow($repository);
        $request = new Request('POST', 'https://example.test/api/dataverses/test/datasets');
        $create = function () use ($request): string {
            throw DataverseException::fromTransferException(
                new ConnectException('timeout', $request, null, ['errno' => 28, 'pretransfer_time' => 0.2])
            );
        };

        try {
            $workflow->run(1, $this->manifest, $create, function () {
                $this->fail('Upload');
            }, function () {
                $this->fail('Complete');
            });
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
                $workflow->run(1, $this->manifest, $create, function (): void {
                    $this->fail('Upload');
                }, function (): void {
                    $this->fail('Complete');
                });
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
                $workflow->run(1, $this->manifest, function (): string {
                    return 'doi:10.1234/ABC';
                }, $upload, function (): void {
                    $this->fail('Complete');
                });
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
            $workflow->run(1, $this->manifest, function (): string {
                return 'doi:10.1234/ABC';
            }, function (): array {
                return [['id' => 10], ['id' => 11]];
            }, function (): void {
            });
            $this->fail('Database error expected');
        } catch (RuntimeException $e) {
            $this->assertSame('ready', $repository->operation['state']);
        }
        $repository->failFinalize = false;
        $workflow->run(
            1,
            $this->manifest,
            function (): void {
                $this->fail('Duplicate dataset');
            },
            function (): void {
                $this->fail('Duplicate upload');
            },
            function (string $doi): void {
                $this->assertSame('doi:10.1234/ABC', $doi);
            }
        );
        $this->assertSame('complete', $repository->operation['state']);
        $workflow->run(1, $this->manifest, function (): void {
            $this->fail('Duplicate dataset');
        }, function (): void {
            $this->fail('Duplicate upload');
        }, function (): void {
            $this->fail('Duplicate finalization');
        });
    }

    public function testChangedSourceSelectionCannotResumePartialDeposit(): void
    {
        $repository = new MemoryDepositRepository();
        $repository->reserve(1, $this->manifest);
        $workflow = new DepositWorkflow($repository);
        $this->expectException(RuntimeException::class);
        $workflow->run(1, [['sourceId' => 8]], function (): void {
            $this->fail('Duplicate dataset');
        }, function (): void {
            $this->fail('Duplicate upload');
        }, function (): void {
            $this->fail('Duplicate finalization');
        });
    }

    public function testCompletedDepositRejectsChangedSourceSelection(): void
    {
        $repository = new MemoryDepositRepository();
        $workflow = new DepositWorkflow($repository);
        $workflow->run(
            1,
            $this->manifest,
            function (): string {
                return 'doi:10.1234/ABC';
            },
            function (): array {
                return [['id' => 10]];
            },
            function (): void {
            }
        );

        $this->expectException(RuntimeException::class);
        $workflow->run(
            1,
            [['sourceId' => 8]],
            function (): void {
                $this->fail('Duplicate dataset');
            },
            function (): void {
                $this->fail('Duplicate upload');
            },
            function (): void {
                $this->fail('Duplicate finalization');
            }
        );
    }
}
