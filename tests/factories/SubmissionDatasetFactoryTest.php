<?php

use APP\core\Application;
use PKP\tests\PKPTestCase;
use APP\submission\Submission;
use APP\publication\Publication;
use APP\author\Author;
use PKP\doi\Doi;
use PKP\user\User;
use APP\core\Request;
use PKP\core\Registry;
use PKP\file\TemporaryFile;
use PKP\file\TemporaryFileDAO;
use PKP\db\DAORegistry;
use PKP\services\PKPSchemaService;
use Illuminate\Support\LazyCollection;
use APP\plugins\generic\dataverse\classes\APACitation;
use APP\plugins\generic\dataverse\classes\entities\Dataset;
use APP\plugins\generic\dataverse\classes\entities\DatasetContact;
use APP\plugins\generic\dataverse\classes\entities\DatasetAuthor;
use APP\plugins\generic\dataverse\classes\entities\DatasetFile;
use APP\plugins\generic\dataverse\classes\entities\DatasetRelatedPublication;
use APP\plugins\generic\dataverse\classes\draftDatasetFile\DraftDatasetFile;
use APP\plugins\generic\dataverse\classes\draftDatasetFile\DAO as DraftDatasetFileDao;
use APP\plugins\generic\dataverse\classes\draftDatasetFile\Repository as DraftDatasetFileRepo;
use APP\plugins\generic\dataverse\classes\factories\SubmissionDatasetFactory;
use APP\plugins\generic\dataverse\dataverseAPI\DataverseClient;
use APP\plugins\generic\dataverse\dataverseAPI\actions\DataverseCollectionActions;

class SubmissionDatasetFactoryTest extends PKPTestCase
{
    private $submission;
    private $publication;
    private $author;
    private $locale;
    private $user;
    private $journal;
    private $temporaryFile;
    private $draftDatasetFile;
    private $mockDraftDatasetFileRepo;
    private $mockDataverseClient;

    protected function setUp(): void
    {
        parent::setUp();

        $this->locale = 'en';
        $this->submission = $this->createTestSubmission();

        $this->registerMockRequest();
        $this->registerMockContextDAO();
        $this->registerMockTemporaryFileDAO();
        $this->mockDraftDatasetFileRepo = $this->createMockDraftDatasetFileRepo();
        $this->mockDataverseClient = $this->createMockDataverseClient();
    }

    protected function getMockedRegistryKeys(): array
    {
        return ['request'];
    }

    protected function getMockedDAOs(): array
    {
        return [$this->getContextDAOName(), 'TemporaryFileDAO'];
    }

    private function createMockDataverseClient(): DataverseClient
    {
        $mockCollectionActions = Mockery::mock(DataverseCollectionActions::class);
        $mockCollectionActions->shouldReceive('getRequiredMetadata')->andReturn([]);
        $mockCollectionActions->shouldReceive('getFlattenedFields')->andReturn([]);

        $mockClient = Mockery::mock(DataverseClient::class);
        $mockClient->shouldReceive('getDataverseCollectionActions')->andReturn($mockCollectionActions);

        return $mockClient;
    }

    private function registerMockRequest(): void
    {
        $this->user = new User();
        $this->user->setId(rand());
        $this->user->setGivenName('John', $this->locale);
        $this->user->setFamilyName('Doe', $this->locale);

        $mockRequest = $this->getMockBuilder(Request::class)
            ->onlyMethods(['getUser', 'getUserVar', 'getContext'])
            ->getMock();
        $mockRequest->expects($this->any())
            ->method('getUser')
            ->will($this->returnValue($this->user));
        $mockRequest->expects($this->any())
            ->method('getUserVar')
            ->will($this->returnValue(null));
        $mockRequest->expects($this->any())
            ->method('getContext')
            ->will($this->returnValue(null));
        Registry::set('request', $mockRequest);
    }

    private function getContextDAOName(): string
    {
        return Application::get()->getName() === 'ojs2' ? 'JournalDAO' : 'ServerDAO';
    }

    private function registerMockContextDAO(): void
    {
        $contextDAOClass = Application::get()->getName() === 'ojs2'
            ? \APP\journal\JournalDAO::class
            : \APP\server\ServerDAO::class;
        $contextDAO = $this->getMockBuilder($contextDAOClass)
            ->onlyMethods(['getById'])
            ->getMock();

        $this->journal = $contextDAO->newDataObject();
        $this->journal->setPrimaryLocale($this->locale);
        $this->journal->setName('Dataverse Preprints', $this->locale);

        $contextDAO->expects($this->any())
            ->method('getById')
            ->will($this->returnValue($this->journal));

        DAORegistry::registerDAO($this->getContextDAOName(), $contextDAO);
    }

