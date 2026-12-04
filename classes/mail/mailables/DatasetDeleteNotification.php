<?php

namespace APP\plugins\generic\dataverse\classes\mail\mailables;

use APP\submission\Submission;
use PKP\context\Context;
use PKP\mail\Mailable;
use PKP\mail\traits\Configurable;
use PKP\mail\traits\Recipient;
use PKP\security\Role;

class DatasetDeleteNotification extends Mailable
{
    use Configurable;
    use Recipient;

    protected static ?string $name = 'emails.datasetDeleteNotification.name';
    protected static ?string $description = 'emails.datasetDeleteNotification.description';
    protected static ?string $emailTemplateKey = 'DATASET_DELETE_NOTIFICATION';
    protected static array $groupIds = [self::GROUP_SUBMISSION];
    protected static array $fromRoleIds = [Role::ROLE_ID_MANAGER];
    protected static array $toRoleIds = [Role::ROLE_ID_AUTHOR];

    private const DATAVERSE_NAME = 'dataverseName';
    private const DATA_STATEMENT_URL = 'dataStatementUrl';

    public function __construct(Context $context, Submission $submission, string $dataverseName, string $dataStatementUrl)
    {
        parent::__construct([$context, $submission]);
        $this->addData([
            self::DATAVERSE_NAME => htmlspecialchars($dataverseName, ENT_QUOTES),
            self::DATA_STATEMENT_URL => htmlspecialchars($dataStatementUrl, ENT_QUOTES),
        ]);
    }

    public static function getDataDescriptions(): array
    {
        return array_merge(parent::getDataDescriptions(), [
            self::DATAVERSE_NAME => __('plugins.generic.dataverse.emailVariable.dataverseName'),
            self::DATA_STATEMENT_URL => __('plugins.generic.dataverse.emailVariable.dataStatementUrl'),
        ]);
    }
}
