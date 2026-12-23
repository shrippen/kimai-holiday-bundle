<?php

namespace KimaiPlugin\HolidayBundle\EventSubscriber\Actions;

use App\Event\PageActionsEvent;
use App\EventSubscriber\Actions\AbstractActionsSubscriber;
use App\WorkingTime\Model\Month;
use KimaiPlugin\HolidayBundle\Service\MonthLockService;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Row menu of a month on Kimai's working times (/contract) page: lock or unlock its absences
 * (core template contract/status.html.twig, action "contract_month", payload {year: Year, month: Month}).
 */
final class ContractMonthSubscriber extends AbstractActionsSubscriber
{
    public function __construct(
        AuthorizationCheckerInterface $auth,
        UrlGeneratorInterface $urlGenerator,
        private readonly MonthLockService $monthLockService,
    ) {
        parent::__construct($auth, $urlGenerator);
    }

    public static function getActionName(): string
    {
        return 'contract_month';
    }

    public function onActions(PageActionsEvent $event): void
    {
        $month = $event->getPayload()['month'] ?? null;
        if (!$month instanceof Month) {
            return;
        }

        $user = $month->getUser();
        $year = (int) $month->getMonth()->format('Y');
        $number = (int) $month->getMonth()->format('n');
        $locked = $this->monthLockService->getLocksMap($user, $year)[$number];

        // Same permissions as the two routes
        if (!$this->isGranted($locked ? 'unlock_times_contract' : 'approve_times_contract')) {
            return;
        }

        $action = $locked ? 'unlock' : 'lock';
        $event->addAction('holiday_' . $action, [
            'url' => $this->path('holiday_month_' . $action, ['year' => $year, 'month' => $number, 'user' => $user->getId()]),
            'class' => 'modal-ajax-form',
            'title' => 'holiday.month_lock.' . $action,
            'translation_domain' => 'messages',
        ]);
    }
}
