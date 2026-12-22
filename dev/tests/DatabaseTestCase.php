<?php

declare(strict_types=1);

namespace KimaiPlugin\HolidayBundle\Tests;

use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Project;
use App\Entity\Timesheet;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Runs in the installed Kimai with its real database; every test is rolled back.
 */
abstract class DatabaseTestCase extends TestCase
{
    use WorkContract;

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
        $user = new User();
        $user->setUserIdentifier($name);
        $user->setEmail($name . '@example.test');
        $user->setPassword('unused');
        $this->setWorkdays($user);
        $this->store($user);

        return $user;
    }

    /** @return array{Project, Activity} */
    protected function createProject(): array
    {
        $customer = new Customer('Studio');
        $customer->setCountry('DE');
        $customer->setTimezone('Europe/Berlin');
        $project = (new Project())->setName('Internal');
        $project->setCustomer($customer);
        $activity = (new Activity())->setName('Work');
        $this->store($customer, $project, $activity);

        return [$project, $activity];
    }

    /**
     * An unsaved entry from 8:00, e.g. timesheet($user, $this->createProject(), '2026-03-02', 3).
     *
     * @param array{Project, Activity} $project
     */
    protected function timesheet(User $user, array $project, string $day, float $hours): Timesheet
    {
        $begin = new \DateTime($day . ' 08:00');
        $seconds = (int) ($hours * 3600);
        $timesheet = (new Timesheet())->setUser($user)->setProject($project[0])->setActivity($project[1])->setBegin($begin);
        $timesheet->setEnd((clone $begin)->modify(sprintf('+%d seconds', $seconds)));
        $timesheet->setDuration($seconds);

        return $timesheet;
    }

    protected function store(object ...$entities): void
    {
        array_map($this->entityManager->persist(...), $entities);
        $this->entityManager->flush();
    }
}
