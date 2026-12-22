<?php

namespace KimaiPlugin\HolidayBundle\EventSubscriber;

use App\Entity\User;
use App\Event\WorkingTimeYearEvent;
use App\WorkingTime\Model\Day;
use App\WorkingTime\Model\DayAddon;
use KimaiPlugin\HolidayBundle\Entity\Absence;
use KimaiPlugin\HolidayBundle\Entity\PublicHoliday;
use KimaiPlugin\HolidayBundle\Enum\AbsenceType;
use KimaiPlugin\HolidayBundle\Enum\CalculationMode;
use KimaiPlugin\HolidayBundle\Repository\AbsenceRepository;
use KimaiPlugin\HolidayBundle\Repository\PublicHolidayRepository;
use KimaiPlugin\HolidayBundle\Service\AbsenceTimesheetService;
use KimaiPlugin\HolidayBundle\Service\AbsenceWorkdayHelper;
use KimaiPlugin\HolidayBundle\Service\HolidayConfiguration;
use KimaiPlugin\HolidayBundle\Service\UserWorkContract;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Injects approved absences and public holidays into Kimai's built-in Arbeitszeiten year view.
 * Past/today days affect Soll/Ist; future days are shown as markers only (icons) so month totals stay correct.
 */
class WorkingTimeYearSubscriber implements EventSubscriberInterface
{
    public const PUBLIC_HOLIDAY_ICON = 'public-holiday';

    public function __construct(
        private readonly AbsenceRepository $absenceRepository,
        private readonly PublicHolidayRepository $publicHolidayRepository,
        private readonly UserWorkContract $userWorkContract,
        private readonly HolidayConfiguration $configuration,
        private readonly TranslatorInterface $translator,
        private readonly AbsenceWorkdayHelper $workdayHelper,
        private readonly AbsenceTimesheetService $absenceTimesheetService,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            WorkingTimeYearEvent::class => ['onWorkingTimeYear', 100],
        ];
    }

    public function onWorkingTimeYear(WorkingTimeYearEvent $event): void
    {
        $year = $event->getYear();
        $user = $year->getUser();
        $until = $event->getUntil();
        $yearStart = \DateTimeImmutable::createFromInterface($year->getYear())->modify('first day of January')->setTime(0, 0);
        $yearEnd = $yearStart->modify('last day of December')->setTime(23, 59, 59);

        $absences = $this->absenceRepository->findApprovedBetween($user, $yearStart, $yearEnd);
        // Auto-created absence timesheets are already part of Kimai's "Ist"; do not credit those days twice.
        $absenceTimesheetDays = $absences !== []
            ? $this->absenceTimesheetService->getAbsenceTimesheetDays($user, $yearStart, $yearEnd)
            : [];

        $publicHolidays = [];
        $group = $this->userWorkContract->getPublicHolidayGroup($user);
        if ($group !== null) {
            foreach ($this->publicHolidayRepository->findByGroupAndYear($group, (int) $yearStart->format('Y')) as $ph) {
                $key = $ph->getDate()?->format('Y-m-d');
                if ($key !== null) {
                    $publicHolidays[$key] = $ph;
                }
            }
        }

        foreach ($year->getMonths() as $month) {
            foreach ($month->getDays() as $day) {
                if ($day->getWorkingTime() === null || $day->isLocked()) {
                    continue;
                }

                $dayDate = $day->getDay();
                $holiday = $publicHolidays[$dayDate->format('Y-m-d')] ?? null;
                $dayAbsences = array_filter(
                    $absences,
                    fn (Absence $absence): bool => $absence->coversDate($dayDate) && $this->workdayHelper->isAbsenceApplicableDay($user, $dayDate)
                );
                if ($dayAbsences === [] && $holiday === null) {
                    continue;
                }

                $this->addDay($user, $day, $dayAbsences, $holiday, $until, $absenceTimesheetDays);
            }
        }
    }

    /**
     * @param Absence[] $absences applicable on this day
     * @param array<int, array<string, int>> $absenceTimesheetDays
     */
    private function addDay(User $user, Day $day, array $absences, ?PublicHoliday $holiday, \DateTimeInterface $until, array $absenceTimesheetDays): void
    {
        $date = $day->getDay();
        $target = $this->userWorkContract->getExpectedSecondsForDate($user, $date);
        if ($target <= 0) {
            return;
        }

        // Kimai leaves expected=0 for days after "now"; restore contract hours for future markers.
        $workingTime = $day->getWorkingTime();
        $isFuture = $date > $until;
        if ($isFuture && $workingTime->getExpectedTime() <= 0) {
            $workingTime->setExpectedTime($target);
        }

        // Before the first addon: Kimai adds the time of addons to the actual time.
        $worked = $workingTime->getActualTime();

        foreach ($absences as $absence) {
            $type = $absence->getType();
            $title = $this->translator->trans($type->label(), [], 'messages');
            $generated = $absenceTimesheetDays[$absence->getId()][$date->format('Y-m-d')] ?? null;

            // Marker only: time off changes nothing, a generated entry is already part of the actual time.
            if ($type === AbsenceType::TIME_OFF || $generated !== null) {
                $day->addAddon(new DayAddon($title, 0, $generated ?? $target, $type->icon()));
                continue;
            }

            $seconds = $this->workdayHelper->absenceSeconds($user, $absence, $date, $worked);
            $this->addCredit($day, $title, $seconds, $type->icon(), $this->configuration->getCalculationMode($type), $isFuture);
        }

        if ($holiday !== null) {
            $title = $holiday->getName() ?? $this->translator->trans('holiday.menu.public_holidays', [], 'messages');
            $seconds = $this->workdayHelper->holidaySeconds($user, $date);
            $this->addCredit($day, $title, $seconds, self::PUBLIC_HOLIDAY_ICON, $this->configuration->getPublicHolidayCalculationMode(), $isFuture);
        }
    }

    /** Adds the seconds to the actual time, or takes them off the target. */
    private function addCredit(Day $day, string $title, int $seconds, string $icon, CalculationMode $mode, bool $isFuture): void
    {
        if ($seconds <= 0) {
            return;
        }

        if ($mode === CalculationMode::REDUCE) {
            $workingTime = $day->getWorkingTime();
            $workingTime->setExpectedTime(max(0, $workingTime->getExpectedTime() - $seconds));
        }

        // Future days are a preview: never inflate the actual time.
        $credited = $mode === CalculationMode::COMPENSATE && !$isFuture ? $seconds : 0;
        $day->addAddon(new DayAddon($title, $credited, $seconds, $icon));
    }
}
