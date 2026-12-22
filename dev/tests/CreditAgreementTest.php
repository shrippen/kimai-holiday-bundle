<?php

declare(strict_types=1);

namespace KimaiPlugin\HolidayBundle\Tests;

use App\Entity\User;
use App\WorkingTime\WorkingTimeService;
use KimaiPlugin\HolidayBundle\Entity\Absence;
use KimaiPlugin\HolidayBundle\Entity\PublicHoliday;
use KimaiPlugin\HolidayBundle\Entity\PublicHolidayGroup;
use KimaiPlugin\HolidayBundle\Enum\AbsenceStatus;
use KimaiPlugin\HolidayBundle\Enum\AbsenceType;
use KimaiPlugin\HolidayBundle\Enum\CalculationMode;
use KimaiPlugin\HolidayBundle\Service\AbsenceTimesheetService;
use KimaiPlugin\HolidayBundle\Service\HolidayConfiguration;
use KimaiPlugin\HolidayBundle\Service\WorkingTimeCalculator;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The month report, Kimai's working time page and the generated timesheets give a day the same hours.
 */
final class CreditAgreementTest extends DatabaseTestCase
{
    private const HOUR = 3600;
    private const DAY = '2026-03-02';

    private CalculationMode $absenceMode = CalculationMode::COMPENSATE;
    private CalculationMode $holidayMode = CalculationMode::COMPENSATE;
    private ?int $projectId = null;
    private ?int $activityId = null;

    protected function setUp(): void
    {
        parent::setUp();

        $settings = $this->createStub(HolidayConfiguration::class);
        $settings->method('getCalculationMode')->willReturnCallback(fn (): CalculationMode => $this->absenceMode);
        $settings->method('getPublicHolidayCalculationMode')->willReturnCallback(fn (): CalculationMode => $this->holidayMode);
        $settings->method('getAbsenceProjectId')->willReturnCallback(fn (): ?int => $this->projectId);
        $settings->method('getAbsenceActivityId')->willReturnCallback(fn (): ?int => $this->activityId);
        $this->kernel->getContainer()->set(HolidayConfiguration::class, $settings);
    }

    /**
     * Every case has 8 hours target and ends even: what is missing at work is covered.
     *
     * @return iterable<string, array{AbsenceType, string, float, bool}> absence, "half" or "full", worked hours, half public holiday
     */
    public static function days(): iterable
    {
        yield 'half vacation on a half public holiday' => [AbsenceType::VACATION, 'half', 0, true];
        yield 'full vacation on a half public holiday' => [AbsenceType::VACATION, 'full', 0, true];
        yield 'sick after 3 hours of work' => [AbsenceType::SICKNESS, 'full', 3, false];
        yield 'half day sick after 4 hours of work' => [AbsenceType::SICKNESS, 'half', 4, false];
        yield 'half day sick relative after 6 hours of work' => [AbsenceType::SICKNESS_RELATIVE, 'half', 6, false];
        yield 'sick after 3 hours on a half public holiday' => [AbsenceType::SICKNESS, 'full', 3, true];
    }

    #[DataProvider('days')]
    public function testDayIsEven(AbsenceType $type, string $length, float $worked, bool $halfHoliday): void
    {
        $user = $this->createDay($type, $length, $worked, $halfHoliday);

        foreach (CalculationMode::cases() as $absenceMode) {
            foreach (CalculationMode::cases() as $holidayMode) {
                $this->absenceMode = $absenceMode;
                $this->holidayMode = $holidayMode;
                $modes = $absenceMode->value . '/' . $holidayMode->value;

                self::assertSame(0.0, $this->reportDelta($user), 'month report, ' . $modes);
                self::assertSame(0.0, $this->kimaiDelta($user), 'Kimai page, ' . $modes);
            }
        }
    }

    #[DataProvider('days')]
    public function testDayIsEvenWithTimesheets(AbsenceType $type, string $length, float $worked, bool $halfHoliday): void
    {
        $user = $this->createDay($type, $length, $worked, $halfHoliday);
        $absence = $this->entityManager->getRepository(Absence::class)->findOneBy(['user' => $user]);

        $this->service(AbsenceTimesheetService::class)->syncAbsence($absence);

        self::assertSame(0.0, $this->reportDelta($user), 'month report');
        self::assertSame(0.0, $this->kimaiDelta($user), 'Kimai page');
    }

    /** Actual minus target hours of the day in the month report. */
    private function reportDelta(User $user): float
    {
        $year = $this->service(WorkingTimeCalculator::class)->calculateYear($user, 2026);

        return (float) ($year['months'][3]['days'][self::DAY]['delta'] / self::HOUR);
    }

    /** Actual minus target hours of the day on Kimai's working time page. */
    private function kimaiDelta(User $user): float
    {
        $day = new \DateTimeImmutable(self::DAY);
        $time = $this->service(WorkingTimeService::class)->getYear($user, $day, $day->modify('+1 week'))->getMonth($day)->getDay($day)->getWorkingTime();

        return (float) (($time->getActualTime() - $time->getExpectedTime()) / self::HOUR);
    }

    /** Monday 2 March with one absence, some work and maybe a half public holiday. */
    private function createDay(AbsenceType $type, string $length, float $worked, bool $halfHoliday): User
    {
        $user = $this->createUser('anna');
        $user->setWorkStartingDay(new \DateTimeImmutable(self::DAY));
        $project = $this->createProject();
        $this->projectId = $project[0]->getId();
        $this->activityId = $project[1]->getId();

        if ($halfHoliday) {
            $group = (new PublicHolidayGroup())->setName('Hamburg');
            $group->addHoliday((new PublicHoliday())->setDate(new \DateTimeImmutable(self::DAY))->setName('Half')->setHalfDay(true));
            $this->store($group);
            $user->setPublicHolidayGroup((string) $group->getId());
        }

        if ($worked > 0) {
            $this->store($this->timesheet($user, $project, self::DAY, $worked));
        }

        $day = new \DateTimeImmutable(self::DAY);
        $this->store((new Absence())->setUser($user)->setType($type)->setHalfDay($length === 'half')->setStatus(AbsenceStatus::APPROVED)->setStartDate($day)->setEndDate($day));

        return $user;
    }
}
