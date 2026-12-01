<?php

namespace APP\plugins\generic\dataverse\classes\dispatchers;

use PKP\plugins\Hook;
use APP\core\Application;
use PKP\db\DAORegistry;
use APP\decision\Decision;
use PKP\decision\steps\Form;
use PKP\components\forms\FormComponent;
use Illuminate\Support\Facades\Event;
use APP\plugins\generic\dataverse\api\v1\datasets\DatasetController;
use APP\plugins\generic\dataverse\api\v1\dataverse\DataverseController;
use APP\plugins\generic\dataverse\api\v1\draftDatasetFiles\DraftDatasetFileController;
use PKP\handler\APIHandler;
use APP\plugins\generic\dataverse\classes\components\forms\SelectDataFilesForReviewForm;
use APP\plugins\generic\dataverse\classes\dataverseConfiguration\DataverseConfiguration;
use APP\plugins\generic\dataverse\classes\dispatchers\DataverseDispatcher;
use APP\plugins\generic\dataverse\classes\exception\DataverseException;
use APP\plugins\generic\dataverse\classes\exception\PublishedDatasetException;
use APP\plugins\generic\dataverse\classes\facades\Repo;
use APP\plugins\generic\dataverse\classes\mail\mailables\DatasetDeleteNotification;
use APP\plugins\generic\dataverse\classes\mail\mailables\DataverseTokenExpiration;
use APP\plugins\generic\dataverse\classes\factories\SubmissionDatasetFactory;
use APP\plugins\generic\dataverse\classes\observers\listeners\DatasetDepositOnSubmission;
use APP\plugins\generic\dataverse\classes\observers\listeners\ProcessDataverseDecisionsActions;
use APP\plugins\generic\dataverse\classes\services\DatasetService;
use APP\plugins\generic\dataverse\controllers\grid\DatasetReviewGridHandler;
use APP\plugins\generic\dataverse\dataverseAPI\DataverseClient;

class DataverseEventsDispatcher extends DataverseDispatcher
{
    protected function registerHooks(): void
    {
        Event::subscribe(new DatasetDepositOnSubmission());
        Event::subscribe(new ProcessDataverseDecisionsActions());

        Hook::add('Schema::get::draftDatasetFile', [$this, 'loadDraftDatasetFileSchema']);
        Hook::add('Dispatcher::dispatch', [$this, 'setupDataverseAPIHandlers']);
        Hook::add('Schema::get::submission', [$this, 'modifySubmissionSchema']);
        Hook::add('Form::config::before', [$this, 'addDatasetPublishNoticeInPublishing']);
        Hook::add('Publication::publish', [$this, 'publishDeposit'], Hook::SEQUENCE_CORE);
        Hook::add('TemplateManager::display', [$this, 'editDecisions']);
        Hook::add('Mailer::Mailables', [$this, 'addMailables']);
        Hook::add('LoadComponentHandler', [$this, 'setupDataverseComponentHandlers']);
        Hook::add('Publication::edit', [$this, 'updateDatasetOnPublicationUpdate']);
    }

    public function modifySubmissionSchema(string $hookName, array $params): bool
    {
        $schema = &$params[0];
        $metadataFields = ['datasetLanguage', 'datasetSubject', 'datasetLicense', 'datasetRelationType'];

        foreach ($metadataFields as $field) {
            $schema->properties->{$field} = (object) [
                'type' => 'string',
                'apiSummary' => true,
                'validation' => ['nullable'],
            ];
        }
        $schema->properties->{'selectedDataFilesForReview'} = (object) [
            'type' => 'array',
            'writeDisabledInApi' => true,
            'items' => (object) [
                'type' => 'integer',
            ]
        ];

        try {
            $dataverseClient = new DataverseClient();
            $fieldNames = $dataverseClient->getDataverseCollectionActions()->getRequiredMetadataFieldNames();
            foreach ($fieldNames as $fieldName) {
                $schema->properties->{'dataset' . ucfirst($fieldName)} = (object) [
                    'type' => 'string',
                    'apiSummary' => true,
                    'validation' => ['nullable'],
                ];
            }
        } catch (DataverseException $e) {
            error_log('Dataverse Error while modifying submission schema: ' . $e->getMessage());
        }

        return false;
    }

