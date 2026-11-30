<?php

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use PKP\install\DowngradeNotSupportedException;

import('lib.pkp.classes.install.DowngradeNotSupportedException');

class PersistentIdColumnMigration extends Migration
{
    protected function studyTable(): string
    {
        return 'dataverse_studies';
    }

    public function up(): void
    {
        $tableName = $this->studyTable();
        $connection = Capsule::connection();
        $schema = $connection->getSchemaBuilder();
        if (!$schema->hasTable($tableName)) {
            return;
        }

        if (!$schema->hasColumn($tableName, 'persistent_id')) {
            $schema->table($tableName, function (Blueprint $table) {
                $table->string('persistent_id', 255)->nullable();
            });
        }

        $unresolvedStudies = [];
        $pendingStudies = $connection->table($tableName)->whereNull('persistent_id');
        (clone $pendingStudies)->chunkById(500, function ($studies) use ($pendingStudies, &$unresolvedStudies) {
            foreach ($studies as $study) {
                $persistentId = self::getPersistentIdFromUri((string) $study->persistent_uri)
                    ?? self::getPersistentIdFromUri((string) $study->edit_uri)
                    ?? self::getPersistentIdFromUri((string) $study->statement_uri)
                    ?? self::getPersistentIdFromUri((string) $study->edit_media_uri);

                if ($persistentId === null) {
                    $unresolvedStudies[] = sprintf('study_id=%d (submission_id=%d)', $study->study_id, $study->submission_id);
                    continue;
                }

                (clone $pendingStudies)->where('study_id', $study->study_id)->update(['persistent_id' => $persistentId]);
            }
        }, 'study_id');

        if ($unresolvedStudies !== []) {
            throw new RuntimeException(
                'Dataverse could not recover the persistent ID for ' . implode(', ', $unresolvedStudies)
                . '. Fill dataverse_studies.persistent_id with the corresponding dataset IDs and retry the upgrade.'
            );
        }
    }

    public function down(): void
    {
        throw new DowngradeNotSupportedException();
    }

    public static function getPersistentIdFromUri(string $persistentUri): ?string
    {
        $persistentUri = trim($persistentUri);
        $id = self::parsePersistentId($persistentUri);
        if ($id !== null) {
            return $id;
        }

        $url = parse_url($persistentUri);
        if (empty($url['host']) || !in_array(strtolower($url['scheme'] ?? ''), ['http', 'https'], true)) {
            return null;
        }

        $path = rawurldecode($url['path'] ?? '');
        switch (strtolower($url['host'])) {
            case 'doi.org':
            case 'dx.doi.org':
            case 'www.doi.org':
                return self::parsePersistentId('doi:' . trim($path, '/'));
            case 'hdl.handle.net':
                return self::parsePersistentId('hdl:' . trim($path, '/'));
        }

        // A legacy SWORD receipt can contain the PID even when its public link does not.
        if (preg_match('~/dvn/api/data-deposit/v1\.1/swordv2/(?:edit|edit-media|statement)/study/(.+)$~D', $path, $matches)) {
            return self::parsePersistentId($matches[1]);
        }

        parse_str($url['query'] ?? '', $query);
        return is_string($query['persistentId'] ?? null) ? self::parsePersistentId($query['persistentId']) : null;
    }

    private static function parsePersistentId(string $value): ?string
    {
        if (!preg_match('/^(doi|hdl|perma):([^\x00-\x20\x7f]+)$/iD', $value, $matches)) {
            return null;
        }

        $protocol = strtolower($matches[1]);
        $identifier = $matches[2];
        if ($protocol !== 'perma' && !preg_match('~^[^/]+/.+$~D', $identifier)) {
            return null;
        }

        return $protocol . ':' . $identifier;
    }
}