    private function createMockDraftDatasetFileRepo()
    {
        $schemaService = new PKPSchemaService();
        $draftDatasetFileDao = new DraftDatasetFileDao($schemaService);
        $draftDatasetFileRepo = $this->getMockBuilder(DraftDatasetFileRepo::class)
            ->setConstructorArgs([$draftDatasetFileDao])
            ->setMethods(['getBySubmissionId'])
            ->getMock();

        $draftDatasetFile = new DraftDatasetFile();
        $draftDatasetFile->setId(rand());
        $draftDatasetFile->setData('submissionId', $this->submission->getId());
        $draftDatasetFile->setData('userId', $this->user->getId());
        $draftDatasetFile->setFileId($this->temporaryFile->getId());
        $draftDatasetFile->setData('fileName', 'test.pdf');
        $this->draftDatasetFile = $draftDatasetFile;

        $collectionFiles = LazyCollection::make(function () use ($draftDatasetFile) {
            yield $draftDatasetFile->getId() => $draftDatasetFile;
        });

        $draftDatasetFileRepo->expects($this->any())
            ->method('getBySubmissionId')
            ->will($this->returnValue($collectionFiles));

        return $draftDatasetFileRepo;
    }

    private function registerMockTemporaryFileDAO(): void
    {
        $temporaryFileDAO = $this->getMockBuilder(TemporaryFileDAO::class)
            ->setMethods(['getTemporaryFile'])
            ->getMock();

        $this->temporaryFile = $this->createPartialMock(TemporaryFile::class, ['getFilePath']);
        $this->temporaryFile->method('getFilePath')->willReturn(__FILE__);
        $this->temporaryFile->setId(rand());
        $this->temporaryFile->setServerFileName('sample.pdf');
        $this->temporaryFile->setOriginalFileName('sample.pdf');

        $temporaryFileDAO->expects($this->any())
            ->method('getTemporaryFile')
            ->will($this->returnValue($this->temporaryFile));

        DAORegistry::registerDAO('TemporaryFileDAO', $temporaryFileDAO);
    }

    private function createTestSubmission(): Submission
    {
        $submission = new Submission();
        $submission->setId(rand());
        $submission->setData('contextId', rand());
        $submission->setData('dateSubmitted', '2021-01-01 15:00:00');
        $submission->setData('locale', $this->locale);
        $submission->setData('datasetLanguage', 'English');
        $submission->setData('datasetSubject', 'Other');
        $submission->setData('datasetLicense', 'CC BY 4.0');
        $submission->setData('datasetRelationType', 'IsCitedBy');

        $author = new Author();
        $author->setId(rand());
        $author->setData('locale', $this->locale);
        $author->setGivenName('Iris', $this->locale);
        $author->setFamilyName('Castanheiras', $this->locale);
        $author->setEmail('iris@testmail.com');
        $author->setAffiliation('Dataverse', $this->locale);
        $author->setOrcid('https://orcid.org/0000-0000-0000-0000');

        $collectionAuthors = LazyCollection::make(function () use ($author) {
            yield $author->getId() => $author;
        });

        $publication = new Publication();
        $publication->setId(rand());
        $publication->setData('locale', $this->locale);
        $publication->setData('title', 'The Rise of The Machine Empire');
        $publication->setData('abstract', 'An example abstract');
        $publication->setData('keywords', ['Modern History'], $this->locale);
        $doiObject = new Doi();
        $doiObject->setData('doi', '10.1234/LepidusPreprints.1245');
        $publication->setData('doiObject', $doiObject);

        $author->setData('publicationId', $publication->getId());
        $publication->setData('submissionId', $submission->getId());
        $publication->setData('primaryContactId', $author->getId());
        $publication->setData('authors', $collectionAuthors);
        $submission->setData('currentPublicationId', $publication->getId());
        $submission->setData('publications', [$publication]);

        $this->author = $author;
        $this->publication = $publication;

        return $submission;
    }

    public function testMissingResearchFileDoesNotCreateReadmeOnlyDatasetOrDeleteDraft(): void
    {
        $readme = clone $this->draftDatasetFile;
        $readme->setId(10);
        $readme->setData('fileId', 10);
        $readme->setData('fileName', 'README.txt');
        $data = clone $this->draftDatasetFile;
        $data->setId(11);
        $data->setData('fileId', 11);
        $data->setData('fileName', 'data.csv');
        $repository = $this->createMock(DraftDatasetFileRepo::class);
        $repository->method('getBySubmissionId')->willReturn(new LazyCollection([$readme, $data]));
        $repository->expects($this->never())->method('delete');
        $temporaryFileDAO = $this->createMock(TemporaryFileDAO::class);
        $temporaryFileDAO->method('getExpiredFiles')->willReturn([]);
        $temporaryFileDAO->method('getTemporaryFile')->willReturnCallback(function ($id) {
            return $id === 10 ? $this->temporaryFile : null;
        });
        DAORegistry::registerDAO('TemporaryFileDAO', $temporaryFileDAO);
        $factory = new SubmissionDatasetFactory($this->submission);
        $factory->setDraftDatasetFileRepo($repository);
        $factory->setDataverseClient($this->mockDataverseClient);
        $this->expectException(\APP\plugins\generic\dataverse\classes\exception\MissingDepositFileException::class);
        $factory->getDataset();
    }

