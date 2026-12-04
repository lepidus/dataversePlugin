<?php

namespace APP\plugins\generic\dataverse\classes\dispatchers;

use PKP\plugins\Hook;
use APP\core\Application;
use APP\template\TemplateManager;
use APP\pages\submission\SubmissionHandler;
use APP\plugins\generic\dataverse\classes\dispatchers\DataverseDispatcher;
use APP\plugins\generic\dataverse\classes\services\DataStatementService;
use APP\plugins\generic\dataverse\classes\components\forms\DataStatementForm;
use APP\plugins\generic\dataverse\classes\facades\Repo;

class DataStatementDispatcher extends DataverseDispatcher
{
    public function registerHooks(): void
    {
        Hook::add('TemplateManager::setupBackendPage', [$this, 'addDataStatementResourcesToBackend']);
        Hook::add('TemplateManager::display', [$this, 'addDataStatementResources']);
        Hook::add('TemplateManager::display', [$this, 'addToDetailsStep']);
        Hook::add('Schema::get::publication', [$this, 'addDataStatementToPublicationSchema']);
        Hook::add('Publication::edit', [$this, 'dataStatementEditingCheck']);
        Hook::add('Publication::validate', [$this, 'validateDataStatement']);
        Hook::add('Template::SubmissionWizard::Section::Review', [$this, 'addToReviewStep']);
        Hook::add('Submission::validateSubmit', [$this, 'validateSubmissionFields']);
        Hook::add('Templates::Preprint::Details', [$this, 'viewDataStatement']);
        Hook::add('Templates::Article::Details', [$this, 'viewDataStatement']);
    }

    public function addDataStatementResourcesToBackend(string $hookName): void
    {
        $request = Application::get()->getRequest();
        $backendPagesToInsert = ['submission', 'dashboard', 'reviewer'];

        if (!in_array($request->getRequestedPage(), $backendPagesToInsert)) {
            return;
        }

        $templateMgr = TemplateManager::getManager($request);
        $templateMgr->setConstants((new DataStatementService())->getConstantsForTemplates());
    }

    public function addDataStatementResources(string $hookName, array $params): bool
    {
        $templateMgr = $params[0];
        $template = $params[1];

        if ($template == 'frontend/pages/preprint.tpl' or $template == 'frontend/pages/article.tpl') {
            $templateMgr->addStyleSheet(
                'dataStatementList',
                $this->plugin->getPluginFullPath() . '/styles/dataStatementList.css',
                ['contexts' => ['frontend']]
            );
        }

        return false;
    }

    public function addToDetailsStep(string $hookName, array $params)
    {
        $request = Application::get()->getRequest();
        $context = $request->getContext();
        $templateMgr = $params[0];

        if ($request->getRequestedPage() !== 'submission' || $request->getRequestedOp() === 'saved') {
            return false;
        }

        $submission = $request
            ->getRouter()
            ->getHandler()
            ->getAuthorizedContextObject(Application::ASSOC_TYPE_SUBMISSION);

        if (!$submission || !$submission->getData('submissionProgress')) {
            return false;
        }

        $this->addPluginAssets($templateMgr);

        $publication = $submission->getLatestPublication();
        $publicationEndpoint = 'submissions/' . $submission->getId() . '/publications/' . $publication->getId();
        $saveFormUrl = $request->getDispatcher()->url($request, Application::ROUTE_API, $context->getPath(), $publicationEndpoint);

        $locales = $this->getSubmissionLocales($context, $submission);
        $dataStatementForm = new DataStatementForm($saveFormUrl, $publication, 'submission', $locales);
        $formConfig = $this->localizeFormConfig($dataStatementForm->getConfig(), $submission->getData('locale'), $locales);

        $steps = $templateMgr->getState('steps');
        $steps = array_map(function ($step) use ($formConfig) {
            if ($step['id'] === 'details') {
                $step['sections'][] = [
                    'id' => 'dataStatement',
                    'name' => __('plugins.generic.dataverse.dataStatement.title'),
                    'description' => __('plugins.generic.dataverse.dataStatement.description'),
                    'type' => SubmissionHandler::SECTION_TYPE_FORM,
                    'form' => $formConfig,
                ];
            }
            return $step;
        }, $steps);

        $templateMgr->setState([
            'dataStatementTypeLabels' => (new DataStatementService())->getDataStatementTypes(),
            'steps' => $steps,
        ]);

        return false;
    }

    public function addDataStatementToPublicationSchema(string $hookName, array $args): bool
    {
        $schema = &$args[0];

        $schema->properties->dataStatementTypes = (object) [
            'type' => 'array',
            'items' => (object) [
                'type' => 'integer',
            ]
        ];

        $schema->properties->dataStatementUrls = (object) [
            'type' => 'array',
            'items' => (object) [
                'type' => 'string',
            ]
        ];

        $schema->properties->dataStatementReason = (object) [
            'type' => 'string',
            'multilingual' => true,
            'validation' => ['nullable']
        ];

        return false;
    }

    public function dataStatementEditingCheck(string $hookName, array $params): bool
    {
        $publication = &$params[0];
        $fields = $params[2];

        if (!isset($fields['dataStatementTypes'])) {
            return false;
        }

        if (!in_array(DataStatementService::DATA_STATEMENT_TYPE_REPO_AVAILABLE, $fields['dataStatementTypes'])) {
            $publication->unsetData('dataStatementUrls');
        }

        if (!in_array(DataStatementService::DATA_STATEMENT_TYPE_PUBLICLY_UNAVAILABLE, $fields['dataStatementTypes'])) {
            $publication->unsetData('dataStatementReason');
        }

        return false;
    }

