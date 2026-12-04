<?php

namespace APP\plugins\generic\dataverse;

use APP\core\Application;
use APP\plugins\generic\dataverse\classes\dataverseConfiguration\DataverseConfiguration;
use APP\plugins\generic\dataverse\classes\dataverseConfiguration\DefaultAdditionalInstructions;
use APP\plugins\generic\dataverse\classes\exception\DataverseException;
use APP\plugins\generic\dataverse\dataverseAPI\actions\DataverseCollectionActions;
use APP\template\TemplateManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use PKP\core\PKPAppKey;
use PKP\db\DAORegistry;
use PKP\form\Form;
use PKP\form\validation\FormValidator;
use PKP\form\validation\FormValidatorCSRF;
use PKP\form\validation\FormValidatorCustom;
use PKP\form\validation\FormValidatorPost;
use PKP\form\validation\FormValidatorUrl;
use PKP\plugins\Plugin;

class DataverseSettingsForm extends Form
{
    private $plugin;
    private $contextId;
    private const CONFIG_VARS = [
        'dataverseUrl' => 'string',
        'apiToken' => 'string',
        'termsOfUse' => 'object',
        'additionalInstructions' => 'object',
        'datasetPublish' => 'int'
    ];

    public function __construct(Plugin $plugin, int $contextId)
    {
        $template = PKPAppKey::hasKey() ? 'dataverseConfigurationForm.tpl' : 'missingAppKey.tpl';
        parent::__construct($plugin->getTemplateResource($template));

        $this->plugin = $plugin;
        $this->contextId = $contextId;

        $this->addCheck(new FormValidatorUrl(
            $this,
            'dataverseUrl',
            FormValidator::FORM_VALIDATOR_REQUIRED_VALUE,
            'plugins.generic.dataverse.settings.dataverseUrlRequired'
        ));
        $this->addCheck(new FormValidatorCustom(
            $this,
            'dataverseUrl',
            FormValidator::FORM_VALIDATOR_REQUIRED_VALUE,
            'plugins.generic.dataverse.settings.dataverseUrlFormat',
            fn (string $dataverseUrl): bool => $this->isCollectionUrl($dataverseUrl)
        ));
        $this->addCheck(new FormValidator(
            $this,
            'apiToken',
            FormValidator::FORM_VALIDATOR_REQUIRED_VALUE,
            'plugins.generic.dataverse.settings.tokenRequired'
        ));
        $this->addCheck(new FormValidatorCustom(
            $this,
            'apiToken',
            FormValidator::FORM_VALIDATOR_REQUIRED_VALUE,
            'plugins.generic.dataverse.settings.dataverseUrlNotValid',
            [$this, 'validateConfiguration']
        ));
        $this->addCheck(new FormValidator(
            $this,
            'termsOfUse',
            FormValidator::FORM_VALIDATOR_REQUIRED_VALUE,
            'plugins.generic.dataverse.settings.termsOfUseRequired'
        ));
        $this->addCheck(new FormValidatorPost($this));
        $this->addCheck(new FormValidatorCSRF($this));

        if (Application::get()->getName() == 'ojs2') {
            $this->addCheck(new FormValidator(
                $this,
                'datasetPublish',
                FormValidator::FORM_VALIDATOR_REQUIRED_VALUE,
                'plugins.generic.dataverse.settings.datasetPublishRequired'
            ));
        }
    }

    public function initData(): void
    {
        $configuration = $this->getStoredConfiguration();
        $data = $configuration->getAllData();
        unset($data['apiToken']);
        foreach ($data as $name => $value) {
            $this->setData($name, $value);
        }

        $this->setData('additionalInstructions', $configuration->getAdditionalInstructions());
    }

    public function readInputData(): void
    {
        $this->readUserVars(array_keys(self::CONFIG_VARS));
        $this->setData('dataverseUrl', $this->normalizeURI($this->getData('dataverseUrl')));

        if (empty($this->getData('apiToken'))) {
            $this->setData('apiToken', $this->getStoredApiTokenForSameServer());
        }
    }

    private function getStoredApiTokenForSameServer(): string
    {
        $storedConfiguration = $this->getStoredConfiguration();
        if (empty($storedConfiguration->getData('dataverseUrl')) || empty($storedConfiguration->getData('apiToken'))) {
            return '';
        }

        $submittedConfiguration = new DataverseConfiguration();
        $submittedConfiguration->setDataverseUrl((string) $this->getData('dataverseUrl'));
        if (
            !$this->hasHttpsServer($submittedConfiguration)
            || $submittedConfiguration->getDataverseServerUrl() !== $storedConfiguration->getDataverseServerUrl()
        ) {
            return '';
        }

        return $storedConfiguration->getAPIToken();
    }

