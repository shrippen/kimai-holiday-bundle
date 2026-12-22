<?php

declare(strict_types=1);

namespace KimaiPlugin\HolidayBundle\Tests;

use App\Entity\User;
use App\WorkingTime\Mode\WorkingTimeModeDay;
use App\WorkingTime\Mode\WorkingTimeModeFactory;
use App\WorkingTime\Mode\WorkingTimeModeNone;
use KimaiPlugin\HolidayBundle\Entity\Absence;
use KimaiPlugin\HolidayBundle\Entity\PublicHoliday;
use KimaiPlugin\HolidayBundle\Entity\PublicHolidayGroup;
use KimaiPlugin\HolidayBundle\Enum\AbsenceType;
use KimaiPlugin\HolidayBundle\Enum\CalculationMode;
use KimaiPlugin\HolidayBundle\Repository\AbsenceRepository;
use KimaiPlugin\HolidayBundle\Repository\ManualBookingRepository;
use KimaiPlugin\HolidayBundle\Repository\PublicHolidayGroupRepository;
use KimaiPlugin\HolidayBundle\Repository\PublicHolidayRepository;
use KimaiPlugin\HolidayBundle\Repository\WorkedTimeRepository;
use KimaiPlugin\HolidayBundle\Service\AbsenceTimesheetService;
use KimaiPlugin\HolidayBundle\Service\AbsenceWorkdayHelper;
use KimaiPlugin\HolidayBundle\Service\HolidayConfiguration;
use KimaiPlugin\HolidayBundle\Service\UserWorkContract;
use KimaiPlugin\HolidayBundle\Service\VacationAccount;
use KimaiPlugin\HolidayBundle\Service\WorkingTimeCalculator;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A user with 8 hours from Monday to Friday, and the calculation without a database.
 *
 * Days used in the tests (2026): Mon 2 March … Fri 6 March, Sat 7, Sun 8, Mon 9.
 */
abstract class CalculationTestCase extends TestCase
{
    use WorkContract;

    protected const HOUR = 3600;
    private const GROUP_ID = 7;

    protected function user(): User
    {
        $user = new User();
        $user->setUserIdentifier('anna');
        $this->setWorkdays($user);
        $user->setPublicHolidayGroup((string) self::GROUP_ID);

        return $user;
    }

    /** An absence as the database returns it, e.g. absence($user, AbsenceType::VACATION, '2026-03-02', '2026-03-06'). */
    protected function absence(User $user, AbsenceType $type, string $start, ?string $end = null, int $id = 1): Absence
    {
        $absence = new Absence();
        $absence->setUser($user);
        $absence->setType($type);
        $absence->setStartDate(new \DateTimeImmutable($start));
        $absence->setEndDate(new \DateTimeImmutable($end ?? $start));
        (new \ReflectionProperty(Absence::class, 'id'))->setValue($absence, $id);

        return $absence;
    }

    protected function fullHoliday(string $date): PublicHoliday
    {
        return (new PublicHoliday())->setDate(new \DateTimeImmutable($date))->setName('Holiday');
    }

    protected function halfHoliday(string $date): PublicHoliday
    {
        return $this->fullHoliday($date)->setHalfDay(true);
    }

    protected function contract(): UserWorkContract
    {
        $group = new PublicHolidayGroup();
        (new \ReflectionProperty(PublicHolidayGroup::class, 'id'))->setValue($group, self::GROUP_ID);
        $groups = $this->createStub(PublicHolidayGroupRepository::class);
        $groups->method('find')->willReturn($group);

        return new UserWorkContract(new WorkingTimeModeFactory([new WorkingTimeModeDay(), new WorkingTimeModeNone()], new NullLogger()), $groups);
    }

    /** @param list<PublicHoliday> $holidays */
    private function holidayRepository(array $holidays): PublicHolidayRepository
    {
        $repository = $this->createStub(PublicHolidayRepository::class);
        $repository->method('findByGroupAndYear')->willReturnCallback(static fn (PublicHolidayGroup $group, int $year): array => array_values(array_filter(
            $holidays,
            static fn (PublicHoliday $holiday): bool => $holiday->getDate()?->format('Y') === (string) $year
        )));

        return $repository;
    }

    /** @param list<PublicHoliday> $holidays */
    protected function workdays(array $holidays = []): AbsenceWorkdayHelper
    {
        return new AbsenceWorkdayHelper($this->contract(), $this->holidayRepository($holidays));
    }

    /** The same calculation mode for every absence type and for public holidays. */
    private function configuration(CalculationMode $mode): HolidayConfiguration
    {
        $configuration = $this->createStub(HolidayConfiguration::class);
        $configuration->method('getCalculationMode')->willReturn($mode);
        $configuration->method('getPublicHolidayCalculationMode')->willReturn($mode);

        return $configuration;
    }

    /** @param list<PublicHoliday> $holidays */
    protected function calculator(CalculationMode $mode, array $holidays = []): WorkingTimeCalculator
    {
        return new WorkingTimeCalculator(
            $this->contract(),
            $this->createStub(AbsenceRepository::class),
            $this->holidayRepository($holidays),
            $this->createStub(ManualBookingRepository::class),
            $this->createStub(WorkedTimeRepository::class),
            $this->configuration($mode),
            $this->workdays($holidays),
            $this->createStub(AbsenceTimesheetService::class),
            $this->createStub(VacationAccount::class),
        );
    }
}
