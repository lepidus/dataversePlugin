<?php

use APP\facades\Repo;
use APP\plugins\generic\dataverse\classes\mail\mailables\DatasetDeleteNotification;
use APP\plugins\generic\dataverse\classes\mail\mailables\DataverseTokenExpiration;
use APP\plugins\generic\dataverse\tests\helpers\DataverseIntegrationFixture;
use PKP\mail\traits\Configurable;
use PKP\tests\DatabaseTestCase;

class MailablesTest extends DatabaseTestCase
{
    use DataverseIntegrationFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFixture();
        $this->configureWithPlaceholderDataverse();
        $this->registerPlugin();
    }

    protected function tearDown(): void
    {
        $this->tearDownFixture();
        parent::tearDown();
        $this->restoreCoreSchemas();
    }

    public function testEmailTemplatesOfThePluginAreListedInTheEmailSettings(): void
    {
        $mailables = Repo::mailable()->getMany($this->context, null, true);

        foreach ([DatasetDeleteNotification::class, DataverseTokenExpiration::class] as $mailable) {
            $this->assertContains($mailable, $mailables);
            $this->assertContains(Configurable::class, class_uses_recursive($mailable));
        }
    }

    public function testEmailTemplatesOfThePluginAreInstalled(): void
    {
        foreach ([DatasetDeleteNotification::class, DataverseTokenExpiration::class] as $mailable) {
            $template = Repo::emailTemplate()->getByKey($this->context->getId(), $mailable::getEmailTemplateKey());

            $this->assertNotNull($template, $mailable);
            $this->assertNotEmpty($template->getLocalizedData('body'), $mailable);
        }
    }
}
