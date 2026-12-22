<?php

declare(strict_types=1);

namespace KimaiPlugin\HolidayBundle\Tests;

use App\Entity\User;
use KimaiPlugin\HolidayBundle\Entity\Absence;
use KimaiPlugin\HolidayBundle\Enum\AbsenceStatus;
use KimaiPlugin\HolidayBundle\Enum\AbsenceType;
use Symfony\Component\HttpFoundation\Request;

/**
 * Who may do what through the API: the status per role, on own absences, on those of a user in the led
 * team ("member"), outside of it ("stranger") and of a user that does not exist.
 *
 * Differences to the pages, kept as they are until the owner decides:
 * - approval_other_absence also creates for others, the page wants edit_other_absence
 * - the list of others wants view_other_absence, the page also takes hours_other_profile or edit_other_absence
 * - creating for others also wants edit_own_absence, the page does not
 * - create, request, approve and reject do not ask for "absence", the create, approve and reject pages do
 * - request takes any status from an editor, the page only undoes an own decision of an approver
 */
final class ApiPermissionsTest extends ApiTestCase
{
    private const BASE = '/api/holiday/absences';
    private const YEAR = 2030;
    private const UNKNOWN_ID = 999999999;

    /**
     * list and create: self, member, stranger, unknown; request, approve and reject: self, member, stranger.
     * "grant" is an extra role of the actor, "revoke" takes a permission from every user.
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function roles(): iterable
    {
        yield 'user' => [[
            'list' => [200, 403, 403, 403],
            'create' => [201, 403, 403, 403],
            'request' => [200, 403, 403],
            'approve' => [403, 403, 403],
        ]];
        yield 'teamlead' => [[
            'role' => User::ROLE_TEAMLEAD,
            'list' => [200, 200, 403, 404],
            'create' => [201, 403, 403, 403],
            'request' => [200, 403, 403],
            'approve' => [403, 200, 403],
        ]];
        yield 'admin' => [[
            'role' => User::ROLE_ADMIN,
            'list' => [200, 200, 200, 404],
            'create' => [201, 201, 201, 404],
            'request' => [200, 200, 200],
            'approve' => [200, 200, 200],
        ]];
        yield 'approval_other_absence' => [[
            'grant' => 'approval_other_absence',
            'list' => [200, 403, 403, 403],
            'create' => [201, 201, 403, 404],
            'request' => [200, 403, 403],
            'approve' => [403, 403, 403],
        ]];
        yield 'hours_other_profile' => [[
            'grant' => 'hours_other_profile',
            'list' => [200, 403, 403, 403],
            'create' => [201, 403, 403, 403],
            'request' => [200, 403, 403],
            'approve' => [403, 403, 403],
        ]];
        yield 'edit_other_absence without edit_own_absence' => [[
            'grant' => 'edit_other_absence',
            'revoke' => 'edit_own_absence',
            'list' => [200, 403, 403, 403],
            'create' => [403, 403, 403, 403],
            'request' => [403, 200, 403],
            'approve' => [403, 403, 403],
        ]];
        yield 'approve_other_absence without absence' => [[
            'grant' => 'approve_other_absence',
            'revoke' => 'absence',
            'list' => [403, 403, 403, 403],
            'create' => [201, 403, 403, 403],
            'request' => [200, 403, 403],
            'approve' => [403, 200, 403],
        ]];
    }

    /**
     * @dataProvider roles
     * @param array<string, mixed> $case
     */
    public function testAccess(array $case): void
    {
        $users = $this->createActors($case);
        $absences = [];
        foreach (['request', 'approve', 'reject'] as $month => $action) {
            foreach ($users as $name => $user) {
                $absences[$action][$name] = $this->createRequested($user, sprintf('%d-0%d-04', self::YEAR, $month + 1));
            }
        }
        $ids = array_map(static fn (User $user): int => (int) $user->getId(), $users);
        $ids['unknown'] = self::UNKNOWN_ID;

        $actual = ['list' => [], 'create' => [], 'request' => [], 'approve' => [], 'reject' => []];
        foreach ($ids as $id) {
            $actual['list'][] = $this->send(self::BASE . '?year=' . self::YEAR . '&user=' . $id);
            $day = self::YEAR . '-06-03';
            $actual['create'][] = $this->send(self::BASE, ['user' => $id, 'startDate' => $day]);
        }
        foreach ($absences as $action => $perUser) {
            foreach ($perUser as $absence) {
                $actual[$action][] = $this->send(self::BASE . '/' . $absence . '/' . $action, []);
            }
        }

        $expected = [
            'list' => $case['list'],
            'create' => $case['create'],
            'request' => $case['request'],
            'approve' => $case['approve'],
            // same rule as approve
            'reject' => $case['approve'],
        ];
        self::assertSame($expected, $actual);
    }

    private function createRequested(User $user, string $day): int
    {
        $absence = new Absence();
        $absence->setUser($user);
        $absence->setType(AbsenceType::VACATION);
        $absence->setStatus(AbsenceStatus::REQUESTED);
        $absence->setStartDate(new \DateTimeImmutable($day));
        $absence->setEndDate(new \DateTimeImmutable($day));
        $this->store($absence);

        return (int) $absence->getId();
    }

    /**
     * GET without $body, POST with it.
     *
     * @param array<string, mixed>|null $body
     */
    private function send(string $url, ?array $body = null): int
    {
        $method = $body === null ? Request::METHOD_GET : Request::METHOD_POST;

        return $this->request($method, $url, $body)->getStatusCode();
    }
}