    public function addToReviewStep(string $hookName, array $params): bool
    {
        $step = $params[0]['step'];
        $templateMgr = $params[1];
        $output = &$params[2];

        $this->assignDataStatementConstants($templateMgr);

        if ($step === 'details') {
            $output .= $templateMgr->fetch($this->plugin->getTemplateResource('review/dataStatement.tpl'));
        }

        return false;
    }

    public function validateDataStatement(string $hookName, array $params): bool
    {
        $errors = &$params[0];
        $publication = $params[1];
        $props = $params[2];

        $dataStatementProps = ['dataStatementTypes', 'dataStatementUrls', 'dataStatementReason'];
        if (!$publication || !array_intersect($dataStatementProps, array_keys($props))) {
            return false;
        }

        $submission = Repo::submission()->get($publication->getData('submissionId'));
        if (!$submission || $submission->getData('submissionProgress')) {
            return false;
        }

        $dataStatementTypes = (array) ($props['dataStatementTypes'] ?? $publication->getData('dataStatementTypes'));

        if (in_array(DataStatementService::DATA_STATEMENT_TYPE_REPO_AVAILABLE, $dataStatementTypes)) {
            $dataStatementUrls = (array) (array_key_exists('dataStatementUrls', $props)
                ? $props['dataStatementUrls']
                : $publication->getData('dataStatementUrls'));

            if (empty($dataStatementUrls)) {
                $errors['dataStatementUrls'] = [__('plugins.generic.dataverse.dataStatement.repoAvailable.urls.required')];
            } elseif (!$this->allAreURLs($dataStatementUrls)) {
                $errors['dataStatementUrls'] = [__('plugins.generic.dataverse.dataStatement.repoAvailable.urls.urlFormat')];
            }
        }

        if (in_array(DataStatementService::DATA_STATEMENT_TYPE_PUBLICLY_UNAVAILABLE, $dataStatementTypes)) {
            $dataStatementReason = array_key_exists('dataStatementReason', $props)
                ? $props['dataStatementReason']
                : $publication->getData('dataStatementReason');

            if (!$this->hasReason($dataStatementReason)) {
                $locale = $publication->getData('locale') ?? $submission->getData('locale');
                $errors['dataStatementReason'] = [
                    $locale => [__('plugins.generic.dataverse.dataStatement.publiclyUnavailable.reason.required')]
                ];
            }
        }

        return false;
    }

    private function hasReason($dataStatementReason): bool
    {
        foreach ((array) $dataStatementReason as $localizedReason) {
            if (is_string($localizedReason) && trim($localizedReason) !== '') {
                return true;
            }
        }

        return false;
    }

    private function allAreURLs(array $inputs): bool
    {
        foreach ($inputs as $input) {
            if (!is_string($input) || !$this->inputIsURL($input)) {
                return false;
            }
        }

        return true;
    }

    private function inputIsURL(string $input): bool
    {
        $urlPattern = '/^(https?:\/\/)?[a-z0-9\-]+(\.[a-z0-9\-]+)+([\/?#].*)?$/i';
        return preg_match($urlPattern, $input) === 1;
    }

    public function validateSubmissionFields($hookName, $params)
    {
        $errors = &$params[0];
        $submission = $params[1];
        $publication = $submission->getCurrentPublication();

        $dataStatementTypes = $publication->getData('dataStatementTypes');
        $dataStatementUrls = $publication->getData('dataStatementUrls');
        $dataStatementReason = $publication->getData('dataStatementReason');

        if (!$dataStatementTypes) {
            $errors['dataStatement'] = [__('plugins.generic.dataverse.dataStatement.required')];
            return false;
        }

        if (in_array(DataStatementService::DATA_STATEMENT_TYPE_REPO_AVAILABLE, $dataStatementTypes)) {
            if (!$dataStatementUrls) {
                $errors['dataStatementUrls'] = [__('plugins.generic.dataverse.dataStatement.repoAvailable.urls.required')];
            } elseif (!$this->allAreURLs($dataStatementUrls)) {
                $errors['dataStatementUrls'] = [__('plugins.generic.dataverse.dataStatement.repoAvailable.urls.urlFormat')];
            }
        }

        if (in_array(DataStatementService::DATA_STATEMENT_TYPE_PUBLICLY_UNAVAILABLE, $dataStatementTypes)
            && !$this->hasReason($dataStatementReason)
        ) {
            $errors['dataStatementReason'] = [__('plugins.generic.dataverse.dataStatement.publiclyUnavailable.reason.required')];
        }

        return false;
    }

    public function viewDataStatement(string $hookName, array $params): bool
    {
        $templateMgr = &$params[1];
        $output = &$params[2];

        $dataStatementService = new DataStatementService();
        $allDataStatementTypes = $dataStatementService->getDataStatementTypes(false);

        $templateMgr->assign('dataStatementConsts', $dataStatementService->getConstantsForTemplates());
        $templateMgr->assign('dataStatementMessages', $allDataStatementTypes);

        $output .= $templateMgr->fetch($this->plugin->getTemplateResource('listDataStatement.tpl'));

        return false;
    }
}
