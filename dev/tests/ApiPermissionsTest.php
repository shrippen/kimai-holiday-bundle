<?php

declare(strict_types=1);

namespace KimaiPlugin\HolidayBundle\Tests;

use App\Entity\User;
use App\Entity\UserPreference;
use KimaiPlugin\HolidayBundle\Controller\AbsenceController;
use KimaiPlugin\HolidayBundle\Entity\Absence;
use KimaiPlugin\HolidayBundle\Enum\AbsenceStatus;
use KimaiPlugin\HolidayBundle\Enum\AbsenceType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Who may do what through the API: the status per role, on own absences, on those of a user in the led
 * team ("member"), outside of it ("stranger") and of a user that does not exist.
 * The rules are those of the pages.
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
            'create' => [201, 403, 403, 403],
            'request' => [200, 403, 403],
            'approve' => [403, 403, 403],
        ]];
        yield 'hours_other_profile' => [[
            'grant' => 'hours_other_profile',
            'list' => [200, 200, 403, 404],
            'create' => [201, 403, 403, 403],
            'request' => [200, 403, 403],
            'approve' => [403, 403, 403],
        ]];
        yield 'edit_other_absence without edit_own_absence' => [[
            'grant' => 'edit_other_absence',
            'revoke' => 'edit_own_absence',
            'list' => [200, 200, 403, 404],
            'create' => [403, 201, 403, 404],
            'request' => [403, 200, 403],
            'approve' => [403, 403, 403],
        ]];
        yield 'approve_other_absence without absence' => [[
            'grant' => 'approve_other_absence',
            'revoke' => 'absence',
            'list' => [403, 403, 403, 403],
            'create' => [403, 403, 403, 403],
            'request' => [200, 403, 403],
            'approve' => [403, 403, 403],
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
     * The old addresses for one absence ask for "absence" like the bulk actions and the API.
     *
     * @testWith [null, "approved", "rejected"]
     *           ["absence", "requested", "requested"]
     */
    public function testPagesWantAbsence(?string $revoke, string $approved, string $rejected): void
    {
        $users = $this->createActors(array_filter(['grant' => 'approve_other_absence', 'revoke' => $revoke]));
        // Otherwise Kimai sends a new user to its wizards
        $wizards = new UserPreference('__wizards__', 'intro,profile');
        $users['self']->addPreference($wizards);
        $this->store($users['self'], $wizards);

        $session = new Session(new MockArraySessionStorage('KIMAI_SESSION'));
        $session->set('_security_secured_area', serialize(new UsernamePasswordToken($users['self'], 'secured_area', $users['self']->getRoles())));
        $session->set('_csrf/' . AbsenceController::CSRF_ACTION, 'token');

        foreach (['approve' => $approved, 'reject' => $rejected] as $action => $expected) {
            $id = $this->createRequested($users['member'], self::YEAR . '-07-0' . \strlen($action));
            $request = Request::create('/en/holiday/absence/' . $id . '/' . $action, Request::METHOD_POST, ['_token' => 'token']);
            $request->setSession($session);
            $request->cookies->set('KIMAI_SESSION', $session->getId());
            $this->kernel->handle($request);

            $status = $this->entityManager->getConnection()->fetchOne('SELECT status FROM kimai2_ext_holiday_absence WHERE id = ?', [$id]);
            self::assertSame($expected, $status, $action);
        }
    }

    /** Sickness needs no approval, so it cannot be requested again; everything else can. */
    public function testRequestAgain(): void
    {
        $user = $this->createActors([])['self'];
        $expected = [];
        $actual = [];
        foreach (AbsenceType::cases() as $month => $type) {
            foreach ([AbsenceStatus::APPROVED, AbsenceStatus::REJECTED] as $day => $status) {
                $id = $this->createAbsence($user, sprintf('%d-0%d-0%d', self::YEAR, $month + 1, $day + 4), $type, $status);
                $response = $this->request(Request::METHOD_POST, self::BASE . '/' . $id . '/request', []);

                $key = $type->value . ' ' . $status->value;
                $needsApproval = !\in_array($type, [AbsenceType::SICKNESS, AbsenceType::SICKNESS_RELATIVE], true);
                $expected[$key] = $needsApproval ? [200, AbsenceStatus::REQUESTED] : [400, $status];
                $this->entityManager->clear();
                $actual[$key] = [$response->getStatusCode(), $this->entityManager->find(Absence::class, $id)?->getStatus()];
                $user = $this->entityManager->find(User::class, $user->getId());
            }
        }

        self::assertEquals($expected, $actual);
    }

    /** Like saving the edit page: a day that was taken in the meantime stays taken. */
    public function testRequestAgainChecksOverlap(): void
    {
        $user = $this->createActors([])['self'];
        $day = self::YEAR . '-06-03';
        $rejected = $this->createAbsence($user, $day, AbsenceType::VACATION, AbsenceStatus::REJECTED);
        $this->createAbsence($user, $day, AbsenceType::VACATION, AbsenceStatus::APPROVED);

        self::assertSame(400, $this->send(self::BASE . '/' . $rejected . '/request', []));
    }

    private function createRequested(User $user, string $day): int
    {
        return $this->createAbsence($user, $day, AbsenceType::VACATION, AbsenceStatus::REQUESTED);
    }

    private function createAbsence(User $user, string $day, AbsenceType $type, AbsenceStatus $status): int
    {
        $absence = new Absence();
        $absence->setUser($user);
        $absence->setType($type);
        $absence->setStatus($status);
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
