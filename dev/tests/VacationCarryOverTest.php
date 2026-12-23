<?php

declare(strict_types=1);

namespace KimaiPlugin\HolidayBundle\Tests;

use App\Configuration\ConfigLoaderInterface;
use App\Configuration\SystemConfiguration;
use App\Entity\User;
use KimaiPlugin\HolidayBundle\Entity\Absence;
use KimaiPlugin\HolidayBundle\Entity\ManualBooking;
use KimaiPlugin\HolidayBundle\Enum\AbsenceStatus;
use KimaiPlugin\HolidayBundle\Enum\AbsenceType;
use KimaiPlugin\HolidayBundle\Enum\ManualBookingKind;
use KimaiPlugin\HolidayBundle\Service\HolidayConfiguration;
use KimaiPlugin\HolidayBundle\Service\WorkingTimeCalculator;

/**
 * Vacation left at the end of a year moves to the next one: from a chosen year on, up to a maximum, until a
 * deadline. The user has 30 days a year.
 */
final class VacationCarryOverTest extends DatabaseTestCase
{
    private const FROM_YEAR = 'holiday.carry_over_from_year';
    private const MAX_DAYS = 'holiday.carry_over_max_days';
    private const UNTIL_MONTH = 'holiday.carry_over_until_month';
    private const NEVER = '0';

    private User $user;
    private SystemConfiguration $settings;

    protected function setUp(): void
    {
        parent::setUp();

        $this->settings = new SystemConfiguration($this->createStub(ConfigLoaderInterface::class));
        $this->kernel->getContainer()->set(HolidayConfiguration::class, new HolidayConfiguration($this->settings));

        $this->user = $this->createUser('carry');
        $this->user->setHolidaysPerYear(30);
    }

    public function testOffWithoutFirstYear(): void
    {
        $this->vacation('2026-03-02', '2026-03-05');

        self::assertSame([30.0, 0.0, 0.0], $this->account(2027, '2027-01-15'));
    }

    public function testCarriedUntilEndOfMarch(): void
    {
        $this->set(self::FROM_YEAR, '2026');
        // 4 days: 26 are left
        $this->vacation('2026-03-02', '2026-03-05');

        self::assertSame([56.0, 26.0, 0.0], $this->account(2027, '2027-03-31'));
        self::assertSame([30.0, 26.0, 26.0], $this->account(2027, '2027-04-01'));
    }

    public function testDaysTakenBeforeDeadlineCount(): void
    {
        $this->set(self::FROM_YEAR, '2026');
        $this->vacation('2026-03-02', '2026-03-05');
        // Mon 29 March to Fri 2 April: 3 of the 5 days lie before the deadline and use carried days
        $this->vacation('2027-03-29', '2027-04-02');

        self::assertSame([51.0, 26.0, 0.0], $this->account(2027, '2027-03-31'));
        // 23 expire; the 2 days in April come from the 30 of 2027
        self::assertSame([28.0, 26.0, 23.0], $this->account(2027, '2027-04-01'));
    }

    public function testOtherDeadline(): void
    {
        $this->set(self::FROM_YEAR, '2027');
        $this->set(self::UNTIL_MONTH, '2');
        $this->vacation('2027-03-01', '2027-03-04');

        // 2028 is a leap year
        self::assertSame([56.0, 26.0, 0.0], $this->account(2028, '2028-02-29'));
        self::assertSame([30.0, 26.0, 26.0], $this->account(2028, '2028-03-01'));
    }

    public function testMaximum(): void
    {
        $this->set(self::FROM_YEAR, '2026');
        $this->set(self::MAX_DAYS, '5');
        $this->vacation('2026-03-02', '2026-03-05');

        self::assertSame([35.0, 5.0, 0.0], $this->account(2027, '2027-01-15'));
    }

    public function testMaximumAboveRest(): void
    {
        $this->set(self::FROM_YEAR, '2026');
        $this->set(self::MAX_DAYS, '40');
        $this->vacation('2026-03-02', '2026-03-05');

        self::assertSame([56.0, 26.0, 0.0], $this->account(2027, '2027-01-15'));
    }

    public function testYearsBeforeFirstYearStay(): void
    {
        $this->set(self::FROM_YEAR, '2026');
        $this->set(self::UNTIL_MONTH, self::NEVER);
        $this->vacation('2025-03-03', '2025-03-06');
        $this->vacation('2026-03-02', '2026-03-05');

        self::assertSame([26.0, 0.0, 0.0], $this->account(2026, '2026-12-31'));
        self::assertSame([56.0, 26.0, 0.0], $this->account(2027, '2027-01-15'));
    }

    public function testYearWithoutDataCarriesNothing(): void
    {
        $this->set(self::FROM_YEAR, '2026');

        self::assertSame([30.0, 0.0, 0.0], $this->account(2027, '2027-01-15'));
    }

