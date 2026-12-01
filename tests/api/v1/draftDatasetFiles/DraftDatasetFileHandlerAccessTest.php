<?php

use APP\core\Application;
use APP\core\Request as PKPRequest;
use APP\plugins\generic\dataverse\api\v1\draftDatasetFiles\DraftDatasetFileHandler;
use APP\plugins\generic\dataverse\classes\draftDatasetFile\DraftDatasetFile;
use APP\plugins\generic\dataverse\classes\draftDatasetFile\Repository as DraftDatasetFileRepository;
use APP\submission\Submission;
use Illuminate\Support\LazyCollection;
use PKP\core\APIResponse;
use PKP\core\Registry;
use PKP\db\DAORegistry;
use PKP\file\TemporaryFileDAO;
use PKP\tests\PKPTestCase;
use PKP\user\User;
use Psr\Http\Message\ServerRequestInterface;

/**
 * @runTestsInSeparateProcesses
 *
 * @preserveGlobalState disabled
 */
class DraftDatasetFileHandlerAccessTest extends PKPTestCase
{
    private const SUBMISSION_ID = 23;
    private const USER_ID = 5;

    private Submission $submission;

    protected function getMockedRegistryKeys(): array
    {
        return ['request'];
    }

    protected function getMockedContainerKeys(): array
    {
        return [DraftDatasetFileRepository::class];
    }

    protected function getMockedDAOs(): array
    {
        return ['TemporaryFileDAO'];
    }

    protected function setUp(): void
    {
        parent::setUp();
        ini_set('error_log', '/dev/null');

        $this->submission = new Submission();
        $this->submission->setId(self::SUBMISSION_ID);

        $user = new User();
        $user->setId(self::USER_ID);
        $pkpRequest = $this->createMock(PKPRequest::class);
        $pkpRequest->method('getUser')->willReturn($user);
        Registry::set('request', $pkpRequest);
    }

    private function createHandler(): DraftDatasetFileHandler
    {
        $handler = $this->getMockBuilder(DraftDatasetFileHandler::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAuthorizedContextObject'])
            ->getMock();
        $handler->method('getAuthorizedContextObject')
            ->willReturnCallback(function (int $assocType) {
                return $assocType === Application::ASSOC_TYPE_SUBMISSION ? $this->submission : null;
            });

        return $handler;
    }

    private function createRequest(array $queryParams = [], array $body = []): ServerRequestInterface
    {
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn($queryParams);
        $request->method('getParsedBody')->willReturn($body);

        return $request;
    }

    private function mockRepository(): Mockery\MockInterface
    {
        $repository = Mockery::mock(DraftDatasetFileRepository::class);
        app()->instance(DraftDatasetFileRepository::class, $repository);

        return $repository;
    }

    public function testListingIsLimitedToTheAuthorizedSubmission(): void
    {
        $this->mockRepository()->shouldReceive('getBySubmissionId')
            ->once()
            ->with(self::SUBMISSION_ID)
            ->andReturn(LazyCollection::make([]));

        $response = $this->createHandler()->getMany($this->createRequest(), new APIResponse(), []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], json_decode((string) $response->getBody(), true)['items']);
    }

    public function testDraftOfAnotherSubmissionIsNotDeleted(): void
    {
        $draftOfAnotherSubmission = new DraftDatasetFile();
        $draftOfAnotherSubmission->setId(11);
        $draftOfAnotherSubmission->setData('submissionId', 99);
        $repository = $this->mockRepository();
        $repository->shouldReceive('get')->with(11)->andReturn($draftOfAnotherSubmission);
        $repository->shouldNotReceive('delete');

        $response = $this->createHandler()->delete($this->createRequest(['fileId' => 11]), new APIResponse(), []);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testTemporaryFileIsLookedUpForTheCurrentUser(): void
    {
        $temporaryFileDao = $this->createMock(TemporaryFileDAO::class);
        $temporaryFileDao->expects($this->once())
            ->method('getTemporaryFile')
            ->with(31, self::USER_ID)
            ->willReturn(null);
        DAORegistry::registerDAO('TemporaryFileDAO', $temporaryFileDao);
        $this->mockRepository()->shouldNotReceive('add', 'addFromUpload');

        $response = $this->createHandler()->add(
            $this->createRequest([], ['datasetFile' => ['temporaryFileId' => 31]]),
            new APIResponse(),
            []
        );

        $this->assertSame(404, $response->getStatusCode());
    }
}
