<?php

namespace APP\plugins\generic\dataverse\classes\mail\mailables;

use PKP\context\Context;
use PKP\mail\Mailable;
use PKP\mail\traits\Configurable;
use PKP\mail\traits\Recipient;
use PKP\security\Role;

class DataverseTokenExpiration extends Mailable
{
    use Configurable;
    use Recipient;

    protected static ?string $name = 'emails.dataverseTokenExpiration.name';
    protected static ?string $description = 'emails.dataverseTokenExpiration.description';
    protected static ?string $emailTemplateKey = 'DATAVERSE_TOKEN_EXPIRATION';
    protected static array $groupIds = [self::GROUP_OTHER];
    protected static array $fromRoleIds = [self::FROM_SYSTEM];
    protected static array $toRoleIds = [Role::ROLE_ID_SITE_ADMIN, Role::ROLE_ID_MANAGER];

    private const DATAVERSE_NAME = 'dataverseName';
    private const KEY_EXPIRATION_DATE = 'keyExpirationDate';

    public function __construct(Context $context, string $dataverseName, string $keyExpirationDate)
    {
        parent::__construct([$context]);
        $this->addData([
            self::DATAVERSE_NAME => htmlspecialchars($dataverseName, ENT_QUOTES),
            self::KEY_EXPIRATION_DATE => htmlspecialchars($keyExpirationDate, ENT_QUOTES),
        ]);
    }

    public static function getDataDescriptions(): array
    {
        return array_merge(parent::getDataDescriptions(), [
            self::DATAVERSE_NAME => __('plugins.generic.dataverse.emailVariable.dataverseName'),
            self::KEY_EXPIRATION_DATE => __('plugins.generic.dataverse.emailVariable.keyExpirationDate'),
        ]);
    }
}
