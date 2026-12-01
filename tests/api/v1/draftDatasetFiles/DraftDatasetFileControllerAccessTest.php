<?php

use APP\core\Application;
use APP\core\Request as PKPRequest;
use APP\plugins\generic\dataverse\api\v1\draftDatasetFiles\DraftDatasetFileController;
use APP\plugins\generic\dataverse\classes\draftDatasetFile\DraftDatasetFile;
use APP\plugins\generic\dataverse\classes\draftDatasetFile\Repository as DraftDatasetFileRepository;
use APP\submission\Submission;
use Illuminate\Http\Request;
use Illuminate\Support\LazyCollection;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PKP\core\Registry;
use PKP\db\DAORegistry;
use PKP\file\TemporaryFileDAO;
use PKP\tests\PKPTestCase;
use PKP\user\User;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class DraftDatasetFileControllerAccessTest extends PKPTestCase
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

        $this->submission = new Submission();
        $this->submission->setId(self::SUBMISSION_ID);

        $user = new User();
        $user->setId(self::USER_ID);
        $pkpRequest = $this->createMock(PKPRequest::class);
        $pkpRequest->method('getUser')->willReturn($user);
        Registry::set('request', $pkpRequest);
    }

    private function createController(): DraftDatasetFileController
    {
        $controller = $this->getMockBuilder(DraftDatasetFileController::class)
            ->onlyMethods(['getAuthorizedContextObject'])
            ->getMock();
        $controller->method('getAuthorizedContextObject')
            ->willReturnCallback(fn (int $assocType) => $assocType === Application::ASSOC_TYPE_SUBMISSION ? $this->submission : null);

        return $controller;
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

        $response = $this->createController()->getMany(Request::create('/draftDatasetFiles', 'GET'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], $response->getData(true)['items']);
    }

    public function testDraftOfAnotherSubmissionIsNotDeleted(): void
    {
        $draftOfAnotherSubmission = new DraftDatasetFile();
        $draftOfAnotherSubmission->setId(11);
        $draftOfAnotherSubmission->setData('submissionId', 99);
        $repository = $this->mockRepository();
        $repository->shouldReceive('get')->with(11)->andReturn($draftOfAnotherSubmission);
        $repository->shouldNotReceive('delete');

        $response = $this->createController()->delete(Request::create('/draftDatasetFiles?fileId=11', 'DELETE'));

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
        $this->mockRepository()->shouldNotReceive('addFromUpload');

        $response = $this->createController()->add(
            Request::create('/draftDatasetFiles', 'POST', ['datasetFile' => ['temporaryFileId' => 31]])
        );

        $this->assertSame(404, $response->getStatusCode());
    }
}
