<?php

declare(strict_types=1);

namespace KimaiPlugin\HolidayBundle\Tests;

use App\Configuration\LocaleService;
use App\Entity\Team;
use App\Entity\User;
use KimaiPlugin\HolidayBundle\Entity\Absence;
use KimaiPlugin\HolidayBundle\Enum\AbsenceType;
use KimaiPlugin\HolidayBundle\Service\AbsenceNotifier;
use KimaiPlugin\HolidayBundle\Service\AbsencePermissions;
use Psr\Log\NullLogger;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/** Each recipient gets an own mail in their language and date format, with a link to the absence page. */
final class AbsenceMailTest extends DatabaseTestCase implements MailerInterface
{
    private const HOST = 'kimai.test';

    /** @var list<Email> */
    private array $mails = [];

    private ?string $failingAddress = null;

    private User $employee;
    private User $boss;

    protected function setUp(): void
    {
        parent::setUp();

        // The acting person uses neither recipient's language.
        $this->service('translator')->setLocale('fr');
        $this->service('router')->getContext()->setScheme('https')->setHost(self::HOST)->setHttpsPort(443)->setBaseUrl('');

        $this->employee = $this->createUser('mail-employee');
        $this->employee->setLanguage('de');
        $this->employee->setLocale('de');

        // Language and format differ: text follows the language, dates the locale.
        $this->boss = $this->createUser('mail-boss');
        $this->boss->setLanguage('en');
        $this->boss->setLocale('en_GB');
        $this->employee->setSupervisor($this->boss);
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): void
    {
        \assert($message instanceof Email);
        if ($message->getTo()[0]->getAddress() === $this->failingAddress) {
            throw new \RuntimeException('rejected');
        }
        $this->mails[] = $message;
    }

    public function testRequestedMailPerRecipient(): void
    {
        $this->notifier()->notifyRequested($this->absence());

        self::assertCount(2, $this->mails);
        $this->assertMail(0, 'mail-employee', 'Abwesenheit beantragt', ['Typ: Urlaub', 'Von: 22.12.2026', 'Bis: 04.01.2027'], $this->url('de'));
        $this->assertMail(1, 'mail-boss', 'Absence requested', ['Type: Vacation', 'From: 22/12/2026', 'To: 04/01/2027'], $this->url('en', '?user=' . $this->employee->getId()));
    }

    public function testLeadsGetRequestWithoutSupervisor(): void
    {
        $this->employee->setSupervisor(null);
        $lead = $this->lead('mail-lead');
        $this->team($lead, $this->lead('mail-second'));
        // The same lead in a second team gets one mail
        $this->team($lead);

        self::assertSame(['mail-employee', 'mail-lead', 'mail-second'], $this->requestRecipients());
        $this->assertMail(1, 'mail-lead', 'Absence requested', ['Type: Vacation'], $this->url('en', '?user=' . $this->employee->getId()));
    }

    public function testLeadsGetNoRequestWithSupervisor(): void
    {
        $this->team($this->lead('mail-lead'));

        self::assertSame(['mail-employee', 'mail-boss'], $this->requestRecipients());
    }

    public function testOnlyApprovingLeadsGetRequest(): void
    {
        $this->employee->setSupervisor(null);
        // Not allowed to approve, disabled, lead of another team
        $disabled = $this->lead('mail-disabled');
        $disabled->setEnabled(false);
        $this->team($this->lead('mail-plain', User::ROLE_USER), $disabled);
        $other = new Team('mail-other');
        $other->addTeamlead($this->lead('mail-other'));
        $this->store($other);

        self::assertSame(['mail-employee'], $this->requestRecipients());
    }

    /** Leading the own team does not make somebody the approver of their own request. */
    public function testOwnLeadGetsNoSecondMail(): void
    {
        $this->employee->setSupervisor(null);
        $this->employee->addRole(User::ROLE_TEAMLEAD);
        $this->employee->setEnabled(true);
        $this->team($this->employee);

        self::assertSame(['mail-employee'], $this->requestRecipients());
    }

    public function testApprovedMail(): void
    {
        $this->notifier()->notifyApproved($this->absence());

        self::assertCount(1, $this->mails);
        $this->assertMail(0, 'mail-employee', 'Abwesenheit genehmigt', ['(Urlaub) vom 22.12.2026 bis 04.01.2027'], $this->url('de'));
    }

    public function testRejectedMail(): void
    {
        $this->notifier()->notifyRejected($this->absence());

        self::assertCount(1, $this->mails);
        $this->assertMail(0, 'mail-employee', 'Abwesenheit abgelehnt', ['(Urlaub) vom 22.12.2026 bis 04.01.2027'], $this->url('de'));
    }

    public function testFailureKeepsOtherMails(): void
    {
        $this->failingAddress = 'mail-employee@example.test';
        $this->notifier()->notifyRequested($this->absence());

        self::assertCount(1, $this->mails);
        self::assertSame('mail-boss@example.test', $this->mails[0]->getTo()[0]->getAddress());
    }

    public function testSharedAddressGetsOneMail(): void
    {
        $this->boss->setEmail((string) $this->employee->getEmail());
        $this->notifier()->notifyRequested($this->absence());

        self::assertCount(1, $this->mails);
        self::assertSame('Abwesenheit beantragt', $this->mails[0]->getSubject());
    }

    private function notifier(): AbsenceNotifier
    {
        return new AbsenceNotifier(
            $this,
            new NullLogger(),
            $this->service('translator'),
            $this->service('router'),
            $this->service(LocaleService::class),
            $this->service(AbsencePermissions::class),
        );
    }

    /** @return list<string> user names in the order of the mails */
    private function requestRecipients(): array
    {
        $this->notifier()->notifyRequested($this->absence());

        return array_map(static fn (Email $mail): string => strstr($mail->getTo()[0]->getAddress(), '@', true) ?: '', $this->mails);
    }

    private function lead(string $name, string $role = User::ROLE_TEAMLEAD): User
    {
        $lead = $this->createUser($name);
        $lead->setEnabled(true);
        $lead->addRole($role);
        $this->store($lead);

        return $lead;
    }

    /** A team of the employee. */
    private function team(User ...$leads): void
    {
        $team = new Team('mail-team-' . $leads[0]->getUserIdentifier() . \count($leads));
        $team->addUser($this->employee);
        array_map($team->addTeamlead(...), $leads);
        $this->store($this->employee, $team);
    }

    private function absence(): Absence
    {
        return (new Absence())
            ->setUser($this->employee)
            ->setType(AbsenceType::VACATION)
            ->setStartDate(new \DateTimeImmutable('2026-12-22'))
            ->setEndDate(new \DateTimeImmutable('2027-01-04'));
    }

    /** E.g. https://kimai.test/de/holiday/absence/2026?user=5 */
    private function url(string $language, string $query = ''): string
    {
        return 'https://' . self::HOST . '/' . $language . '/holiday/absence/2026' . $query;
    }

    /** @param list<string> $lines */
    private function assertMail(int $index, string $name, string $subject, array $lines, string $url): void
    {
        $mail = $this->mails[$index];
        $body = (string) $mail->getTextBody();

        self::assertCount(1, $mail->getTo());
        self::assertSame($name . '@example.test', $mail->getTo()[0]->getAddress());
        self::assertSame($subject, $mail->getSubject());
        foreach ($lines as $line) {
            self::assertStringContainsString($line, $body);
        }
        // The link ends the body, so no further query parameter can follow.
        self::assertStringEndsWith($url, $body);
    }
}
