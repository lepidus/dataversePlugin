<?php

use APP\core\Application;
use APP\plugins\generic\dataverse\classes\dataverseConfiguration\DataverseConfigurationDAO;
use APP\plugins\generic\dataverse\DataverseSettingsForm;
use APP\plugins\generic\dataverse\tests\helpers\DataverseIntegrationFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Rule\InvocationOrder;
use PKP\tests\DatabaseTestCase;

class DataverseSettingsFormTest extends DatabaseTestCase
{
    use DataverseIntegrationFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFixture();
        $this->registerPlugin('management/settings');
    }

    protected function tearDown(): void
    {
        $this->tearDownFixture();
        parent::tearDown();
        $this->restoreCoreSchemas();
    }

    private function submitForm(array $data, bool $withCsrfToken = true): DataverseSettingsForm
    {
        $request = $this->mockRequest($this->context->getPath() . '/management/settings', $this->user->getId());
        $request->getSession()->regenerateToken();
        $csrfToken = $withCsrfToken ? ['csrfToken' => $request->getSession()->token()] : [];
        $_POST = array_merge(['additionalInstructions' => ['en' => '']], $csrfToken, $data);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $form = new DataverseSettingsForm($this->plugin, $this->context->getId());
        $form->readInputData();
        $form->validate();

        return $form;
    }

    public function testFormStartsWithDefaultAdditionalInstructions(): void
    {
        $form = new DataverseSettingsForm($this->plugin, $this->context->getId());
        $form->initData();

        $instructions = $form->getData('additionalInstructions')['en'];
        $this->assertStringContainsString('1. Submit under "Research Data" any files that have been collected', $instructions);
        $this->assertStringContainsString('2. It is mandatory to include a file named "Readme"/"Leiame"/"Leame"', $instructions);
        $this->assertStringContainsString('3. The files deposited in "Research Data" will form a dataset', $instructions);
    }

    public function testDatasetPublishEventIsRequiredOnlyForJournals(): void
    {
        $credentials = $this->dataverseCredentials();

        $errors = $this->submitForm([
            'dataverseUrl' => $credentials['dataverseUrl'],
            'apiToken' => $credentials['apiToken'],
            'termsOfUse' => ['en' => $credentials['termsOfUse']],
        ])->getErrorsArray();

        if (Application::get()->getName() === 'ojs2') {
            $this->assertEquals(__('plugins.generic.dataverse.settings.datasetPublishRequired'), $errors['datasetPublish']);
        } else {
            $this->assertEmpty($errors);
        }
    }

    public static function invalidCollectionUrls(): array
    {
        return [
            'plain HTTP' => ['http://demo.dataverse.org/dataverse/anotherdemo'],
            'server without a collection' => ['https://demo.dataverse.org/'],
            'not an address' => ['demo.dataverse.org'],
        ];
    }

    #[DataProvider('invalidCollectionUrls')]
    public function testCollectionUrlMustBeAnHttpsAddressWithAPath(string $dataverseUrl): void
    {
        $errors = $this->submitForm([
            'dataverseUrl' => $dataverseUrl,
            'apiToken' => 'token',
            'termsOfUse' => ['en' => 'https://example.com/terms'],
            'datasetPublish' => 2,
        ])->getErrorsArray();

        $this->assertArrayHasKey('dataverseUrl', $errors);
        $this->assertArrayNotHasKey('apiToken', $errors);
    }

    public function testEmptyCollectionUrlReportsOnlyThatItIsRequired(): void
    {
        $form = $this->submitForm([
            'dataverseUrl' => '',
            'apiToken' => 'token',
            'termsOfUse' => ['en' => 'https://example.com/terms'],
            'datasetPublish' => 2,
        ]);

        $this->assertSame(__('plugins.generic.dataverse.settings.dataverseUrlRequired'), $form->getErrorsArray()['dataverseUrl']);
        $this->assertCount(1, array_filter(
            $form->getErrorsArray(),
            fn (string $field) => $field === 'dataverseUrl',
            ARRAY_FILTER_USE_KEY
        ));
    }

    public function testInvalidApiTokenIsRejectedByDataverse(): void
    {
        $credentials = $this->dataverseCredentials();

        $errors = $this->submitForm([
            'dataverseUrl' => $credentials['dataverseUrl'],
            'apiToken' => 'invalidToken',
            'termsOfUse' => ['en' => $credentials['termsOfUse']],
            'datasetPublish' => 2,
        ])->getErrorsArray();

        $this->assertEquals(
            __('plugins.generic.dataverse.settings.dataverseUrlNotValid', [
                'msg' => __('plugins.generic.dataverse.error.exception.invalidToken'),
            ]),
            $errors['apiToken']
        );
    }

    public function testValidConfigurationIsSaved(): void
    {
        $credentials = $this->dataverseCredentials();

        $form = $this->submitForm([
            'dataverseUrl' => $credentials['dataverseUrl'],
            'apiToken' => $credentials['apiToken'],
            'termsOfUse' => ['en' => $credentials['termsOfUse']],
            'datasetPublish' => 2,
        ]);
        $this->assertTrue($form->isValid());
        $form->execute();

        $configuration = (new DataverseConfigurationDAO())->get($this->context->getId());
        $this->assertEquals($credentials['dataverseUrl'], $configuration->getDataverseUrl());
        $this->assertEquals($credentials['apiToken'], $configuration->getAPIToken());
        $this->assertEquals($credentials['termsOfUse'], $configuration->getLocalizedData('termsOfUse', 'en'));
        $this->assertStringContainsString('1. Submit under "Research Data"', $configuration->getAdditionalInstructions()['en']);

        $storedToken = DB::table('plugin_settings')
            ->where('plugin_name', 'dataverseplugin')
            ->where('context_id', $this->context->getId())
            ->where('setting_name', 'apiToken')
            ->value('setting_value');
        $this->assertNotEquals($credentials['apiToken'], $storedToken);
    }

    private function validCredentialsData(): array
    {
        $credentials = $this->dataverseCredentials();

        return [
            'dataverseUrl' => $credentials['dataverseUrl'],
            'apiToken' => $credentials['apiToken'],
            'termsOfUse' => ['en' => $credentials['termsOfUse']],
            'datasetPublish' => 2,
        ];
    }

    private function storedApiToken(): string
    {
        return (new DataverseConfigurationDAO())->get($this->context->getId())->getAPIToken();
    }

    public function testSubmissionWithoutCsrfTokenIsRejected(): void
    {
        $form = $this->submitForm($this->validCredentialsData(), false);

        $this->assertFalse($form->isValid());
        $this->assertContains(__('form.csrfInvalid'), $form->getErrorsArray());
    }

    private function submitWithStubbedServerCheck(string $method, string $csrfToken, InvocationOrder $serverChecks): DataverseSettingsForm
    {
        $request = $this->mockRequest($this->context->getPath() . '/management/settings', $this->user->getId());
        $request->getSession()->regenerateToken();
        $data = [
            'dataverseUrl' => 'https://dataverse.invalid/dataverse/collection',
            'apiToken' => 'submittedToken',
            'termsOfUse' => ['en' => 'https://dataverse.invalid/terms'],
            'additionalInstructions' => ['en' => ''],
            'datasetPublish' => 2,
        ];
        $data += match ($csrfToken) {
            'none' => [],
            'session' => ['csrfToken' => $request->getSession()->token()],
            default => ['csrfToken' => $csrfToken],
        };
        $_POST = $method === 'POST' ? $data : [];
        $_GET = $method === 'POST' ? [] : $data;
        $_SERVER['REQUEST_METHOD'] = $method;

        $form = $this->getMockBuilder(DataverseSettingsForm::class)
            ->setConstructorArgs([$this->plugin, $this->context->getId()])
            ->onlyMethods(['validateConfiguration'])
            ->getMock();
        $form->expects($serverChecks)->method('validateConfiguration')->willReturn(true);
        $form->readInputData();
        $form->validate();
        $_GET = [];

        return $form;
    }

    public static function requestsThatMustNotReachTheDataverseServer(): array
    {
        return [
            'POST without CSRF token' => ['POST', 'none', 'form.csrfInvalid'],
            'POST with a forged CSRF token' => ['POST', 'forgedToken', 'form.csrfInvalid'],
            'GET with the session CSRF token' => ['GET', 'session', 'form.postRequired'],
        ];
    }

    #[DataProvider('requestsThatMustNotReachTheDataverseServer')]
    public function testRejectedRequestDoesNotContactTheDataverseServer(string $method, string $csrfToken, string $errorKey): void
    {
        $form = $this->submitWithStubbedServerCheck($method, $csrfToken, $this->never());

        $this->assertFalse($form->isValid());
        $this->assertContains(__($errorKey), $form->getErrorsArray());
    }

    public function testAcceptedRequestValidatesTheConfigurationWithTheDataverseServer(): void
    {
        $form = $this->submitWithStubbedServerCheck('POST', 'session', $this->once());

        $this->assertTrue($form->isValid());
    }

    public function testStoredApiTokenIsNotSentBackToTheForm(): void
    {
        $this->submitForm($this->validCredentialsData())->execute();

        $form = new DataverseSettingsForm($this->plugin, $this->context->getId());
        $form->initData();

        $this->assertEmpty($form->getData('apiToken'));
        $this->assertNotEmpty($form->getData('dataverseUrl'));
    }

    public function testBlankApiTokenKeepsTheStoredToken(): void
    {
        $data = $this->validCredentialsData();
        $this->submitForm($data)->execute();

        $form = $this->submitForm(array_merge($data, ['apiToken' => '']));
        $this->assertTrue($form->isValid());
        $form->execute();

        $this->assertSame($data['apiToken'], $this->storedApiToken());
    }

    public function testBlankApiTokenIsRejectedWhenTheServerChanges(): void
    {
        $data = $this->validCredentialsData();
        $this->submitForm($data)->execute();

        $errors = $this->submitForm(array_merge($data, [
            'dataverseUrl' => 'https://dataverse.invalid/dataverse/collection',
            'apiToken' => '',
        ]))->getErrorsArray();

        $this->assertEquals(__('plugins.generic.dataverse.settings.tokenRequired'), $errors['apiToken']);
        $this->assertSame($data['apiToken'], $this->storedApiToken());
    }
}
