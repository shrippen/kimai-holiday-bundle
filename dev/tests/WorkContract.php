<?php

declare(strict_types=1);

namespace KimaiPlugin\HolidayBundle\Tests;

use App\Entity\User;
use App\WorkingTime\Mode\WorkingTimeModeDay;

/** The contract of every test user: 8 hours from Monday to Friday. */
trait WorkContract
{
    private function setWorkdays(User $user): void
    {
        $hours = 8 * 3600;
        $user->setWorkContractMode(WorkingTimeModeDay::ID);
        $user->setWorkHoursMonday($hours);
        $user->setWorkHoursTuesday($hours);
        $user->setWorkHoursWednesday($hours);
        $user->setWorkHoursThursday($hours);
        $user->setWorkHoursFriday($hours);
    }
}
