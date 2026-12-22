<?php

namespace KimaiPlugin\HolidayBundle\Twig;

use App\Entity\User;
use KimaiPlugin\HolidayBundle\Service\MonthLockService;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Kimai renders the working times page itself, so the overridden template asks for the locked months,
 * e.g. holiday_month_locks(user, 2026)[3] is true when March is locked.
 */
final class MonthLockExtension extends AbstractExtension
{
    public function __construct(private readonly MonthLockService $monthLockService)
    {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('holiday_month_locks', $this->monthLockService->getLocksMap(...))];
    }
}
