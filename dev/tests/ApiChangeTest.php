<?php

declare(strict_types=1);

namespace KimaiPlugin\HolidayBundle\Tests;

use App\Entity\User;
use KimaiPlugin\HolidayBundle\Entity\Absence;
use KimaiPlugin\HolidayBundle\Enum\AbsenceStatus;
use KimaiPlugin\HolidayBundle\Enum\AbsenceType;
use KimaiPlugin\HolidayBundle\Service\MonthLockService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * PATCH and DELETE of an absence, with the rules of the edit and delete pages.
 */
final class ApiChangeTest extends ApiTestCase
{
    private const BASE = '/api/holiday/absences';
    private const UNKNOWN_ID = 999999999;
    private const STORED = [
        'type' => 'vacation',
        'status' => 'approved',
        'startDate' => '2030-03-04',
        'endDate' => '2030-03-05',
        'halfDay' => false,
        'duration' => null,
        'comment' => 'Trip',
    ];

    /**
     * Own, member, stranger, unknown.
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function roles(): iterable
    {
        yield 'user' => [['change' => [200, 403, 403, 404], 'delete' => [204, 403, 403, 404]]];
        yield 'teamlead' => [[
            'role' => User::ROLE_TEAMLEAD,
            'change' => [200, 403, 403, 404],
            'delete' => [204, 403, 403, 404],
        ]];
        yield 'admin' => [[
            'role' => User::ROLE_ADMIN,
            'change' => [200, 200, 200, 404],
            'delete' => [204, 204, 204, 404],
        ]];
        yield 'edit_other_absence' => [[
            'grant' => 'edit_other_absence',
            'change' => [200, 200, 403, 404],
            'delete' => [204, 403, 403, 404],
        ]];
        yield 'delete_other_absence' => [[
            'grant' => 'delete_other_absence',
            'change' => [200, 403, 403, 404],
            'delete' => [204, 204, 403, 404],
        ]];
        yield 'without edit_own_absence' => [[
            'revoke' => 'edit_own_absence',
            'change' => [403, 403, 403, 404],
            'delete' => [204, 403, 403, 404],
        ]];
        yield 'without delete_own_absence' => [[
            'revoke' => 'delete_own_absence',
            'change' => [200, 403, 403, 404],
            'delete' => [403, 403, 403, 404],
        ]];
        // as on the pages: editing and deleting do not ask for "absence"
        yield 'without absence' => [[
            'revoke' => 'absence',
            'change' => [200, 403, 403, 404],
            'delete' => [204, 403, 403, 404],
        ]];
    }

    /**
     * @dataProvider roles
     * @param array<string, mixed> $case
     */
    public function testAccess(array $case): void
    {
        $ids = array_map(fn (User $user): int => $this->createAbsence($user), $this->createActors($case));
        $ids['unknown'] = self::UNKNOWN_ID;

        $actual = ['change' => [], 'delete' => []];
        foreach ($ids as $id) {
            $actual['change'][] = $this->patch($id, ['comment' => 'New'])->getStatusCode();
            $actual['delete'][] = $this->request(Request::METHOD_DELETE, self::BASE . '/' . $id)->getStatusCode();
        }

        self::assertSame(['change' => $case['change'], 'delete' => $case['delete']], $actual);
    }

    public function testPatchKeepsUnsentFields(): void
    {
        $users = $this->createActors([]);
        $id = $this->createAbsence($users['self']);

        $response = $this->patch($id, ['endDate' => '2030-03-06', 'user' => $users['member']->getId()]);

        self::assertSame(200, $response->getStatusCode());
        // a changed vacation has to be approved again
        $expected = ['status' => 'requested', 'endDate' => '2030-03-06'] + self::STORED;
        self::assertEquals($expected, $this->stored($id));
        self::assertSame($users['self']->getId(), $this->find($id)?->getUser()?->getId());
        self::assertSame('2030-03-06', json_decode((string) $response->getContent(), true)['endDate']);
    }

    public function testPatchSetsAndClears(): void
    {
        $users = $this->createActors([]);
        $id = $this->createAbsence($users['self']);

        $response = $this->patch($id, ['type' => 'other', 'halfDay' => true, 'duration' => 3600, 'comment' => null]);

        self::assertSame(200, $response->getStatusCode());
        $expected = ['type' => 'other', 'status' => 'requested', 'halfDay' => true, 'duration' => 3600, 'comment' => null];
        self::assertEquals($expected + self::STORED, $this->stored($id));

        self::assertSame(200, $this->patch($id, ['duration' => null])->getStatusCode());
        self::assertNull($this->stored($id)['duration']);
    }

    public function testDeleteRemoves(): void
    {
        $users = $this->createActors([]);
        $id = $this->createAbsence($users['self']);

        $response = $this->request(Request::METHOD_DELETE, self::BASE . '/' . $id);

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('', $response->getContent());
        self::assertNull($this->find($id));
    }

