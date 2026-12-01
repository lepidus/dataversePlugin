<?php

use APP\plugins\generic\dataverse\classes\dataverseStudy\DataverseStudy;
use APP\plugins\generic\dataverse\classes\dispatchers\DataverseEventsDispatcher;
use APP\plugins\generic\dataverse\classes\exception\DataverseException;
use APP\plugins\generic\dataverse\dataverseAPI\DataverseClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PKP\facades\Locale;
use PKP\tests\PKPTestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class DecisionStepsTest extends PKPTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ini_set('error_log', '/dev/null');
        Locale::registerPath(dirname(__DIR__, 2) . '/locale');
    }

    public static function decisionSteps(): array
    {
        return [
            'send to review' => ['editSendForReviewDecision'],
            'decline' => ['editDeclineDecision'],
        ];
    }

    #[DataProvider('decisionSteps')]
    public function testDecisionSaysWhyTheResearchDataStepIsMissingWhenDataverseIsUnreachable(string $method): void
    {
        $datasetActions = Mockery::mock();
        $datasetActions->shouldReceive('get')->andThrow(DataverseException::unreachable());
        $client = Mockery::mock('overload:' . DataverseClient::class);
        $client->shouldReceive('getDatasetActions')->andReturn($datasetActions);
        $templateMgr = new class () {
            public array $state = ['steps' => [['id' => 'notifyAuthors']]];

            public function getState(string $key)
            {
                return $this->state[$key] ?? null;
            }

            public function setState(array $state): void
            {
                $this->state = array_merge($this->state, $state);
            }
        };
        $study = new DataverseStudy();
        $study->setPersistentId('doi:10.5072/FK2/TEST');
        $dispatcher = (new ReflectionClass(DataverseEventsDispatcher::class))->newInstanceWithoutConstructor();

        (new ReflectionMethod($dispatcher, $method))->invoke($dispatcher, $templateMgr, $study);

        $steps = $templateMgr->state['steps'];
        $this->assertSame(['notifyAuthors', 'researchDataUnavailable'], array_column($steps, 'id'));
        $this->assertStringContainsString(
            __('plugins.generic.dataverse.error.unavailable'),
            json_encode($steps[1], JSON_UNESCAPED_UNICODE)
        );
    }
}
