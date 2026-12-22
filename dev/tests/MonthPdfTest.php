<?php

declare(strict_types=1);

namespace KimaiPlugin\HolidayBundle\Tests;

use App\Entity\User;
use KimaiPlugin\HolidayBundle\Entity\Absence;
use KimaiPlugin\HolidayBundle\Entity\PublicHoliday;
use KimaiPlugin\HolidayBundle\Entity\PublicHolidayGroup;
use KimaiPlugin\HolidayBundle\Enum\AbsenceStatus;
use KimaiPlugin\HolidayBundle\Enum\AbsenceType;
use KimaiPlugin\HolidayBundle\Service\WorkingTimeCalculator;
use KimaiPlugin\HolidayBundle\Service\WorkingTimePdfExporter;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The month report as a PDF: the download, who may get it, and its texts.
 */
final class MonthPdfTest extends DatabaseTestCase
{
    private const FIREWALL = 'secured_area';

    public function testDownload(): void
    {
        $anna = $this->createEmployee();
        $response = $this->download($this->login('boss', User::ROLE_SUPER_ADMIN), $anna);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/pdf', $response->headers->get('Content-Type'));
        self::assertSame('inline; filename=working-times-2026-03.pdf', $response->headers->get('Content-Disposition'));
        self::assertStringStartsWith('%PDF', (string) $response->getContent());
        // a month of 31 days fits on one page
        self::assertSame(1, preg_match_all('#/Type /Page\b#', (string) $response->getContent()));
    }

    public function testNeedsPermission(): void
    {
        $anna = $this->createEmployee();

        self::assertSame(403, $this->download($anna, $anna)->getStatusCode());
    }

    public function testForeignUserIsRefused(): void
    {
        $anna = $this->createEmployee();

        self::assertSame(403, $this->download($this->login('lead', User::ROLE_TEAMLEAD), $anna)->getStatusCode());
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function texts(): iterable
    {
        yield 'english' => ['en', ['Working times', 'Expected hours', 'Hours worked', 'Difference', 'Note', 'Vacation', 'Sickness (Half day)', 'Half Eve (Half day)']];
        yield 'german' => ['de', ['Arbeitszeiten', 'Erwartete Stunden', 'Geleistete Stunden', 'Differenz', 'Anmerkung', 'Urlaub', 'Krankheit (Halber Tag)', 'Half Eve (Halber Tag)']];
    }

    /** @param list<string> $expected */
    #[DataProvider('texts')]
    public function testTexts(string $language, array $expected): void
    {
        $anna = $this->createEmployee();
        $year = $this->service(WorkingTimeCalculator::class)->calculateYear($anna, 2026);
        // As a request does it: texts by the translator, dates and durations by the default locale
        $this->service('translator')->setLocale($language);
        \Locale::setDefault($language);

        $html = $this->service(WorkingTimePdfExporter::class)->renderHtml($anna, $year, 3);

        foreach ([...$expected, 'anna', 'Spring Day', '3:00', '-5:00'] as $text) {
            self::assertStringContainsString($text, $html);
        }
        self::assertStringNotContainsString('holiday.', $html);
    }

    /**
     * March 2026: 3 hours on the 2nd, a holiday on the 3rd, vacation on the 4th, half a sick day on the 5th,
     * half a holiday on the 6th.
     */
    private function createEmployee(): User
    {
        $group = (new PublicHolidayGroup())->setName('Hamburg');
        $group->addHoliday((new PublicHoliday())->setDate(new \DateTimeImmutable('2026-03-03'))->setName('Spring Day'));
        $group->addHoliday((new PublicHoliday())->setDate(new \DateTimeImmutable('2026-03-06'))->setName('Half Eve')->setHalfDay(true));
        $this->store($group);

        $user = $this->createUser('anna');
        $user->setPublicHolidayGroup((string) $group->getId());
        $user->setPreferenceValue('__wizards__', 'intro,profile');
        $this->store(
            $this->absence($user, AbsenceType::VACATION, '2026-03-04'),
            $this->absence($user, AbsenceType::SICKNESS, '2026-03-05')->setHalfDay(true),
            $this->timesheet($user, $this->createProject(), '2026-03-02', 3),
        );

        return $user;
    }

    private function absence(User $user, AbsenceType $type, string $day): Absence
    {
        return (new Absence())
            ->setUser($user)
            ->setType($type)
            ->setStatus(AbsenceStatus::APPROVED)
            ->setStartDate(new \DateTimeImmutable($day))
            ->setEndDate(new \DateTimeImmutable($day));
    }

    private function login(string $name, string $role): User
    {
        $user = $this->createUser($name);
        $user->addRole($role);
        $user->setPreferenceValue('__wizards__', 'intro,profile');
        $this->store($user);

        return $user;
    }

    /** The route as a browser with a session of $viewer calls it. */
    private function download(User $viewer, User $user): Response
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('_security_' . self::FIREWALL, serialize(new UsernamePasswordToken($viewer, self::FIREWALL, $viewer->getRoles())));
        $session->save();

        $request = Request::create('/en/holiday/working-times/2026/3/pdf', 'GET', ['user' => $user->getId()]);
        $request->setSession($session);
        $request->cookies->set($session->getName(), $session->getId());

        return $this->kernel->handle($request);
    }
}
