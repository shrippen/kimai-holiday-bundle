<?php

declare(strict_types=1);

namespace KimaiPlugin\HolidayBundle\Tests;

use App\Configuration\ConfigLoaderInterface;
use App\Configuration\SystemConfiguration;
use App\Entity\User;
use App\Entity\WorkingTime;
use KimaiPlugin\HolidayBundle\Entity\Absence;
use KimaiPlugin\HolidayBundle\Enum\AbsenceStatus;
use KimaiPlugin\HolidayBundle\Enum\AbsenceType;
use KimaiPlugin\HolidayBundle\Repository\AbsenceRepository;
use KimaiPlugin\HolidayBundle\Repository\MonthLockRepository;
use KimaiPlugin\HolidayBundle\Service\AbsenceApprovalService;
use KimaiPlugin\HolidayBundle\Service\AbsenceNotifier;
use KimaiPlugin\HolidayBundle\Service\AbsenceTimesheetService;
use KimaiPlugin\HolidayBundle\Service\HolidayConfiguration;

/**
 * The system setting "allow half-day vacation".
 */
final class HalfDayVacationTest extends DatabaseTestCase
{
    private const SETTING = 'holiday.allow_half_day_vacation';
    private const ERROR = 'holiday.error.half_day_not_allowed';

    /** As Kimai stores an unchecked box. */
    private const OFF = [self::SETTING => '0'];
    private const ON = [self::SETTING => '1'];

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->createUser('half-day');
    }

    public function testNoHalfDayVacationWhenOff(): void
    {
        $this->expectExceptionMessage(self::ERROR);

        $this->approvals(self::OFF)->create($this->halfDay(AbsenceType::VACATION), $this->user);
    }

    public function testNoChangeToHalfDayWhenOff(): void
    {
        $approvals = $this->approvals(self::OFF);
        $absence = $this->halfDay(AbsenceType::VACATION)->setHalfDay(false);
        $approvals->create($absence, $this->user);

        $this->expectExceptionMessage(self::ERROR);

        $approvals->update($absence->setHalfDay(true), $this->user);
    }

    public function testHalfDaySicknessWhenOff(): void
    {
        $absence = $this->approvals(self::OFF)->create($this->halfDay(AbsenceType::SICKNESS), $this->user);

        self::assertNotNull($absence->getId());
    }

    public function testStoredHalfDayStaysUsable(): void
    {
        $absence = $this->approvals(self::ON)->create($this->halfDay(AbsenceType::VACATION), $this->user);
        $approvals = $this->approvals(self::OFF);

        $approvals->approve($absence, $this->user);
        self::assertSame(AbsenceStatus::APPROVED, $absence->getStatus());

        $approvals->request($absence);
        $approvals->reject($absence, $this->user);
        self::assertSame(AbsenceStatus::REJECTED, $absence->getStatus());

        $approvals->delete($absence);
        self::assertNull($absence->getId());
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function allowing(): iterable
    {
        yield 'never saved' => [[]];
        yield 'on' => [self::ON];
    }

    /** @param array<string, string> $settings */
    #[\PHPUnit\Framework\Attributes\DataProvider('allowing')]
    public function testHalfDayVacationWhenOn(array $settings): void
    {
        $absence = $this->approvals($settings)->create($this->halfDay(AbsenceType::VACATION), $this->user);

        self::assertNotNull($absence->getId());
    }

    /**
     * The real service with its own settings: Kimai caches stored ones beyond the test's rollback.
     *
     * @param array<string, string> $settings
     */
    private function approvals(array $settings): AbsenceApprovalService
    {
        $loader = $this->createStub(ConfigLoaderInterface::class);
        $loader->method('getConfigurations')->willReturn([]);

        return new AbsenceApprovalService(
            $this->service(AbsenceRepository::class),
            $this->service(MonthLockRepository::class),
            $this->service(AbsenceNotifier::class),
            new HolidayConfiguration(new SystemConfiguration($loader, $settings)),
            $this->service(AbsenceTimesheetService::class),
            $this->entityManager->getRepository(WorkingTime::class),
        );
    }

    private function halfDay(AbsenceType $type): Absence
    {
        $day = new \DateTimeImmutable('2026-03-02');

        return (new Absence())
            ->setUser($this->user)
            ->setType($type)
            ->setStartDate($day)
            ->setEndDate($day)
            ->setHalfDay(true);
    }
}
