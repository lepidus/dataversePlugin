<?php

namespace APP\plugins\generic\dataverse\classes\services;

use APP\submission\Submission;
use APP\core\Application;
use APP\log\event\SubmissionEventLogEntry;
use PKP\core\Core;
use PKP\security\Validation;
use PKP\notification\Notification;
use APP\notification\NotificationManager;
use APP\plugins\generic\dataverse\classes\exception\PublishedDatasetException;
use APP\plugins\generic\dataverse\classes\facades\Repo;
use APP\plugins\generic\dataverse\dataverseAPI\DataverseClient;

abstract class DataverseService
{
    public const STATUS_SUCCESS = 'success';
    public const STATUS_NOT_FOUND = 'notFound';
    public const STATUS_ERROR = 'error';
    public const STATUS_UNAVAILABLE = 'unavailable';

    protected function getDataverseClient(): DataverseClient
    {
        return new DataverseClient();
    }

    protected function assertDatasetIsNotPublished(DataverseClient $dataverseClient, string $persistentId): void
    {
        if ($dataverseClient->getDatasetActions()->get($persistentId)->isPublished()) {
            throw new PublishedDatasetException();
        }
    }

    protected function registerEventLog(
        Submission $submission,
        string $message,
        array $params = [],
        int $type = null
    ): void {
        $user = Application::get()->getRequest()->getUser();

        $eventLog = Repo::eventLog()->newDataObject([
            'assocType' => Application::ASSOC_TYPE_SUBMISSION,
            'assocId' => $submission->getId(),
            'userId' => Validation::loggedInAs() ?? $user->getId(),
            'eventType' => $type ?? SubmissionEventLogEntry::SUBMISSION_LOG_METADATA_UPDATE,
            'message' => __($message, $params),
            'isTranslated' => true,
            'dateLogged' => Core::getCurrentDate(),
        ]);
        Repo::eventLog()->add($eventLog);
    }

    protected function registerAndNotifyError(Submission $submission, string $message, array $params): void
    {
        $request = Application::get()->getRequest();
        $userId = $request->getUser()->getId();

        $notificationMgr = new NotificationManager();
        $notificationMgr->createTrivialNotification(
            $userId,
            Notification::NOTIFICATION_TYPE_ERROR,
            ['contents' => __($message, $params)]
        );

        $this->registerEventLog($submission, $message, $params);
        error_log('Dataverse API error: ' . $params['error']);
    }
}
