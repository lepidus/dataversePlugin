<?php

use APP\core\Application;
use APP\core\Request as PKPRequest;
use APP\plugins\generic\dataverse\api\v1\dataverse\DataverseController;
use APP\facades\Repo;
use APP\plugins\generic\dataverse\classes\entities\DataverseCollection;
use APP\plugins\generic\dataverse\dataverseAPI\actions\DataverseCollectionActions;
use APP\plugins\generic\dataverse\dataverseAPI\DataverseClient;
use APP\submission\Submission;
use Illuminate\Support\LazyCollection;
use PKP\core\Dispatcher;
use PKP\site\Site;
use PKP\emailTemplate\Repository as EmailTemplateRepository;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PKP\core\Registry;
use PKP\facades\Locale;
use PKP\security\Role;
use PKP\tests\PKPTestCase;
use PKP\user\User;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class DataverseControllerTest extends PKPTestCase
{
    private const UNKNOWN_SUBMISSION_ID = 999999999;

    protected function getMockedRegistryKeys(): array
    {
        return ['request'];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $user = new User();
        $user->setId(999999999);
        $pkpRequest = $this->createMock(PKPRequest::class);
        $pkpRequest->method('getUser')->willReturn($user);
        Registry::set('request', $pkpRequest);
    }

    private function canAssociateDataset(array $userRoles): bool
    {
        $submission = new Submission();
        $submission->setId(self::UNKNOWN_SUBMISSION_ID);
        $submission->setData('stageId', WORKFLOW_STAGE_ID_SUBMISSION);

        $authorizedContext = [
            Application::ASSOC_TYPE_SUBMISSION => $submission,
            Application::ASSOC_TYPE_USER_ROLES => $userRoles,
            Application::ASSOC_TYPE_ACCESSIBLE_WORKFLOW_STAGES => [WORKFLOW_STAGE_ID_SUBMISSION => $userRoles],
        ];
        $controller = $this->getMockBuilder(DataverseController::class)
            ->onlyMethods(['getAuthorizedContext'])
            ->getMock();
        $controller->method('getAuthorizedContext')->willReturn($authorizedContext);

        return (new ReflectionMethod($controller, 'canAssociateDataset'))->invoke($controller);
    }

    public function testAuthorCannotAssociateADataset(): void
    {
        $this->assertFalse($this->canAssociateDataset([Role::ROLE_ID_AUTHOR]));
    }

    public function testManagerNotAssignedToTheSubmissionCanAssociateADataset(): void
    {
        $this->assertTrue($this->canAssociateDataset([Role::ROLE_ID_MANAGER]));
    }

    public function testDeleteNotificationIsPrefilledFromTheLocaleWhenTheTemplateIsMissing(): void
    {
        Locale::registerPath(dirname(__DIR__, 4) . '/locale');
        Locale::setLocale('en');
        $context = Application::getContextDAO()->newDataObject();
        $context->setId(42);
        $context->setData('path', 'test');
        $context->setData('name', ['en' => 'Test context']);
        $context->setPrimaryLocale('en');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('url')->willReturn('https://example.org/workflow');
        $pkpRequest = $this->createMock(PKPRequest::class);
        $pkpRequest->method('getContext')->willReturn($context);
        $pkpRequest->method('getDispatcher')->willReturn($dispatcher);
        $site = new Site();
        $site->setPrimaryLocale('en');
        $pkpRequest->method('getSite')->willReturn($site);
        $pkpRequest->method('getBaseUrl')->willReturn('https://example.org');
        Registry::set('request', $pkpRequest);
        $templates = $this->createMock(EmailTemplateRepository::class);
        $templates->method('getByKey')->willReturn(null);
        app()->instance(EmailTemplateRepository::class, $templates);

        $publication = Repo::publication()->newDataObject(['title' => ['en' => 'Sustainable Cities'], 'locale' => 'en']);
        $publication->setId(77);
        $publication->setData('authors', LazyCollection::make([]));
        $submission = Repo::submission()->newDataObject(['locale' => 'en', 'contextId' => 42]);
        $submission->setId(23);
        $submission->setData('publications', [$publication]);
        $submission->setData('currentPublicationId', $publication->getId());
        $collection = new DataverseCollection();
        $collection->setName('Test collection');
        $collectionActions = $this->createMock(DataverseCollectionActions::class);
        $collectionActions->method('get')->willReturn($collection);
        $dataverseClient = $this->createMock(DataverseClient::class);
        $dataverseClient->method('getDataverseCollectionActions')->willReturn($collectionActions);
        $controller = $this->getMockBuilder(DataverseController::class)->onlyMethods([])->getMock();

        $body = (new ReflectionMethod($controller, 'getDeleteDatasetEmailBody'))->invoke($controller, $submission, $dataverseClient);

        $this->assertStringContainsString('has been removed from the Test collection repository', $body);
    }
}