    /** Somebody who worked and took no vacation has the whole entitlement left. */
    public function testWorkCountsAsData(): void
    {
        $this->set(self::FROM_YEAR, '2026');
        $this->store($this->timesheet($this->user, $this->createProject(), '2026-05-04', 8));

        self::assertSame([60.0, 30.0, 0.0], $this->account(2027, '2027-01-15'));
    }

    public function testBookedDaysMoveToo(): void
    {
        $this->set(self::FROM_YEAR, '2026');
        $this->book(2, '2026-05-01');

        self::assertSame([62.0, 32.0, 0.0], $this->account(2027, '2027-01-15'));
    }

    /** Days paid out before the deadline are carried ones: they must not expire on top. */
    public function testDeductionBeforeDeadline(): void
    {
        $this->set(self::FROM_YEAR, '2026');
        $this->vacation('2026-03-02', '2026-03-05');
        $this->book(-10, '2027-01-15');

        self::assertSame([46.0, 26.0, 0.0], $this->account(2027, '2027-03-31'));
        self::assertSame([30.0, 26.0, 16.0], $this->account(2027, '2027-04-01'));
    }

    /** Leftover days booked by hand and taken back again change nothing. */
    public function testReversedBooking(): void
    {
        $this->set(self::FROM_YEAR, '2026');
        $this->vacation('2026-03-02', '2026-03-05');
        $this->book(26, '2027-01-04');
        $this->book(-26, '2027-01-15');

        self::assertSame([30.0, 26.0, 26.0], $this->account(2027, '2027-04-01'));
    }

    public function testDeductionAfterDeadline(): void
    {
        $this->set(self::FROM_YEAR, '2026');
        $this->vacation('2026-03-02', '2026-03-05');
        $this->book(-10, '2027-04-01');

        self::assertSame([20.0, 26.0, 26.0], $this->account(2027, '2027-04-01'));
    }

    public function testPartialYearOfContract(): void
    {
        $this->set(self::FROM_YEAR, '2026');
        $this->user->setWorkStartingDay(new \DateTimeImmutable('2026-10-01'));
        $this->vacation('2026-11-02', '2026-11-03');

        // 3 of 12 months: 7.5 days, 2 taken
        self::assertSame([35.5, 5.5, 0.0], $this->account(2027, '2027-01-15'));
    }

    public function testOverdrawnYearCarriesNothing(): void
    {
        $this->set(self::FROM_YEAR, '2026');
        $this->user->setHolidaysPerYear(3);
        $this->vacation('2026-03-02', '2026-03-05');

        self::assertSame([3.0, 0.0, 0.0], $this->account(2027, '2027-01-15'));
    }

    public function testWithoutDeadlineDaysAddUp(): void
    {
        $this->set(self::FROM_YEAR, '2026');
        $this->set(self::UNTIL_MONTH, self::NEVER);
        $this->vacation('2026-03-02', '2026-03-05');
        $this->vacation('2027-03-01', '2027-03-04');

        self::assertSame([82.0, 52.0, 0.0], $this->account(2028, '2028-12-31'));
    }

    /** With the deadline in December, days live one more year and no longer. */
    public function testDecemberDeadlineDoesNotAddUp(): void
    {
        $this->set(self::FROM_YEAR, '2026');
        $this->set(self::UNTIL_MONTH, '12');
        $this->vacation('2026-03-02', '2026-03-05');
        $this->vacation('2027-03-01', '2027-03-04');

        self::assertSame([52.0, 26.0, 0.0], $this->account(2027, '2027-12-31'));
        // The 4 days of 2027 used carried ones; its own 30 are left
        self::assertSame([60.0, 30.0, 0.0], $this->account(2028, '2028-01-15'));
    }

    private function set(string $key, string $value): void
    {
        $this->settings->set($key, $value);
    }

    private function book(float $days, string $date): void
    {
        $this->store((new ManualBooking())
            ->setUser($this->user)
            ->setKind(ManualBookingKind::HOLIDAY)
            ->setAmountDays($days)
            ->setBookingDate(new \DateTimeImmutable($date))
            ->setComment('Correction'));
    }

    private function vacation(string $start, string $end): void
    {
        $this->store((new Absence())
            ->setUser($this->user)
            ->setType(AbsenceType::VACATION)
            ->setStatus(AbsenceStatus::APPROVED)
            ->setStartDate(new \DateTimeImmutable($start))
            ->setEndDate(new \DateTimeImmutable($end)));
    }

    /** @return array{float, float, float} days left, carried from the year before, expired of these */
    private function account(int $year, string $today): array
    {
        $data = $this->service(WorkingTimeCalculator::class)->calculateYear($this->user, $year, new \DateTimeImmutable($today));

        return [$data['vacationBalance'], $data['vacationCarried'], $data['vacationExpired']];
    }
}
