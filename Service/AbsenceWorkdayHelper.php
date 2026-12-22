<?php

namespace KimaiPlugin\HolidayBundle\Service;

use App\Entity\User;
use KimaiPlugin\HolidayBundle\Entity\Absence;
use KimaiPlugin\HolidayBundle\Enum\AbsenceType;
use KimaiPlugin\HolidayBundle\Repository\PublicHolidayRepository;

/**
 * Absence days only count on contractual workdays — never on weekends (Sat/Sun),
 * never on days with 0 expected hours (e.g. configured non-working weekdays)
 * and never on full-day public holidays of the user's holiday group.
 * Also says how many seconds an absence or a public holiday covers on such a day.
 */
class AbsenceWorkdayHelper
{
    /** @var array<string, array<string, float>> "groupId-year" => public holiday dates => 1.0 or 0.5 (half) */
    private array $publicHolidayCache = [];

    public function __construct(
        private readonly UserWorkContract $userWorkContract,
        private readonly PublicHolidayRepository $publicHolidayRepository,
    ) {
    }

    public function isWeekend(\DateTimeInterface $date): bool
    {
        $n = (int) ($date instanceof \DateTimeImmutable ? $date : \DateTimeImmutable::createFromInterface($date))->format('N');

        return $n >= 6;
    }

    /**
     * Whether an absence should apply on this calendar day (contracts, ICS, Urlaubskonto).
     */
    public function isAbsenceApplicableDay(User $user, \DateTimeInterface $date): bool
    {
        if ($this->isWeekend($date)) {
            return false;
        }

        if ($this->userWorkContract->getExpectedSecondsForDate($user, $date) <= 0) {
            return false;
        }

        return !$this->isFullDayPublicHoliday($user, $date);
    }

    public function isFullDayPublicHoliday(User $user, \DateTimeInterface $date): bool
    {
        return $this->publicHolidayPart($user, $date) === 1.0;
    }

    /**
     * Seconds an absence covers on an applicable day: credited or taken off the target, depending on the
     * calculation mode. The one place for this rule.
     *
     * A half public holiday covers its half first; sickness covers at most what is still missing after work:
     *
     *   target 8 h | half public holiday 4 h | worked 3 h | sick 1 h |
     *   target 8 h | worked 6 h | half day sick 2 h (not 4 h) |
     */
    public function absenceSeconds(User $user, Absence $absence, \DateTimeInterface $date, int $worked): int
    {
        if ($absence->getType() === AbsenceType::OTHER && $absence->getDuration() !== null) {
            return $absence->getDuration();
        }

        $target = $this->userWorkContract->getExpectedSecondsForDate($user, $date);
        $missing = $target - $this->holidaySeconds($user, $date);
        if (\in_array($absence->getType(), [AbsenceType::SICKNESS, AbsenceType::SICKNESS_RELATIVE], true)) {
            $missing = max(0, $missing - $worked);
        }

        return min($absence->isHalfDay() ? intdiv($target, 2) : $target, $missing);
    }

    /** Seconds of the target a public holiday of the user's group covers on this day. */
    public function holidaySeconds(User $user, \DateTimeInterface $date): int
    {
        return (int) floor($this->userWorkContract->getExpectedSecondsForDate($user, $date) * $this->publicHolidayPart($user, $date));
    }

    /** 1.0 on a public holiday, 0.5 on a half one, 0.0 otherwise. */
    private function publicHolidayPart(User $user, \DateTimeInterface $date): float
    {
        $group = $this->userWorkContract->getPublicHolidayGroup($user);
        if ($group === null || $group->getId() === null) {
            return 0.0;
        }

        $year = (int) $date->format('Y');
        $cacheKey = $group->getId() . '-' . $year;
        if (!isset($this->publicHolidayCache[$cacheKey])) {
            $this->publicHolidayCache[$cacheKey] = [];
            foreach ($this->publicHolidayRepository->findByGroupAndYear($group, $year) as $holiday) {
                $day = $holiday->getDate()?->format('Y-m-d');
                if ($day !== null) {
                    $this->publicHolidayCache[$cacheKey][$day] = max($holiday->isHalfDay() ? 0.5 : 1.0, $this->publicHolidayCache[$cacheKey][$day] ?? 0.0);
                }
            }
        }

        return $this->publicHolidayCache[$cacheKey][$date->format('Y-m-d')] ?? 0.0;
    }

    /**
     * Workdays covered by the absence (half-day = 0.5 per applicable day).
     * Optionally limit to a calendar year for Urlaubskonto, and in it to the days up to $until.
     */
    public function countDays(Absence $absence, ?int $year = null, ?\DateTimeImmutable $until = null): float
    {
        $user = $absence->getUser();
        $cursor = $absence->getStartDate();
        $end = $absence->getEndDate();
        if ($user === null || $cursor === null || $end === null) {
            return 0.0;
        }
        $end = $until !== null ? min($end, $until) : $end;

        $used = 0.0;
        while ($cursor <= $end) {
            if (($year === null || (int) $cursor->format('Y') === $year) && $this->isAbsenceApplicableDay($user, $cursor)) {
                $used += $absence->isHalfDay() ? 0.5 : 1.0;
            }
            $cursor = $cursor->modify('+1 day');
        }

        return $used;
    }

    /**
     * Contiguous applicable-day ranges as [start, end] inclusive dates (for ICS / calendar).
     *
     * @return list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}>
     */
    public function applicableRanges(Absence $absence): array
    {
        $user = $absence->getUser();
        $cursor = $absence->getStartDate();
        $end = $absence->getEndDate();
        if ($user === null || $cursor === null || $end === null) {
            return [];
        }

        $ranges = [];
        $rangeStart = null;
        $rangeEnd = null;

        while ($cursor <= $end) {
            if ($this->isAbsenceApplicableDay($user, $cursor)) {
                if ($rangeStart === null) {
                    $rangeStart = $cursor;
                }
                $rangeEnd = $cursor;
            } elseif ($rangeStart !== null && $rangeEnd !== null) {
                $ranges[] = [$rangeStart, $rangeEnd];
                $rangeStart = null;
                $rangeEnd = null;
            }
            $cursor = $cursor->modify('+1 day');
        }

        if ($rangeStart !== null && $rangeEnd !== null) {
            $ranges[] = [$rangeStart, $rangeEnd];
        }

        return $ranges;
    }
}
