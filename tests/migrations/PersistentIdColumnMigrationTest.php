<?php

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;

import('lib.pkp.tests.PKPTestCase');
import('plugins.generic.dataverse.classes.migration.PersistentIdColumnMigration');
import('plugins.generic.dataverse.classes.migration.UniquePersistentIdMigration');

class PersistentIdColumnMigrationTest extends PKPTestCase
{
    private $studyIds = [];
    private $storedPersistentIds;
    private $errorLog;

    protected function setUp(): void
    {
        parent::setUp();
        $this->errorLog = ini_get('error_log');
        $this->storedPersistentIds = Capsule::table('dataverse_studies')->pluck('persistent_id', 'study_id')->all();
    }

    protected function tearDown(): void
    {
        (new PersistentIdColumnMigration())->up();
        Capsule::table('dataverse_studies')->whereIn('study_id', $this->studyIds)->delete();
        foreach ($this->storedPersistentIds as $studyId => $persistentId) {
            Capsule::table('dataverse_studies')
                ->where('study_id', $studyId)
                ->update(['persistent_id' => $persistentId]);
        }
        (new UniquePersistentIdMigration())->up();
        ini_set('error_log', $this->errorLog);
        parent::tearDown();
    }

    private function dropPersistentIdColumn(): void
    {
        if (UniquePersistentIdMigration::hasIndex()) {
            Capsule::schema()->table('dataverse_studies', function (Blueprint $table) {
                $table->dropUnique(UniquePersistentIdMigration::INDEX_NAME);
            });
        }
        Capsule::schema()->table('dataverse_studies', function (Blueprint $table) {
            $table->dropColumn('persistent_id');
        });
    }

    private function insertStudy(string $persistentUri): int
    {
        $studyId = Capsule::table('dataverse_studies')->insertGetId([
            'submission_id' => 0,
            'edit_uri' => '',
            'edit_media_uri' => '',
            'statement_uri' => '',
            'persistent_uri' => $persistentUri,
        ], 'study_id');
        $this->studyIds[] = $studyId;

        return $studyId;
    }

    private function storedPersistentId(int $studyId): ?string
    {
        return Capsule::table('dataverse_studies')->where('study_id', $studyId)->value('persistent_id');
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
        $this->assertTrue(UniquePersistentIdMigration::hasIndex());
    }

    public function testExistingPersistentIdsAreKept(): void
    {
        $studyId = $this->insertStudy('https://doi.org/10.5072/FK2/MIGR05');
        Capsule::table('dataverse_studies')
            ->where('study_id', $studyId)
            ->update(['persistent_id' => 'doi:10.5072/fk2/migr05']);

        (new PersistentIdColumnMigration())->up();

        $this->assertSame('doi:10.5072/fk2/migr05', $this->storedPersistentId($studyId));
    }
}