    /**
     * @return iterable<string, array{array<string, mixed>|string, string}>
     */
    public static function invalid(): iterable
    {
        // broken JSON never gets here: Kimai answers it itself
        yield 'no body' => ['', 'invalid_json'];
        yield 'no field' => ['{}', 'no_field'];
        yield 'unknown field' => [['coment' => 'New'], 'no_field'];
        yield 'date without value' => [['startDate' => null], 'no_field'];
        yield 'end before start' => [['startDate' => '2030-03-08'], 'end_before_start'];
        yield 'overlap' => [['endDate' => '2030-03-11'], 'overlap'];
        yield 'unknown type' => [['type' => 'holiday'], 'invalid_type'];
        yield 'type as list' => [['type' => ['vacation']], 'invalid_type'];
        yield 'bad start' => [['startDate' => '2030-02-30'], 'invalid_date'];
        yield 'end as number' => [['type' => 'other', 'endDate' => 20300305], 'invalid_date'];
        yield 'half day as text' => [['halfDay' => 'maybe'], 'invalid_half_day'];
        yield 'half day as list' => [['halfDay' => [true]], 'invalid_half_day'];
        yield 'duration as text' => [['duration' => 'long'], 'invalid_duration'];
        yield 'duration too long' => [['duration' => 86401], 'invalid_duration'];
        yield 'comment as number' => [['comment' => 5], 'invalid_comment'];
    }

    /**
     * @dataProvider invalid
     * @param array<string, mixed>|string $body
     */
    public function testRefusesInvalid(array|string $body, string $error): void
    {
        $users = $this->createActors([]);
        $id = $this->createAbsence($users['self']);
        $this->createAbsence($users['self'], '2030-03-11');

        $this->assertRefused($this->patch($id, $body), $error);
        self::assertEquals(self::STORED, $this->stored($id));
    }

    /**
     * Neither into nor out of a locked month, and no deletion in it.
     */
    public function testRefusesLockedMonth(): void
    {
        $users = $this->createActors([]);
        $locked = $this->createAbsence($users['self']);
        $open = $this->createAbsence($users['self'], '2030-05-06');
        $this->service(MonthLockService::class)->lock($users['self'], 2030, 3, $users['self']);

        $this->assertRefused($this->patch($locked, ['startDate' => '2030-06-03', 'endDate' => '2030-06-04']), 'month_locked');
        $this->assertRefused($this->patch($open, ['startDate' => '2030-03-18', 'endDate' => '2030-03-18']), 'month_locked');
        $this->assertRefused($this->request(Request::METHOD_DELETE, self::BASE . '/' . $locked), 'month_locked');
        self::assertEquals(self::STORED, $this->stored($locked));
        self::assertSame('2030-05-06', $this->stored($open)['startDate']);
    }

    /**
     * The POST reads its fields like the PATCH.
     */
    public function testCreateReadsHalfDay(): void
    {
        $this->createActors([]);
        $day = ['startDate' => '2030-04-01'];

        $this->assertRefused($this->request(Request::METHOD_POST, self::BASE, $day + ['halfDay' => 'maybe']), 'invalid_half_day');
        $response = $this->request(Request::METHOD_POST, self::BASE, $day + ['halfDay' => 'false']);

        self::assertSame(201, $response->getStatusCode());
        $created = json_decode((string) $response->getContent(), true);
        self::assertFalse($created['halfDay']);
        self::assertSame('2030-04-01', $created['endDate']);
    }

    /** An approved vacation as in STORED; with $day a single one on that day. */
    private function createAbsence(User $user, ?string $day = null): int
    {
        $absence = new Absence();
        $absence->setUser($user);
        $absence->setType(AbsenceType::VACATION);
        $absence->setStatus(AbsenceStatus::APPROVED);
        $absence->setStartDate(new \DateTimeImmutable($day ?? self::STORED['startDate']));
        $absence->setEndDate(new \DateTimeImmutable($day ?? self::STORED['endDate']));
        $absence->setComment(self::STORED['comment']);
        $this->store($absence);

        return (int) $absence->getId();
    }

    /**
     * @param array<string, mixed>|string $body
     */
    private function patch(int $id, array|string $body): Response
    {
        return $this->request(Request::METHOD_PATCH, self::BASE . '/' . $id, $body);
    }

    private function assertRefused(Response $response, string $error): void
    {
        self::assertSame(400, $response->getStatusCode());
        $expected = $this->kernel->getContainer()->get('translator')->trans('holiday.error.' . $error, [], 'flashmessages', 'en');
        self::assertSame(['message' => $expected], json_decode((string) $response->getContent(), true));
    }

    /** Read from the database, not from the objects of the last request. */
    private function find(int $id): ?Absence
    {
        $this->entityManager->clear();

        return $this->entityManager->find(Absence::class, $id);
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(int $id): array
    {
        $absence = $this->find($id);
        self::assertNotNull($absence);

        return [
            'type' => $absence->getType()->value,
            'status' => $absence->getStatus()->value,
            'startDate' => $absence->getStartDate()?->format('Y-m-d'),
            'endDate' => $absence->getEndDate()?->format('Y-m-d'),
            'halfDay' => $absence->isHalfDay(),
            'duration' => $absence->getDuration(),
            'comment' => $absence->getComment(),
        ];
    }
}
