<?php

namespace KimaiPlugin\HolidayBundle\Service;

use App\Configuration\SystemConfiguration;
use KimaiPlugin\HolidayBundle\Enum\AbsenceType;
use KimaiPlugin\HolidayBundle\Enum\CalculationMode;

class HolidayConfiguration
{
    public const CARRY_OVER_DEFAULT_MONTH = 3;
    public const CARRY_OVER_NEVER = 0;

    public function __construct(private readonly SystemConfiguration $configuration)
    {
    }

    public function isCommentRequired(): bool
    {
        return (bool) ($this->configuration->find('holiday.absence_comment_required') ?? false);
    }

    public function allowHalfDayVacation(): bool
    {
        $value = $this->configuration->find('holiday.allow_half_day_vacation');

        return $value === null ? true : (bool) $value;
    }

    public function restrictTimesheetsToWorkdays(): bool
    {
        return (bool) ($this->configuration->find('holiday.restrict_timesheets_to_workdays') ?? false);
    }

    // Whether the absence page asks for a newer plugin version (in the browser, see kit.update_hint).
    public function isUpdateCheck(): bool
    {
        return (bool) ($this->configuration->find('holiday.update_check') ?? true);
    }

    /** The first year whose vacation left moves to the next one; null: nothing moves. */
    public function getCarryOverFromYear(): ?int
    {
        return $this->findInt('holiday.carry_over_from_year');
    }

    /** null: no limit */
    public function getCarryOverMaxDays(): ?int
    {
        return $this->findInt('holiday.carry_over_max_days');
    }

    /** Carried days expire at the end of this month, March unless set; null: never. */
    public function getCarryOverUntilMonth(): ?int
    {
        $month = $this->findInt('holiday.carry_over_until_month') ?? self::CARRY_OVER_DEFAULT_MONTH;

        return $month === self::CARRY_OVER_NEVER ? null : $month;
    }

    private function findInt(string $key): ?int
    {
        $value = $this->configuration->find($key);

        return $value !== null && $value !== '' ? (int) $value : null;
    }

    public function getAbsenceProjectId(): ?int
    {
        $id = $this->configuration->find('holiday.absence_project_id');

        return $id !== null && $id !== '' ? (int) $id : null;
    }

    public function getAbsenceActivityId(): ?int
    {
        $id = $this->configuration->find('holiday.absence_activity_id');

        return $id !== null && $id !== '' ? (int) $id : null;
    }

    public function getCalculationMode(AbsenceType|string $type): CalculationMode
    {
        $key = $type instanceof AbsenceType ? $type->value : $type;
        $value = $this->configuration->find('holiday.calculation_mode_' . $key);

        if ($value === CalculationMode::REDUCE->value) {
            return CalculationMode::REDUCE;
        }

        return CalculationMode::COMPENSATE;
    }

    public function getPublicHolidayCalculationMode(): CalculationMode
    {
        $value = $this->configuration->find('holiday.calculation_mode_public_holiday');

        if ($value === CalculationMode::REDUCE->value) {
            return CalculationMode::REDUCE;
        }

        return CalculationMode::COMPENSATE;
    }
}
