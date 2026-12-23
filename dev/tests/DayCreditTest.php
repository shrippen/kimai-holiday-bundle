<?php

declare(strict_types=1);

namespace KimaiPlugin\HolidayBundle\Tests;

use KimaiPlugin\HolidayBundle\Entity\PublicHoliday;
use KimaiPlugin\HolidayBundle\Enum\AbsenceType;
use KimaiPlugin\HolidayBundle\Enum\CalculationMode;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What an absence or a public holiday does to target and actual hours of one day (8 hours target).
 */
final class DayCreditTest extends CalculationTestCase
{
    private const MONDAY = '2026-03-02';
    private const SATURDAY = '2026-03-07';

    /**
     * @return iterable<string, array{AbsenceType, float, float, float, float}> type, worked hours,
     *                                                                         actual (compensate), target and actual (reduce)
     */
    public static function fullDays(): iterable
    {
        yield 'vacation' => [AbsenceType::VACATION, 0, 8, 0, 0];
        yield 'vacation with work adds up' => [AbsenceType::VACATION, 3, 11, 0, 3];
        yield 'sickness' => [AbsenceType::SICKNESS, 0, 8, 0, 0];
        yield 'sickness fills up the day' => [AbsenceType::SICKNESS, 3, 8, 3, 3];
        yield 'sickness after a long day' => [AbsenceType::SICKNESS, 9, 9, 8, 9];
        yield 'sick relative fills up the day' => [AbsenceType::SICKNESS_RELATIVE, 3, 8, 3, 3];
        yield 'other' => [AbsenceType::OTHER, 0, 8, 0, 0];
        yield 'time off in lieu changes nothing' => [AbsenceType::TIME_OFF, 0, 0, 8, 0];
    }

    #[DataProvider('fullDays')]
    public function testFullDay(AbsenceType $type, float $worked, float $actual, float $reducedTarget, float $reducedActual): void
    {
        $user = $this->user();
        $absence = $this->absence($user, $type, self::MONDAY);

        self::assertSame([8.0, $actual], $this->hours(CalculationMode::COMPENSATE, $worked, [$absence]));
        self::assertSame([$reducedTarget, $reducedActual], $this->hours(CalculationMode::REDUCE, $worked, [$absence]));
    }

    /** @return iterable<string, array{AbsenceType, float, float, float}> type, worked hours, actual (compensate), target (reduce) */
    public static function halfDays(): iterable
    {
        yield 'vacation' => [AbsenceType::VACATION, 4, 8, 4];
        yield 'sickness covers half the day' => [AbsenceType::SICKNESS, 3, 7, 4];
        yield 'sickness after half a day of work' => [AbsenceType::SICKNESS, 4, 8, 4];
        yield 'sickness covers only what is missing' => [AbsenceType::SICKNESS, 6, 8, 6];
    }

    #[DataProvider('halfDays')]
    public function testHalfDay(AbsenceType $type, float $worked, float $actual, float $reducedTarget): void
    {
        $user = $this->user();
        $absence = $this->absence($user, $type, self::MONDAY)->setHalfDay(true);

        self::assertSame([8.0, $actual], $this->hours(CalculationMode::COMPENSATE, $worked, [$absence]));
        self::assertSame([$reducedTarget, $worked], $this->hours(CalculationMode::REDUCE, $worked, [$absence]));
    }

    public function testOtherAbsenceCreditsItsDuration(): void
    {
        $absence = $this->absence($this->user(), AbsenceType::OTHER, self::MONDAY)->setDuration(2 * self::HOUR);

        self::assertSame([8.0, 8.0], $this->hours(CalculationMode::COMPENSATE, 6, [$absence]));
        self::assertSame([6.0, 6.0], $this->hours(CalculationMode::REDUCE, 6, [$absence]));
    }

    public function testPublicHoliday(): void
    {
        $full = $this->fullHoliday(self::MONDAY);
        $half = $this->halfHoliday(self::MONDAY);

        self::assertSame([8.0, 8.0], $this->hours(CalculationMode::COMPENSATE, 0, [], $full));
        self::assertSame([0.0, 0.0], $this->hours(CalculationMode::REDUCE, 0, [], $full));
        self::assertSame([8.0, 8.0], $this->hours(CalculationMode::COMPENSATE, 4, [], $half));
        self::assertSame([4.0, 4.0], $this->hours(CalculationMode::REDUCE, 4, [], $half));
    }

    public function testFullPublicHolidayReplacesVacation(): void
    {
        $vacation = $this->absence($this->user(), AbsenceType::VACATION, self::MONDAY);

        self::assertSame([8.0, 8.0], $this->hours(CalculationMode::COMPENSATE, 0, [$vacation], $this->fullHoliday(self::MONDAY)));
    }

    public function testWeekendGetsNoCredit(): void
    {
        $user = $this->user();
        $vacation = $this->absence($user, AbsenceType::VACATION, self::SATURDAY);
        $day = $this->calculator(CalculationMode::COMPENSATE)->calculateDay($user, new \DateTimeImmutable(self::SATURDAY), 0, [$vacation], $this->fullHoliday(self::SATURDAY));

        self::assertSame([0, 0], [$day['expected'], $day['actual']]);
    }

    public function testGeneratedTimesheetIsNotCreditedAgain(): void
    {
        $user = $this->user();
        $vacation = $this->absence($user, AbsenceType::VACATION, self::MONDAY, null, 5);
        $generated = [5 => [self::MONDAY => 8 * self::HOUR]];
        $day = $this->calculator(CalculationMode::COMPENSATE)->calculateDay($user, new \DateTimeImmutable(self::MONDAY), 8 * self::HOUR, [$vacation], null, true, $generated);

        self::assertSame([8 * self::HOUR, 8 * self::HOUR], [$day['expected'], $day['actual']]);
    }

    public function testFutureDayStaysOutOfTheBalance(): void
    {
        $user = $this->user();
        $vacation = $this->absence($user, AbsenceType::VACATION, self::MONDAY);
        $day = $this->calculator(CalculationMode::COMPENSATE)->calculateDay($user, new \DateTimeImmutable(self::MONDAY), 0, [$vacation], null, false);

        self::assertSame([0, 0, true], [$day['expected'], $day['actual'], $day['marker']]);
    }

    /**
     * Target and actual hours of the Monday.
     *
     * @return array{float, float}
     */
    private function hours(CalculationMode $mode, float $worked, array $absences, ?PublicHoliday $holiday = null): array
    {
        $day = $this->calculator($mode, $holiday === null ? [] : [$holiday])->calculateDay(
            $this->user(),
            new \DateTimeImmutable(self::MONDAY),
            (int) ($worked * self::HOUR),
            $absences,
            $holiday
        );

        return [(float) ($day['expected'] / self::HOUR), (float) ($day['actual'] / self::HOUR)];
    }
}
