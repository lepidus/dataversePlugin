<?php

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\TestCase;

import('plugins.generic.dataverse.classes.migration.PersistentIdColumnMigration');

class PersistentIdColumnMigrationTest extends TestCase
{
    private $tableName;
    private $createdTable = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tableName = 'dataverse_pid_test_' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        try {
            if ($this->createdTable) {
                Capsule::schema()->dropIfExists($this->tableName);
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testPersistentIdIsReadFromPersistentUri(): void
    {
        $expectedPersistentIds = [
            'https://doi.org/10.5072/FK2/ABC123' => 'doi:10.5072/FK2/ABC123',
            'http://dx.doi.org/10.5072/FK2/ABC123' => 'doi:10.5072/FK2/ABC123',
            'https://www.doi.org/10.5072/FK2%2FAbC/?x=1#citation' => 'doi:10.5072/FK2/AbC',
            'https://hdl.handle.net/20.500.12345/AbC/?x=1#citation' => 'hdl:20.500.12345/AbC',
            'perma:https://example.org/my-dataset/' => 'perma:https://example.org/my-dataset/',
            'https://dataverse.example.org/citation?persistentId=perma%3Ahttps%3A%2F%2Fexample.org%2Fmy-dataset%2F' =>
                'perma:https://example.org/my-dataset/',
            'https://dataverse.example.org/dataset.xhtml?persistentId=doi:10.5072/FK2%2FAbC&version=1.0' =>
                'doi:10.5072/FK2/AbC',
            'https://dataverse.example.org/dataset.xhtml?id=1' => null,
            'https://dataverse.example.org/dataset.xhtml?persistentId[]=doi:10.5072/FK2/AbC' => null,
            'https://doi.org/?x=1' => null,
            'https://doi.org/help' => null,
        ];

        foreach ($expectedPersistentIds as $uri => $persistentId) {
            $this->assertSame($persistentId, PersistentIdColumnMigration::getPersistentIdFromUri($uri), $uri);
        }
    }

    public function testMissingColumnIsAddedAndFilled(): void
    {
        $this->createLegacyTable();
        $table = Capsule::table($this->tableName);
        $table->insert([
            [
                'study_id' => 1,
                'submission_id' => 10,
                'persistent_uri' => 'https://doi.org/10.5072/FK2/AbC',
                'edit_uri' => '',
                'statement_uri' => '',
            ],
            [
                'study_id' => 2,
                'submission_id' => 11,
                'persistent_uri' => 'https://dataverse.example.org/dataset.xhtml?id=1',
                'edit_uri' => 'https://dataverse.example.org/dvn/api/data-deposit/v1.1/swordv2/edit/study/hdl:20.500.12345%2FAbC',
                'statement_uri' => '',
            ],
            [
                'study_id' => 3,
                'submission_id' => 12,
                'persistent_uri' => '',
                'edit_uri' => '',
                'statement_uri' => 'https://dataverse.example.org/dvn/api/data-deposit/v1.1/swordv2/statement/study/perma:local%2FAbC',
            ],
        ]);

        $this->migration()->up();

        $this->assertSame([
            1 => 'doi:10.5072/FK2/AbC',
            2 => 'hdl:20.500.12345/AbC',
            3 => 'perma:local/AbC',
        ], $table->orderBy('study_id')->pluck('persistent_id', 'study_id')->all());
    }

    public function testBackfillResumesAndKeepsExistingIds(): void
    {
        $this->createLegacyTable();
        $migration = $this->migration();
        $migration->up();
        $table = Capsule::table($this->tableName);
        $table->insert([
            ['study_id' => 1, 'submission_id' => 10, 'persistent_uri' => 'https://doi.org/10.5072/ABC', 'persistent_id' => 'doi:10.5072/abc'],
            ['study_id' => 2, 'submission_id' => 11, 'persistent_uri' => 'https://doi.org/10.5072/DEF', 'persistent_id' => null],
        ]);

        $migration->up();

        $this->assertSame([1 => 'doi:10.5072/abc', 2 => 'doi:10.5072/DEF'], $table->orderBy('study_id')->pluck('persistent_id', 'study_id')->all());
    }

    public function testUnresolvedStudyIsReportedAndCanBeRepairedBeforeRetry(): void
    {
        $this->createLegacyTable();
        $table = Capsule::table($this->tableName);
        $table->insert([
            ['study_id' => 1, 'submission_id' => 10, 'persistent_uri' => ''],
            ['study_id' => 2, 'submission_id' => 11, 'persistent_uri' => 'https://doi.org/10.5072/DEF'],
        ]);

        $migration = $this->migration();
        try {
            $migration->up();
            $this->fail('The migration succeeded with an unresolved study.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('study_id=1 (submission_id=10)', $e->getMessage());
        }
        $this->assertSame([1 => null, 2 => 'doi:10.5072/DEF'], $table->orderBy('study_id')->pluck('persistent_id', 'study_id')->all());

        (clone $table)->where('study_id', 1)->update(['persistent_id' => 'doi:10.5072/AbC']);
        $migration->up();

        $this->assertSame([1 => 'doi:10.5072/AbC', 2 => 'doi:10.5072/DEF'], $table->orderBy('study_id')->pluck('persistent_id', 'study_id')->all());
    }

    public function testMissingTableIsIgnored(): void
    {
        $this->migration()->up();

        $this->assertFalse(Capsule::schema()->hasTable($this->tableName));
    }

    private function createLegacyTable(): void
    {
        Capsule::schema()->create($this->tableName, function (Blueprint $table) {
            $table->increments('study_id');
            $table->integer('submission_id');
            $table->string('persistent_uri');
            $table->string('edit_uri')->default('');
            $table->string('statement_uri')->default('');
            $table->string('edit_media_uri')->default('');
        });
        $this->createdTable = true;
    }

    private function migration(): PersistentIdColumnMigration
    {
        return new class ($this->tableName) extends PersistentIdColumnMigration {
            private $tableName;

            public function __construct(string $tableName)
            {
                $this->tableName = $tableName;
            }

            protected function studyTable(): string
            {
                return $this->tableName;
            }
        };
    }
}
