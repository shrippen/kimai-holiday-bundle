<?php

declare(strict_types=1);

namespace KimaiPlugin\HolidayBundle\Tests;

use App\Entity\AccessToken;
use App\Entity\Role;
use App\Entity\RolePermission;
use App\Entity\Team;
use App\Entity\User;
use App\User\PermissionService;
use KimaiPlugin\HolidayBundle\Entity\Absence;
use KimaiPlugin\HolidayBundle\Enum\AbsenceStatus;
use KimaiPlugin\HolidayBundle\Enum\AbsenceType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;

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
final class ApiPermissionsTest extends DatabaseTestCase
{
    private const BASE = '/api/holiday/absences';
    private const TOKEN = 'holiday-api-permissions-test';
    private const YEAR = 2030;
    private const UNKNOWN_ID = 999999999;

    protected function tearDown(): void
    {
        parent::tearDown();

        // Kimai caches the role permissions beyond the rollback
        $this->kernel->boot();
        $this->kernel->getContainer()->get('cache.app')->delete('permissions');
        $this->kernel->shutdown();
    }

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

    /**
     * The actor with the API token, a member of the team they lead and a stranger in another team.
     *
     * @param array<string, mixed> $case
     * @return array{self: User, member: User, stranger: User}
     */
    private function createActors(array $case): array
    {
        $actor = $this->createUser('api_actor');
        $member = $this->createUser('api_member');
        $stranger = $this->createUser('api_stranger');
        foreach ([$actor, $member, $stranger] as $user) {
            $user->setEnabled(true);
        }
        if (isset($case['role'])) {
            $actor->addRole($case['role']);
        }
        if (isset($case['grant'])) {
            $actor->addRole('ROLE_API_TEST');
            $this->setPermission('ROLE_API_TEST', $case['grant'], true);
        }
        if (isset($case['revoke'])) {
            $this->setPermission(User::ROLE_USER, $case['revoke'], false);
        }

        $team = new Team('api_team');
        $team->addTeamlead($actor);
        $team->addUser($member);
        $other = new Team('api_other_team');
        $other->addUser($stranger);
        $token = new AccessToken($actor, self::TOKEN);
        $token->setName('test');
        // Kimai's users are tracked explicitly: without persist() the changes are not stored
        $this->store($actor, $member, $stranger, $team, $other, $token);

        return ['self' => $actor, 'member' => $member, 'stranger' => $stranger];
    }

    private function setPermission(string $name, string $permission, bool $allowed): void
    {
        $role = $this->entityManager->getRepository(Role::class)->findOneBy(['name' => $name]);
        if ($role === null) {
            $role = (new Role())->setName($name);
            $this->store($role);
        }

        $service = $this->service(PermissionService::class);
        $entry = $service->findRolePermission($role, $permission) ?? (new RolePermission())->setRole($role)->setPermission($permission);
        $service->saveRolePermission($entry->setAllowed($allowed));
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
        $request = Request::create($url, $method, [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::TOKEN,
            'CONTENT_TYPE' => 'application/json',
        ], $body === null ? null : (string) json_encode($body));

        return $this->kernel->handle($request, HttpKernelInterface::MAIN_REQUEST)->getStatusCode();
    }
}
