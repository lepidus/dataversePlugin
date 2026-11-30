<?php

use APP\plugins\generic\dataverse\classes\facades\Repo;
use APP\plugins\generic\dataverse\classes\migrations\PersistentIdColumnMigration;
use APP\plugins\generic\dataverse\classes\migrations\UniquePersistentIdMigration;
use APP\plugins\generic\dataverse\tests\helpers\CreatesTestContext;
use APP\publication\Publication;
use APP\submission\Submission;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PKP\context\Context;
use PKP\tests\PKPTestCase;

class PersistentIdColumnMigrationTest extends PKPTestCase
{
    use CreatesTestContext;

    private Context $context;
    private array $storedPersistentIds;
    private string $errorLog;

    protected function setUp(): void
    {
        parent::setUp();
        $this->errorLog = (string) ini_get('error_log');
        $this->storedPersistentIds = DB::table('dataverse_studies')->pluck('persistent_id', 'study_id')->all();
        $this->context = $this->createTestContext();
    }

    protected function tearDown(): void
    {
        $this->deleteTestContext($this->context);
        (new PersistentIdColumnMigration())->up();
        foreach ($this->storedPersistentIds as $studyId => $persistentId) {
            DB::table('dataverse_studies')->where('study_id', $studyId)->update(['persistent_id' => $persistentId]);
        }
        (new UniquePersistentIdMigration())->up();
        ini_set('error_log', $this->errorLog);
        parent::tearDown();
    }

    private function dropPersistentIdColumn(): void
    {
        if (Schema::hasIndex('dataverse_studies', UniquePersistentIdMigration::INDEX_NAME)) {
            Schema::table('dataverse_studies', function (Blueprint $table) {
                $table->dropUnique(UniquePersistentIdMigration::INDEX_NAME);
            });
        }
        Schema::table('dataverse_studies', function (Blueprint $table) {
            $table->dropColumn('persistent_id');
        });
    }

    private function insertStudy(string $persistentUri): int
    {
        $submission = new Submission();
        $submission->setData('contextId', $this->context->getId());
        $submissionId = Repo::submission()->add($submission, new Publication(), $this->context);

        return DB::table('dataverse_studies')->insertGetId([
            'submission_id' => $submissionId,
            'edit_uri' => '',
            'edit_media_uri' => '',
            'statement_uri' => '',
            'persistent_uri' => $persistentUri,
        ], 'study_id');
    }

    private function storedPersistentId(int $studyId): ?string
    {
        return DB::table('dataverse_studies')->where('study_id', $studyId)->value('persistent_id');
    }

    public function testPersistentIdIsReadFromPersistentUri(): void
    {
        $expectedPersistentIds = [
            'https://doi.org/10.5072/FK2/ABC123' => 'doi:10.5072/FK2/ABC123',
            'http://dx.doi.org/10.5072/FK2/ABC123' => 'doi:10.5072/FK2/ABC123',
            'https://hdl.handle.net/20.500.12345/ABC' => 'hdl:20.500.12345/ABC',
            'https://dataverse.example.org/dataset.xhtml?id=1' => null,
        ];

        foreach ($expectedPersistentIds as $persistentUri => $persistentId) {
            $this->assertSame($persistentId, PersistentIdColumnMigration::getPersistentIdFromUri($persistentUri));
        }
    }

    public function testMissingColumnIsAddedAndFilledFromPersistentUri(): void
    {
        ini_set('error_log', '/dev/null');
        $this->dropPersistentIdColumn();
        $doiStudyId = $this->insertStudy('https://doi.org/10.5072/FK2/MIGR03');
        $handleStudyId = $this->insertStudy('https://hdl.handle.net/20.500.12345/MIGR04');
        $unrecognizedStudyId = $this->insertStudy('https://dataverse.example.org/dataset.xhtml?id=5');

        (new PersistentIdColumnMigration())->up();
        (new UniquePersistentIdMigration())->up();

        $this->assertSame('doi:10.5072/FK2/MIGR03', $this->storedPersistentId($doiStudyId));
        $this->assertSame('hdl:20.500.12345/MIGR04', $this->storedPersistentId($handleStudyId));
        $this->assertNull($this->storedPersistentId($unrecognizedStudyId));
        $this->assertTrue(Schema::hasIndex('dataverse_studies', UniquePersistentIdMigration::INDEX_NAME));
    }

    public function testExistingPersistentIdsAreKept(): void
    {
        $studyId = $this->insertStudy('https://doi.org/10.5072/FK2/MIGR05');
        DB::table('dataverse_studies')
            ->where('study_id', $studyId)
            ->update(['persistent_id' => 'doi:10.5072/fk2/migr05']);

        (new PersistentIdColumnMigration())->up();

        $this->assertSame('doi:10.5072/fk2/migr05', $this->storedPersistentId($studyId));
    }
}