    private function hasHttpsServer(DataverseConfiguration $configuration): bool
    {
        return $this->isCollectionUrl($configuration->getDataverseUrl());
    }

    private function isCollectionUrl(string $dataverseUrl): bool
    {
        return preg_match('/^https:\/\/[^\/]+\//', $dataverseUrl) === 1;
    }

    private function getStoredConfiguration(): DataverseConfiguration
    {
        return DAORegistry::getDAO('DataverseConfigurationDAO')->get($this->contextId);
    }

    private function normalizeURI(string $uri): string
    {
        return preg_replace("/\/+$/", '', $uri);
    }

    public function fetch($request, $template = null, $display = false)
    {
        $configuration = new DataverseConfiguration();
        $templateMgr = TemplateManager::getManager($request);
        $templateMgr->assign('pluginName', $this->plugin->getName());
        $templateMgr->assign('application', Application::get()->getName());
        $templateMgr->assign('datasetPublishOptions', $configuration->getDatasetPublishOptions());
        $hasStoredApiToken = !empty($this->getStoredConfiguration()->getData('apiToken'));
        $templateMgr->assign('hasStoredApiToken', $hasStoredApiToken);
        if ($hasStoredApiToken) {
            $this->cssValidation['apiToken'] = [];
        }
        return parent::fetch($request);
    }

    public function execute(...$functionArgs)
    {
        $this->setDefaultAdditionalInstructions();
        $this->encryptApiToken();
        foreach (self::CONFIG_VARS as $configVar => $type) {
            $this->plugin->updateSetting($this->contextId, $configVar, $this->getData($configVar), $type);
        }
        $this->flushCache();
        parent::execute(...$functionArgs);
    }

    /**
     * Form::validate() runs every check, so validateConfiguration() would contact the
     * submitted server even when the POST or CSRF check fails. Reject those requests first.
     */
    public function validate($callHooks = true)
    {
        foreach ([new FormValidatorPost($this), new FormValidatorCSRF($this)] as $requestCheck) {
            if (!$requestCheck->isValid()) {
                $this->addError($requestCheck->getField(), $requestCheck->getMessage());
                $this->addErrorField($requestCheck->getField());
                return false;
            }
        }

        return parent::validate($callHooks);
    }

    public function validateConfiguration(): bool
    {
        if (!$this->isCollectionUrl((string) $this->getData('dataverseUrl'))) {
            return true;
        }

        $configuration = new DataverseConfiguration();
        $configuration->setDataverseUrl($this->getData('dataverseUrl'));
        $configuration->setApiToken($this->getData('apiToken'));

        $dataverseCollectionActions = new DataverseCollectionActions($configuration);

        try {
            $dataverseCollectionActions->get();
        } catch (DataverseException $e) {
            $message = __('plugins.generic.dataverse.settings.dataverseUrlNotValid', ['msg' => $e->getMessage()]);
            error_log("Dataverse Error - {$message}");
            $this->addError('apiToken', $message);

            return false;
        }

        return true;
    }

    private function setDefaultAdditionalInstructions(): void
    {
        $defaultAdditionalInstructions = new DefaultAdditionalInstructions();
        $defaultInstructions = $defaultAdditionalInstructions->getDefaultInstructions();

        $additionalInstructions = $this->getData('additionalInstructions');
        foreach ($defaultInstructions as $locale => $instructions) {
            if (empty($additionalInstructions[$locale])) {
                $additionalInstructions[$locale] = $instructions;
            }
        }

        $this->setData('additionalInstructions', $additionalInstructions);
    }

    private function encryptApiToken(): void
    {
        $this->setData('apiToken', Crypt::encryptString($this->getData('apiToken')));
    }

    private function flushCache(): void
    {
        $cacheIds = [
            'dataverse_collection',
            'root_dataverse_collection',
            'dataverse_licenses',
            'dataverse_required_metadata',
            'dataverse_required_metadata_field_names',
            DataverseCollectionActions::UNREACHABLE_CACHE_ID,
        ];

        foreach ($cacheIds as $cacheId) {
            Cache::forget(DataverseCollectionActions::getCacheKey($cacheId, $this->contextId));
        }
    }
}
