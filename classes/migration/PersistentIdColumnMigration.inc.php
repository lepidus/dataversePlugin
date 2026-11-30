<?php

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

class PersistentIdColumnMigration extends Migration
{
    private const PERSISTENT_URI_PATTERNS = [
        '#^https?://(?:dx\.)?doi\.org/(.+)$#i' => 'doi:',
        '#^https?://hdl\.handle\.net/(.+)$#i' => 'hdl:',
    ];

    public function up(): void
    {
        $schema = Capsule::schema();
        if (!$schema->hasTable('dataverse_studies') || $schema->hasColumn('dataverse_studies', 'persistent_id')) {
            return;
        }

        $schema->table('dataverse_studies', function (Blueprint $table) {
            $table->string('persistent_id', 255)->nullable();
        });

        $this->fillPersistentIdsFromPersistentUris();
    }

    public static function getPersistentIdFromUri(string $persistentUri): ?string
    {
        foreach (self::PERSISTENT_URI_PATTERNS as $pattern => $protocol) {
            if (preg_match($pattern, trim($persistentUri), $matches)) {
                return $protocol . $matches[1];
            }
        }
        return null;
    }

    private function fillPersistentIdsFromPersistentUris(): void
    {
        $unrecognizedPersistentUris = [];
        $studies = Capsule::table('dataverse_studies')
            ->select(['study_id', 'persistent_uri'])
            ->orderBy('study_id')
            ->get();

        foreach ($studies as $study) {
            $persistentId = self::getPersistentIdFromUri((string) $study->persistent_uri);
            if ($persistentId === null) {
                $unrecognizedPersistentUris[] = $study->persistent_uri;
                continue;
            }
            Capsule::table('dataverse_studies')
                ->where('study_id', $study->study_id)
                ->update(['persistent_id' => $persistentId]);
        }

        if (!empty($unrecognizedPersistentUris)) {
            error_log(
                'Dataverse: the persistent ID of these datasets could not be read from their persistent URI, so '
                . 'dataverse_studies.persistent_id was left empty: ' . implode(', ', $unrecognizedPersistentUris)
            );
        }
    }
}
