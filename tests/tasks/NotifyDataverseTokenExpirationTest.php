<?php

use APP\core\Application;
use APP\plugins\generic\dataverse\classes\entities\DataverseCollection;
use APP\plugins\generic\dataverse\dataverseAPI\actions\DataverseCollectionActions;
use Illuminate\Support\Facades\Mail;
use PKP\emailTemplate\Repository as EmailTemplateRepository;
use APP\plugins\generic\dataverse\classes\mail\mailables\DataverseTokenExpiration;
use PKP\tests\PKPTestCase;
use PKP\security\Role;
use APP\plugins\generic\dataverse\classes\tasks\NotifyDataverseTokenExpiration;

class NotifyDataverseTokenExpirationTest extends PKPTestCase
{
    private function createTestableClass(): TestableNotifyDataverseTokenExpiration
    {
        $task = (new ReflectionClass(TestableNotifyDataverseTokenExpiration::class))
            ->newInstanceWithoutConstructor();
        $task->usersByRole = [
            Role::ROLE_ID_SITE_ADMIN => [new TestableUser('Site Admin', 'admin@example.org')],
        ];
        $task->managerUserGroups = [
            new TestableUserGroup(10, 'default.groups.name.editor'),
            new TestableUserGroup(11, 'default.groups.name.manager'),
        ];
        $task->usersByUserGroup = [
            11 => [
                new TestableUser('Duplicate Admin', 'ADMIN@example.org'),
                new TestableUser('Journal Manager', 'manager@example.org'),
            ],
        ];

        return $task;
    }

    public function testRecipientsIncludeOnlyDefaultJournalManagersWithoutDuplicates(): void
    {
        $task = $this->createTestableClass();
        $context = new TestableContext(42, 'Primary Contact', 'contact@example.org');

        $recipients = $task->getRecipients($context);
        $expectedRecipients = [
            ['name' => 'Site Admin', 'email' => 'admin@example.org'],
            ['name' => 'Journal Manager', 'email' => 'manager@example.org'],
            ['name' => 'Primary Contact', 'email' => 'contact@example.org'],
        ];

        $this->assertEquals($expectedRecipients, $recipients);
    }

    public function testContactEmailMatchingAUserIsNotDuplicated(): void
    {
        $task = $this->createTestableClass();
        $context = new TestableContext(42, 'Primary Contact', ' Manager@Example.org ');

        $recipients = $task->getRecipients($context);
        $expectedRecipients = [
            ['name' => 'Site Admin', 'email' => 'admin@example.org'],
            ['name' => 'Journal Manager', 'email' => 'manager@example.org'],
        ];

        $this->assertEquals($expectedRecipients, $recipients);
    }

    public function testExpirationIsSentFromTheLocaleWhenTheEmailTemplateIsMissing(): void
    {
        Mail::fake();
        $templates = $this->createMock(EmailTemplateRepository::class);
        $templates->method('getByKey')->willReturn(null);
        app()->instance(EmailTemplateRepository::class, $templates);
        $context = Application::getContextDAO()->newDataObject();
        $context->setId(42);
        $context->setData('contactEmail', 'contact@example.org');
        $context->setData('contactName', 'Primary Contact');
        $collection = new DataverseCollection();
        $collection->setName('Test collection');
        $collectionActions = $this->createMock(DataverseCollectionActions::class);
        $collectionActions->method('get')->willReturn($collection);

        (new ReflectionMethod(NotifyDataverseTokenExpiration::class, 'sendNotificationEmail'))
            ->invoke($this->createTestableClass(), $collectionActions, '2026-12-31', $context);

        Mail::assertSent(
            DataverseTokenExpiration::class,
            fn (DataverseTokenExpiration $email) => $email->subject === __('emails.dataverseTokenExpiration.subject')
        );
    }

    public function testCollectionNameCannotAddMarkupToTheEmail(): void
    {
        $context = Application::getContextDAO()->newDataObject();

        $email = new DataverseTokenExpiration($context, '<a href="https://attacker.example">Renew here</a>', '2026-12-31');

        $this->assertSame(
            '&lt;a href=&quot;https://attacker.example&quot;&gt;Renew here&lt;/a&gt;',
            $email->viewData['dataverseName']
        );
        $this->assertSame('2026-12-31', $email->viewData['keyExpirationDate']);
    }
}

class TestableNotifyDataverseTokenExpiration extends NotifyDataverseTokenExpiration
{
    public array $usersByRole = [];
    public array $managerUserGroups = [];
    public array $usersByUserGroup = [];

    public function getRecipients($context): array
    {
        return $this->getNotificationRecipients($context);
    }

    protected function getUsersByRole(int $roleId, ?int $contextId): array
    {
        return $this->usersByRole[$roleId] ?? [];
    }

    protected function getManagerUserGroups(int $contextId): array
    {
        return $this->managerUserGroups;
    }

    protected function getUsersByUserGroup(int $userGroupId, int $contextId): array
    {
        return $this->usersByUserGroup[$userGroupId] ?? [];
    }
}

class TestableUserGroup
{
    public int $id;
    public string $nameLocaleKey;

    public function __construct(int $id, string $nameLocaleKey)
    {
        $this->id = $id;
        $this->nameLocaleKey = $nameLocaleKey;
    }
}

class TestableUser
{
    private string $name;
    private string $email;

    public function __construct(string $name, string $email)
    {
        $this->name = $name;
        $this->email = $email;
    }

    public function getFullName(): string
    {
        return $this->name;
    }

    public function getEmail(): string
    {
        return $this->email;
    }
}

class TestableContext
{
    private int $id;
    private array $data;

    public function __construct(int $id, string $contactName, string $contactEmail)
    {
        $this->id = $id;
        $this->data = [
            'contactName' => $contactName,
            'contactEmail' => $contactEmail,
        ];
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getData(string $key): string
    {
        return $this->data[$key];
    }

    public function getLocalizedName(): string
    {
        return 'Journal of Public Knowledge';
    }
}
