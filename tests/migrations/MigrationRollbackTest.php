<?php

use APP\plugins\generic\dataverse\classes\migrations\DataverseMigration;
use APP\plugins\generic\dataverse\classes\migrations\DepositMigration;
use APP\plugins\generic\dataverse\classes\migrations\LaravelEncryptionMigration;
use APP\plugins\generic\dataverse\classes\migrations\PersistentIdColumnMigration;
use APP\plugins\generic\dataverse\classes\migrations\UniquePersistentIdMigration;
use PHPUnit\Framework\Attributes\DataProvider;
use PKP\install\DowngradeNotSupportedException;
use PKP\tests\PKPTestCase;

class MigrationRollbackTest extends PKPTestCase
{
    public static function migrations(): array
    {
        return [
            [DataverseMigration::class],
            [DepositMigration::class],
            [LaravelEncryptionMigration::class],
            [PersistentIdColumnMigration::class],
            [UniquePersistentIdMigration::class],
        ];
    }

    #[DataProvider('migrations')]
    public function testFailedUpgradeStopsRevertingWithoutDroppingPluginData(string $migration): void
    {
        $this->expectException(DowngradeNotSupportedException::class);

        (new $migration())->down();
    }
}
