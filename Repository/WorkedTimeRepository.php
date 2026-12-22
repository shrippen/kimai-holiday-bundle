<?php

namespace KimaiPlugin\HolidayBundle\Repository;

use App\Entity\Timesheet;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Hours booked in Kimai's timesheets.
 */
class WorkedTimeRepository
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * Seconds per day in the user's time zone, as Kimai's working time page adds them up: without running entries.
     *
     * @return array<string, int> Y-m-d => seconds
     */
    public function findSecondsByDay(User $user, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $rows = $this->entityManager->createQueryBuilder()
            ->select('DATE(t.date) AS day', 'COALESCE(SUM(t.duration), 0) AS seconds')
            ->from(Timesheet::class, 't')
            ->andWhere('t.user = :user')
            ->andWhere('t.end IS NOT NULL')
            ->andWhere('t.date BETWEEN :from AND :to')
            ->setParameter('user', $user)
            ->setParameter('from', $from->format('Y-m-d'))
            ->setParameter('to', $to->format('Y-m-d'))
            ->groupBy('day')
            ->getQuery()
            ->getArrayResult();

        return array_map(intval(...), array_column($rows, 'seconds', 'day'));
    }

    public function hasEntries(User $user, \DateTimeInterface $from, \DateTimeInterface $to): bool
    {
        return $this->findSecondsByDay($user, $from, $to) !== [];
    }
}