    private function addDatasetPublishFieldsToForm(FormComponent $form, $params)
    {
        $form->addField(new \PKP\components\forms\FieldHTML('researchDataNotice', [
            'label' => __('plugins.generic.dataverse.researchData'),
            'description' => __("plugins.generic.dataverse.researchData.publishNotice", $this->escapeHtmlParams($params)),
            'groupId' => 'default'
        ]))
            ->addField(new \PKP\components\forms\FieldRadioInput('researchDataRadioInputs', [
                'label' => __('plugins.generic.dataverse.researchData.wouldLikeToPublish'),
                'name' => 'shouldPublishResearchData',
                'options' => [
                    ['value' => 1, 'label' => __('common.yes')],
                    ['value' => 0, 'label' => __('common.no')]
                ],
                'isRequired' => true,
                'groupId' => 'default'
            ]));
    }

    private function escapeHtmlParams(array $params): array
    {
        return array_map(fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES), $params);
    }

    private function getCannotPublishNotice(string $error): string
    {
        $warningIconHtml = '<span class="fa fa-exclamation-triangle pkpIcon--inline"></span>';
        $noticeMsg = __('plugins.generic.dataverse.notice.cannotPublish', $this->escapeHtmlParams(['error' => $error]));

        return '<div class="pkpNotification pkpNotification--warning">' . $warningIconHtml . $noticeMsg . '</div>';
    }

    private function getDatasetDeleteNoticeForm($persistentUri)
    {
        $datasetDeleteNoticeForm = new FormComponent('datasetDelete', '', FormComponent::ACTION_EMIT, []);
        $datasetDeleteNoticeForm->addField(new \PKP\components\forms\FieldHTML('researchDataNotice', [
            'label' => __('plugins.generic.dataverse.researchData'),
            'description' => __("plugins.generic.dataverse.researchData.deleteNotice", $this->escapeHtmlParams(['persistentUri' => $persistentUri])),
            'groupId' => 'default'
        ]))
            ->addField(new \PKP\components\forms\FieldRadioInput('researchDataRadioInputs', [
                'label' => __('plugins.generic.dataverse.researchData.wouldLikeToDelete'),
                'name' => 'shouldDeleteResearchData',
                'options' => [
                    ['value' => 1, 'label' => __('common.yes')],
                    ['value' => 0, 'label' => __('common.no')]
                ],
                'isRequired' => true,
                'groupId' => 'default'
            ]));

        return $datasetDeleteNoticeForm;
    }

    public function addDatasetPublishNoticeInPublishing(string $hookName, FormComponent $form): void
    {
        if ($form->id !== 'publish' || !empty($form->errors)) {
            return;
        }

        $publication = $form->publication;
        if ($publication->getData('version') > 1) {
            return;
        }

        $contextId = $form->submissionContext->getId();
        $configuration = DAORegistry::getDAO('DataverseConfigurationDAO')->get($contextId);
        if ($configuration->getDatasetPublish() === DataverseConfiguration::DATASET_PUBLISH_SUBMISSION_ACCEPTED) {
            return;
        }

        $submissionId = $publication->getData('submissionId');
        $study = Repo::dataverseStudy()->getBySubmissionId($submissionId);
        if (empty($study)) {
            return;
        }

        try {
            $dataverseClient = new DataverseClient();
            $dataset = $dataverseClient->getDatasetActions()->get($study->getPersistentId());

            if ($dataset->isPublished()) {
                return;
            }

            $rootDataverseCollection = $dataverseClient->getDataverseCollectionActions()->getRoot();
            $params = [
                'persistentUri' => $study->getPersistentUri(),
                'serverName' => $rootDataverseCollection->getName(),
                'serverUrl' => $configuration->getDataverseServerUrl(),
            ];

            $this->addDatasetPublishFieldsToForm($form, $params);
        } catch (DataverseException $e) {
            $form->addField(new \PKP\components\forms\FieldHTML('researchDataNotice', [
                'description' => $this->getCannotPublishNotice($e->getMessage()),
                'groupId' => 'default',
            ]));
        }
    }

    public function publishDeposit(string $hookName, array $params): void
    {
        $publication = $params[0];
        $submission = $params[2];
        $request = Application::get()->getRequest();

        if ($publication->getData('version') > 1) {
            return;
        }

        $configuration = DAORegistry::getDAO('DataverseConfigurationDAO')->get($submission->getData('contextId'));
        if ($configuration->getDatasetPublish() === DataverseConfiguration::DATASET_PUBLISH_SUBMISSION_ACCEPTED) {
            return;
        }

        $study = Repo::dataverseStudy()->getBySubmissionId($submission->getId());
        if (is_null($study)) {
            return;
        }

        $shouldPublish = $request->getUserVar('shouldPublishResearchData');
        if (!is_null($shouldPublish) && $shouldPublish == 0) {
            return;
        }

        $datasetService = new DatasetService();
        $datasetService->publish($submission, $study);
    }

    public function addMailables(string $hookName, array $params): bool
    {
        $mailables = $params[0];
        $mailables->push(DatasetDeleteNotification::class, DataverseTokenExpiration::class);

        return Hook::CONTINUE;
    }

    public function editDecisions(string $hookName, array $params): void
    {
        $templateMgr = $params[0];
        $template = $params[1];

        if ($template != 'decision/record.tpl') {
            return;
        }

        $submission = $templateMgr->getTemplateVars('submission');
        $study = Repo::dataverseStudy()->getBySubmissionId($submission->getId());
        if (empty($study)) {
            return;
        }

        $decision = $templateMgr->getState('decision');
        if ($decision == Decision::EXTERNAL_REVIEW) {
            $this->editSendForReviewDecision($templateMgr, $study);
            return;
        }

        if ($decision == Decision::ACCEPT) {
            $this->editAcceptDecision($templateMgr, $study, $submission->getData('contextId'));
            return;
        }

        if ($decision == Decision::DECLINE || $decision == Decision::INITIAL_DECLINE) {
            $this->editDeclineDecision($templateMgr, $study);
        }
    }

    private function editSendForReviewDecision($templateMgr, $study)
    {
        try {
            $dataverseClient = new DataverseClient();
            $dataset = $dataverseClient->getDatasetActions()->get($study->getPersistentId());
            $datasetFiles = $dataverseClient->getDatasetFileActions()->getByDatasetId($study->getPersistentId());

            if ($dataset->isPublished()) {
                return;
            }
        } catch (DataverseException $e) {
            $this->addUnavailableResearchDataStep($templateMgr, $e);
            return;
        }

        $decisionSteps = $templateMgr->getState('steps');
        $selectDataFilesForm = new SelectDataFilesForReviewForm($datasetFiles);
        $decisionStepForm = new Form(
            'selectDataFiles',
            __('plugins.generic.dataverse.decision.selectDataFiles.name'),
            __('plugins.generic.dataverse.decision.selectDataFiles.description'),
            $selectDataFilesForm
        );
        $decisionSteps[] = $decisionStepForm->getState();

        $templateMgr->setState(['steps' => $decisionSteps]);
    }

    private function editAcceptDecision($templateMgr, $study, $contextId)
    {
        $configuration = DAORegistry::getDAO('DataverseConfigurationDAO')->get($contextId);
        if ($configuration->getDatasetPublish() != DataverseConfiguration::DATASET_PUBLISH_SUBMISSION_ACCEPTED) {
            return;
        }

        try {
            $dataverseClient = new DataverseClient();
            $dataset = $dataverseClient->getDatasetActions()->get($study->getPersistentId());

            if ($dataset->isPublished()) {
                return;
            }

            $rootDataverseCollection = $dataverseClient->getDataverseCollectionActions()->getRoot();
        } catch (DataverseException $e) {
            $this->addUnavailableResearchDataStep($templateMgr, $e);
            return;
        }

        $params = [
            'persistentUri' => $study->getPersistentUri(),
            'serverName' => $rootDataverseCollection->getName(),
            'serverUrl' => $configuration->getDataverseServerUrl(),
        ];

        $decisionSteps = $templateMgr->getState('steps');
        $datasetPublishForm = new FormComponent('datasetPublish', '', FormComponent::ACTION_EMIT, []);
        $this->addDatasetPublishFieldsToForm($datasetPublishForm, $params);
        $decisionStepForm = new Form(
            'researchDataPublishNotice',
            __('plugins.generic.dataverse.researchData'),
            '',
            $datasetPublishForm
        );
        $decisionSteps[] = $decisionStepForm->getState();

        $templateMgr->setState(['steps' => $decisionSteps]);
    }

    private function editDeclineDecision($templateMgr, $study)
    {
        try {
            $dataverseClient = new DataverseClient();
            $dataset = $dataverseClient->getDatasetActions()->get($study->getPersistentId());

            if ($dataset->isPublished()) {
                return;
            }
        } catch (DataverseException $e) {
            $this->addUnavailableResearchDataStep($templateMgr, $e);
            return;
        }

        $datasetDeleteForm = $this->getDatasetDeleteNoticeForm($study->getPersistentUri());
        $newDecisionStepForm = new Form(
            'researchDataDeleteNotice',
            __('plugins.generic.dataverse.researchData'),
            '',
            $datasetDeleteForm
        );

        $decisionSteps = $templateMgr->getState('steps');
        $decisionSteps[] = $newDecisionStepForm->getState();
        $templateMgr->setState(['steps' => $decisionSteps]);
    }

    private function addUnavailableResearchDataStep($templateMgr, DataverseException $e): void
    {
        error_log('Dataverse Error while editing a decision: ' . $e->getMessage());

        $noticeForm = new FormComponent('researchDataUnavailable', '', FormComponent::ACTION_EMIT, []);
        $noticeForm->addField(new \PKP\components\forms\FieldHTML('researchDataUnavailableNotice', [
            'label' => __('plugins.generic.dataverse.researchData'),
            'description' => __(
                'plugins.generic.dataverse.decision.researchDataUnavailable',
                $this->escapeHtmlParams(['error' => $e->getUserMessage()])
            ),
            'groupId' => 'default'
        ]));

        $decisionSteps = $templateMgr->getState('steps');
        $decisionSteps[] = (new Form(
            'researchDataUnavailable',
            __('plugins.generic.dataverse.researchData'),
            '',
            $noticeForm
        ))->getState();
        $templateMgr->setState(['steps' => $decisionSteps]);
    }

    public function updateDatasetOnPublicationUpdate(string $hookName, array $params): bool
    {
        $publication = &$params[0];
        $editParams = $params[2];
        $submission = Repo::submission()->get($publication->getData('submissionId'));

        $study = Repo::dataverseStudy()->getBySubmissionId($submission->getId());
        if (!$study || !isset($editParams['title'])) {
            return false;
        }

        try {
            $dataverseClient = new DataverseClient();
            $dataset = $dataverseClient->getDatasetActions()->get($study->getPersistentId());

            if ($dataset->isPublished()) {
                return false;
            }
        } catch (DataverseException $e) {
            error_log('Dataverse Error while updating related publication citation: ' . $e->getMessage());
            return false;
        }

        $relationType = $dataset->getRelatedPublication()?->getRelationType();
        $datasetFactory = new SubmissionDatasetFactory($submission);
        $relatedPublication = $datasetFactory->getDatasetRelatedPublication($publication);
        if ($relationType) {
            $relatedPublication->setData('RelationType', $relationType);
        }

        $datasetService = new DatasetService();
        try {
            $datasetService->update([
                'persistentId' => $study->getPersistentId(),
                'relatedPublication' => $relatedPublication
            ]);
        } catch (PublishedDatasetException $e) {
            return false;
        }

        return false;
    }

    public function setupDataverseAPIHandlers(string $hookname, array $params): void
    {
        $request = $params[0];
        $router = $request->getRouter();

        if (!($router instanceof \PKP\core\APIRouter)) {
            return;
        }

        $controllers = [
            'api/v1/draftDatasetFiles' => DraftDatasetFileController::class,
            'api/v1/datasets' => DatasetController::class,
            'api/v1/dataverse' => DataverseController::class,
        ];

        foreach ($controllers as $path => $controllerClass) {
            if (!str_contains($request->getRequestPath(), $path)) {
                continue;
            }

            $handler = new APIHandler(new $controllerClass());
            $router->setHandler($handler);
            $handler->runRoutes();
            exit;
        }
    }

    public function loadDraftDatasetFileSchema($hookname, $params): bool
    {
        $schema = &$params[0];
        $draftDatasetFileSchemaFile = BASE_SYS_DIR . '/plugins/generic/dataverse/schemas/draftDatasetFile.json';

        if (file_exists($draftDatasetFileSchemaFile)) {
            $schema = json_decode(file_get_contents($draftDatasetFileSchemaFile));
            if (!$schema) {
                fatalError('Schema failed to decode. This usually means it is invalid JSON. Requested: ' . $draftDatasetFileSchemaFile . '. Last JSON error: ' . json_last_error());
            }
        }

        return false;
    }

    public function setupDataverseComponentHandlers($hookName, $params): bool
    {
        $component = &$params[0];
        $componentInstance = &$params[2];

        if ($component == 'plugins.generic.dataverse.controllers.grid.DatasetReviewGridHandler') {
            $componentInstance = new DatasetReviewGridHandler();
            return true;
        }
        return false;
    }
}
