<?php

namespace KimaiPlugin\HolidayBundle\Service;

use App\Entity\User;
use KimaiPlugin\HolidayBundle\Entity\Absence;
use KimaiPlugin\HolidayBundle\Enum\AbsenceType;
use KimaiPlugin\HolidayBundle\Repository\AbsenceRepository;
use KimaiPlugin\HolidayBundle\Repository\ManualBookingRepository;
use KimaiPlugin\HolidayBundle\Repository\WorkedTimeRepository;

/**
 * The vacation days of a user in a year, with those left from the year before.
 *
 *   2026: 30 days, 4 taken ── 26 left ──► 2027: 26 carried + 30 new
 *                                         3 taken by 31 March: 23 of the 26 expire
 *
 * Carried days are worked out anew each time, nothing is stored.
 */
class VacationAccount
{
    public function __construct(
        private readonly UserWorkContract $contract,
        private readonly AbsenceRepository $absences,
        private readonly ManualBookingRepository $bookings,
        private readonly WorkedTimeRepository $workedTimes,
        private readonly HolidayConfiguration $configuration,
        private readonly AbsenceWorkdayHelper $workdays,
    ) {
    }

    /**
     * The entitlement includes the carried days that have not expired on $today.
     *
     * @return array{vacationUsed: float, vacationEntitlement: float, vacationBalance: float, vacationCarried: float, vacationExpired: float, vacationCarriedUntil: \DateTimeImmutable|null}
     */
    public function forYear(User $user, int $year, \DateTimeInterface $today): array
    {
        $absences = $this->findAbsences($user, $year);
        $carried = $this->carriedInto($user, $year);
        $until = $carried > 0 ? $this->deadline($year) : null;

        // Days taken or booked off up to the deadline use carried days first; the rest of them expires
        $expired = 0.0;
        if ($until !== null && $today->format('Y-m-d') > $until->format('Y-m-d')) {
            $bookedOff = max(0.0, -$this->bookings->sumHolidayDaysInYear($user, $year, $until));
            $expired = max(0.0, $carried - $this->countVacation($absences, $year, $until) - $bookedOff);
        }

        $used = $this->countVacation($absences, $year);
        $entitlement = $this->contract->getVacationDaysPerYear($user, $year)
            + $this->bookings->sumHolidayDaysInYear($user, $year)
            + $carried - $expired;

        return [
            'vacationUsed' => $used,
            'vacationEntitlement' => $entitlement,
            'vacationBalance' => $entitlement - $used,
            'vacationCarried' => $carried,
            'vacationExpired' => $expired,
            'vacationCarriedUntil' => $until,
        ];
    }

    private function carriedInto(User $user, int $year): float
    {
        $previous = $year - 1;
        $first = $this->configuration->getCarryOverFromYear();
        if ($first === null || $previous < $first || !$this->hasData($user, $previous)) {
            return 0.0;
        }

        // On 1 January a deadline in December has passed, too
        $closing = $this->forYear($user, $previous, new \DateTimeImmutable(sprintf('%d-01-01', $year)));
        $left = max(0.0, $closing['vacationBalance']);
        $max = $this->configuration->getCarryOverMaxDays();

        return $max === null ? $left : min($left, (float) $max);
    }

    /** A year nobody recorded anything in would leave its whole entitlement. */
    private function hasData(User $user, int $year): bool
    {
        [$from, $to] = $this->range($year);

        return $this->workedTimes->hasEntries($user, $from, $to)
            || $this->findAbsences($user, $year) !== []
            || $this->bookings->findByUserAndYear($user, $year) !== [];
    }

    private function deadline(int $year): ?\DateTimeImmutable
    {
        $month = $this->configuration->getCarryOverUntilMonth();

        return $month === null ? null : new \DateTimeImmutable(sprintf('last day of %d-%02d', $year, $month));
    }

    /** @return Absence[] approved ones of every type */
    private function findAbsences(User $user, int $year): array
    {
        return $this->absences->findApprovedBetween($user, ...$this->range($year));
    }

    /** @return array{\DateTimeImmutable, \DateTimeImmutable} */
    private function range(int $year): array
    {
        return [new \DateTimeImmutable(sprintf('%d-01-01', $year)), new \DateTimeImmutable(sprintf('%d-12-31', $year))];
    }

    /** @param Absence[] $absences */
    private function countVacation(array $absences, int $year, ?\DateTimeImmutable $until = null): float
    {
        $days = 0.0;
        foreach ($absences as $absence) {
            if ($absence->getType() === AbsenceType::VACATION) {
                $days += $this->workdays->countDays($absence, $year, $until);
            }
        }

        return $days;
    }
}
