<?php

declare(strict_types=1);

namespace KimaiPlugin\HolidayBundle\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Target hours of a day and the vacation entitlement of a year from the contract.
 */
final class UserWorkContractTest extends TestCase
{
    use CalculationFixture;

    public function testNoTargetOutsideTheContract(): void
    {
        $user = $this->user();
        $user->setWorkStartingDay(new \DateTimeImmutable('2026-03-03'));
        $user->setLastWorkingDay(new \DateTimeImmutable('2026-03-05'));
        $contract = $this->contract();

        $hours = [];
        foreach (['2026-03-02', '2026-03-03', '2026-03-05', '2026-03-06'] as $day) {
            $hours[] = $contract->getExpectedSecondsForDate($user, new \DateTimeImmutable($day)) / self::HOUR;
        }

        self::assertSame([0, 8, 8, 0], $hours);
    }

    /** @return iterable<string, array{string|null, string|null, float}> first day, last day, days of 30 in 2026 */
    public static function contracts(): iterable
    {
        yield 'open contract' => [null, null, 30.0];
        yield 'whole year' => ['2026-01-01', '2026-12-31', 30.0];
        yield 'starts in July' => ['2026-07-01', null, 15.0];
        yield 'month begun does not count' => ['2026-07-02', null, 12.5];
        yield 'ends in March' => [null, '2026-03-31', 7.5];
        yield 'ends before the last of the month' => [null, '2026-03-30', 5.0];
        yield 'starts after the year' => ['2027-01-01', null, 0.0];
    }

    #[DataProvider('contracts')]
    public function testVacationOfAPartialYear(?string $first, ?string $last, float $days): void
    {
        $user = $this->user();
        $user->setHolidaysPerYear(30);
        $user->setWorkStartingDay($first === null ? null : new \DateTimeImmutable($first));
        $user->setLastWorkingDay($last === null ? null : new \DateTimeImmutable($last));

        self::assertSame($days, $this->contract()->getVacationDaysPerYear($user, 2026));
    }

    public function testVacationIsRoundedUpToHalfDays(): void
    {
        $user = $this->user();
        $user->setHolidaysPerYear(25);
        $user->setWorkStartingDay(new \DateTimeImmutable('2026-06-01'));

        // 25 × 7/12 = 14.58
        self::assertSame(15.0, $this->contract()->getVacationDaysPerYear($user, 2026));
    }
}
