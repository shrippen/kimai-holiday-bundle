<?php

declare(strict_types=1);

namespace KimaiPlugin\HolidayBundle\Tests;

use KimaiPlugin\HolidayBundle\Enum\AbsenceType;
use PHPUnit\Framework\TestCase;

/**
 * How many days an absence counts.
 */
final class AbsenceWorkdayHelperTest extends TestCase
{
    use CalculationFixture;

    public function testWeekendDoesNotCount(): void
    {
        // Friday to Monday
        $absence = $this->absence($this->user(), AbsenceType::VACATION, '2026-03-06', '2026-03-09');

        self::assertSame(2.0, $this->workdays()->countDays($absence));
    }

    public function testHalfDays(): void
    {
        $absence = $this->absence($this->user(), AbsenceType::VACATION, '2026-03-02', '2026-03-04')->setHalfDay(true);

        self::assertSame(1.5, $this->workdays()->countDays($absence));
    }

    public function testDayWithoutHoursDoesNotCount(): void
    {
        $user = $this->user();
        $user->setWorkHoursWednesday(0);

        self::assertSame(4.0, $this->workdays()->countDays($this->absence($user, AbsenceType::VACATION, '2026-03-02', '2026-03-06')));
    }

    public function testOnlyFullPublicHolidayDoesNotCount(): void
    {
        $workdays = $this->workdays([$this->fullHoliday('2026-03-03'), $this->halfHoliday('2026-03-04')]);

        self::assertSame(4.0, $workdays->countDays($this->absence($this->user(), AbsenceType::VACATION, '2026-03-02', '2026-03-06')));
    }

    public function testDaysOfOneYear(): void
    {
        // Wed 30 December 2026 to Mon 4 January 2027, New Year's Day is a holiday
        $absence = $this->absence($this->user(), AbsenceType::VACATION, '2026-12-30', '2027-01-04');
        $workdays = $this->workdays([$this->fullHoliday('2027-01-01')]);

        self::assertSame([2.0, 1.0, 3.0], [$workdays->countDays($absence, 2026), $workdays->countDays($absence, 2027), $workdays->countDays($absence)]);
    }

    public function testRangesSkipDaysThatDoNotCount(): void
    {
        $absence = $this->absence($this->user(), AbsenceType::VACATION, '2026-03-02', '2026-03-09');
        $ranges = $this->workdays([$this->fullHoliday('2026-03-04')])->applicableRanges($absence);
        $days = array_map(static fn (array $range): array => [$range[0]->format('m-d'), $range[1]->format('m-d')], $ranges);

        self::assertSame([['03-02', '03-03'], ['03-05', '03-06'], ['03-09', '03-09']], $days);
    }
}