    public function testMetadataPreviewDoesNotReadOrDeleteMissingSourceFiles(): void
    {
        $repository = $this->createMock(DraftDatasetFileRepo::class);
        $repository->expects($this->never())->method('getBySubmissionId');
        $repository->expects($this->never())->method('delete');
        $factory = new SubmissionDatasetFactory($this->submission, false);
        $factory->setDraftDatasetFileRepo($repository);
        $factory->setDataverseClient($this->mockDataverseClient);
        $dataset = $factory->getDataset();
        $this->assertSame([], $dataset->getFiles());
        $this->assertNotEmpty($dataset->getTitle());
    }

    public function testAuthorWithoutOrcidHasNoDatasetIdentifier(): void
    {
        $this->author->setOrcid(null);
        $factory = new SubmissionDatasetFactory($this->submission, false);
        $factory->setDataverseClient($this->mockDataverseClient);

        set_error_handler(function ($severity, $message, $file, $line) {
            if ($severity === E_DEPRECATED) {
                throw new \ErrorException($message, 0, $severity, $file, $line);
            }
            return false;
        });
        try {
            $dataset = $factory->getDataset();
        } finally {
            restore_error_handler();
        }

        $authors = array_values($dataset->getAuthors());
        $this->assertNull($authors[0]->getIdentifier());
    }

    public function testFactoryCreateDatasetFromSubmission(): void
    {
        $factory = new SubmissionDatasetFactory($this->submission);
        $factory->setDraftDatasetFileRepo($this->mockDraftDatasetFileRepo);
        $factory->setDataverseClient($this->mockDataverseClient);
        $dataset = $factory->getDataset();

        $datasetAuthor = new DatasetAuthor(
            $this->author->getFullName(false, true),
            $this->author->getLocalizedData('affiliation'),
            DatasetAuthor::IDENTIFIER_SCHEME_ORCID,
            explode('https://orcid.org/', $this->author->getOrcid())[1]
        );
        $datasetContact = new DatasetContact(
            $this->author->getFullName(false, true),
            $this->author->getEmail(),
            $this->author->getLocalizedData('affiliation')
        );
        $datasetDepositor = $this->user->getFullName(false, true)
            . ' (via ' . $this->journal->getLocalizedName() . ')';

        $apaCitation = new APACitation();
        $submissionCitation = $apaCitation->getFormattedCitationBySubmission($this->submission);
        $doiObject = $this->publication->getData('doiObject');
        $datasetRelatedPublication = new DatasetRelatedPublication(
            'IsCitedBy',
            $submissionCitation,
            'doi',
            $doiObject->getDoi(),
            $doiObject->getResolvingUrl()
        );
        $currentDate = date('Y-m-d', time());

        $datasetFile = new DatasetFile();
        $datasetFile->setId($this->temporaryFile->getId());
        $datasetFile->setOriginalFileName($this->temporaryFile->getOriginalFileName());
        $datasetFile->setPath($this->temporaryFile->getFilePath());

        $expectedDataset = new Dataset();
        $datasetTitlePrefix = __('plugins.generic.dataverse.dataset.titlePrefix');
        $expectedDataset->setTitle($datasetTitlePrefix . $this->publication->getLocalizedTitle());
        $expectedDataset->setDescription($this->publication->getLocalizedData('abstract'));
        $expectedDataset->setKeywords($this->publication->getLocalizedData('keywords'));
        $expectedDataset->setLanguage($this->submission->getData('datasetLanguage'));
        $expectedDataset->setSubject($this->submission->getData('datasetSubject'));
        $expectedDataset->setLicense($this->submission->getData('datasetLicense'));
        $expectedDataset->setAuthors([$this->author->getId() => $datasetAuthor]);
        $expectedDataset->setContact($datasetContact);
        $expectedDataset->setDepositor($datasetDepositor);
        $expectedDataset->setDateOfDeposit($currentDate);
        $expectedDataset->setRelatedPublication($datasetRelatedPublication);
        $expectedDataset->setFiles([$this->draftDatasetFile->getId() => $datasetFile]);

        $this->assertEquals($expectedDataset, $dataset);
    }
}
