<?php

declare(strict_types=1);

namespace KimaiPlugin\HolidayBundle\Tests;

use App\Entity\TimesheetMeta;
use App\Entity\User;
use KimaiPlugin\HolidayBundle\Entity\Absence;
use KimaiPlugin\HolidayBundle\Entity\ManualBooking;
use KimaiPlugin\HolidayBundle\Entity\PublicHoliday;
use KimaiPlugin\HolidayBundle\Entity\PublicHolidayGroup;
use KimaiPlugin\HolidayBundle\Enum\AbsenceStatus;
use KimaiPlugin\HolidayBundle\Enum\AbsenceType;
use KimaiPlugin\HolidayBundle\Enum\ManualBookingKind;
use KimaiPlugin\HolidayBundle\Service\AbsenceTimesheetService;
use KimaiPlugin\HolidayBundle\Service\WorkingTimeCalculator;

/**
 * Hours and vacation account of a year from stored absences, public holidays and bookings.
 */
final class YearBalanceTest extends DatabaseTestCase
{
    private const YEAR = 2026;

    public function testYear(): void
    {
        $user = $this->createUser('anna');
        $user->setHolidaysPerYear(30);
        $user->setWorkStartingDay(new \DateTimeImmutable('2026-03-01'));
        $user->setPublicHolidayGroup((string) $this->createGroup('2026-03-03')->getId());

        // Mon 2 to Fri 6 March with a holiday on Tuesday: 4 days
        $vacation = $this->createAbsence($user, AbsenceStatus::APPROVED, '2026-03-02', '2026-03-06');
        $this->createAbsence($user, AbsenceStatus::REQUESTED, '2026-04-06', '2026-04-10');
        $this->entityManager->persist((new ManualBooking())->setUser($user)->setKind(ManualBookingKind::HOLIDAY)->setAmountDays(2)->setBookingDate(new \DateTimeImmutable('2026-05-01'))->setComment('Rest'));
        $this->entityManager->persist((new ManualBooking())->setUser($user)->setKind(ManualBookingKind::TIME)->setAmountSeconds(3600)->setBookingDate(new \DateTimeImmutable('2026-03-04'))->setComment('Overtime'));
        $this->entityManager->flush();

        // 3 hours of work, and an entry generated for the vacation: its day is credited once
        $project = $this->createProject();
        $generated = $this->timesheet($user, $project, '2026-03-02', 8);
        $generated->setMetaField((new TimesheetMeta())->setName(AbsenceTimesheetService::META_KEY)->setValue((string) $vacation->getId()));
        $this->store($this->timesheet($user, $project, '2026-03-09', 3), $generated);

        $year = $this->service(WorkingTimeCalculator::class)->calculateYear($user, self::YEAR, new \DateTimeImmutable('2026-03-09'));

        // 10/12 of 30 days plus 2 booked
        self::assertSame([27.0, 4.0, 23.0], [$year['vacationEntitlement'], $year['vacationUsed'], $year['vacationBalance']]);
        // 6 workdays target; 5 of them credited (4 vacation, 1 public holiday), 3 hours worked, one booked
        self::assertSame([48 * 3600, 44 * 3600, -4 * 3600], [$year['expected'], $year['actual'], $year['delta']]);
    }

    private function createGroup(string $holiday): PublicHolidayGroup
    {
        $group = (new PublicHolidayGroup())->setName('Hamburg');
        $group->addHoliday((new PublicHoliday())->setDate(new \DateTimeImmutable($holiday))->setName('Holiday'));
        $this->entityManager->persist($group);
        $this->entityManager->flush();

        return $group;
    }

    private function createAbsence(User $user, AbsenceStatus $status, string $start, string $end): Absence
    {
        $absence = (new Absence())
            ->setUser($user)
            ->setType(AbsenceType::VACATION)
            ->setStatus($status)
            ->setStartDate(new \DateTimeImmutable($start))
            ->setEndDate(new \DateTimeImmutable($end));
        $this->entityManager->persist($absence);

        return $absence;
    }
}
