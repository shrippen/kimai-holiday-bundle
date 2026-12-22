<?php

declare(strict_types=1);

namespace KimaiPlugin\HolidayBundle\Tests;

use App\Entity\User;
use App\WorkingTime\Mode\WorkingTimeModeDay;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Runs in the installed Kimai with its real database; every test is rolled back.
 */
abstract class DatabaseTestCase extends TestCase
{
    protected TestKernel $kernel;
    protected EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->kernel = new TestKernel('prod', false);
        $this->kernel->boot();
        $this->entityManager = $this->kernel->getContainer()->get('doctrine')->getManager();

        $connection = $this->entityManager->getConnection();
        $connection->setNestTransactionsWithSavepoints(true);
        $connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->entityManager->getConnection()->rollBack();
        $this->kernel->shutdown();
        restore_exception_handler();
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    protected function service(string $id): object
    {
        return $this->kernel->getContainer()->get($id);
    }

    /** A stored user with 8 hours from Monday to Friday. */
    protected function createUser(string $name): User
    {
        $hours = 8 * 3600;
        $user = new User();
        $user->setUserIdentifier($name);
        $user->setEmail($name . '@example.test');
        $user->setPassword('unused');
        $user->setWorkContractMode(WorkingTimeModeDay::ID);
        $user->setWorkHoursMonday($hours);
        $user->setWorkHoursTuesday($hours);
        $user->setWorkHoursWednesday($hours);
        $user->setWorkHoursThursday($hours);
        $user->setWorkHoursFriday($hours);
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }
}
