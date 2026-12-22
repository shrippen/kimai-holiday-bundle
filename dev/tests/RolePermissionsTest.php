<?php

declare(strict_types=1);

namespace KimaiPlugin\HolidayBundle\Tests;

use App\Entity\Team;
use App\Entity\User;
use App\Entity\UserPreference;
use KimaiPlugin\HolidayBundle\Entity\Absence;
use KimaiPlugin\HolidayBundle\Enum\AbsenceStatus;
use KimaiPlugin\HolidayBundle\Enum\AbsenceType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Who may do what on the absence page, with the role permissions of HolidayExtension: per role on own
 * absences, on those of a user in the led team ("member"), of a user in no team ("teamless") and of a
 * user in another team ("stranger"). Plus the absence calendar and one absence from request to rejection.
 */
final class RolePermissionsTest extends DatabaseTestCase
{
    private const SESSION_NAME = 'KIMAI_SESSION';
    private const FIREWALL = 'secured_area';
    private const BASE = '/en/holiday/absence';
    private const YEAR = 2030;
    private const CALENDAR = '/en/holiday/absence-calendar/' . self::YEAR;
    private const ENTITLEMENT = 30;

    /** "link" and "renew": the dialog with the personal calendar link and its button */
    private const EVERYTHING = ['view', 'export', 'link', 'renew', 'create', 'edit', 'approve', 'reject', 'delete', 'undo'];
    /** Employees and team leads on their own absences: no approve_own_absence */
    private const OWN = ['view', 'export', 'link', 'renew', 'create', 'edit', 'delete'];
    /** Team leads on others: view_other_absence and approve_other_absence, no edit_other or delete_other */
    private const DECIDE = ['view', 'export', 'approve', 'reject', 'undo'];

    /** A Monday of YEAR for the absence each action works on, so that none overlap */
    private const DAYS = [
        'create' => '03-04',
        'edit' => '04-01',
        'approve' => '05-06',
        'reject' => '06-03',
        'delete' => '07-01',
        'undo' => '08-05',
        'token' => '09-02',
    ];

    private Session $session;

    /** @return iterable<string, array{string, string, list<string>}> role, target, allowed actions */
    public static function matrix(): iterable
    {
        $rows = [
            User::ROLE_USER => ['self' => self::OWN, 'member' => [], 'teamless' => [], 'stranger' => []],
            User::ROLE_TEAMLEAD => ['self' => self::OWN, 'member' => self::DECIDE, 'teamless' => self::DECIDE, 'stranger' => []],
            User::ROLE_ADMIN => array_fill_keys(['self', 'member', 'teamless', 'stranger'], self::EVERYTHING),
            User::ROLE_SUPER_ADMIN => array_fill_keys(['self', 'member', 'teamless', 'stranger'], self::EVERYTHING),
        ];
        foreach ($rows as $role => $targets) {
            foreach ($targets as $target => $allowed) {
                yield $role . ' on ' . $target => [$role, $target, $allowed];
            }
        }
    }

    /**
     * @dataProvider matrix
     * @param list<string> $allowed
     */
    public function testAccess(string $role, string $target, array $allowed): void
    {
        $people = $this->createPeople($role);
        $actor = $people['self'];
        $user = $people[$target];
        $ids = [];
        foreach (['edit', 'approve', 'reject', 'delete', 'undo'] as $action) {
            $ids[$action] = $this->createRequested($user, $action);
        }
        $tokenId = $this->createRequested($actor, 'token');

        // Someone else's decision, for those who must not undo it
        $this->login($people['boss']);
        $foreign = $this->decide('approve', $ids['undo'], $this->actionToken($ids['undo']));
        self::assertSame(Response::HTTP_OK, $foreign->getStatusCode(), (string) $foreign->getContent());

        // Valid CSRF tokens from own dialogs, so that a refusal comes from the permissions (undo: see expected())
        $this->login($actor);
        $token = $this->actionToken($tokenId);
        $formToken = $this->formToken(self::BASE . '/create');
        $linkToken = $this->token(self::BASE . '/ics', '_token');
        $param = '?user=' . $user->getId();

        $actual = [];
        $actual['view'] = [$this->send(self::BASE . '/' . self::YEAR . $param)->getStatusCode()];
        $actual['export'] = [$this->send(self::BASE . '/' . self::YEAR . '/export' . $param)->getStatusCode()];
        $actual['link'] = [$this->send(self::BASE . '/ics' . $param)->getStatusCode()];
        $actual['renew'] = [$this->send(self::BASE . '/ics/regenerate' . $param, ['_token' => $linkToken])->getStatusCode()];

        $status = $this->send(self::BASE . '/create' . $param, $this->form('create', $formToken))->getStatusCode();
        $actual['create'] = [$status, $this->findByDay($user, 'create')?->getStatus()->value];

        $status = $this->send(self::BASE . '/' . $ids['edit'] . '/edit', $this->form('edit', $formToken))->getStatusCode();
        $actual['edit'] = [$status, $this->load($ids['edit'])?->getComment()];

        foreach (['approve', 'reject'] as $action) {
            $status = $this->decide($action, $ids[$action], $token)->getStatusCode();
            $actual[$action] = [$status, $this->load($ids[$action])?->getStatus()->value];
        }

        $status = $this->send(self::BASE . '/' . $ids['delete'] . '/delete', ['_token' => $token])->getStatusCode();
        $actual['delete'] = [$status, $this->load($ids['delete']) === null];

        // Undo exists only for the own decision: make one where allowed, otherwise try the foreign one
        $undo = json_decode((string) $foreign->getContent(), true)['undo'];
        if (\in_array('undo', $allowed, true)) {
            $own = $this->createRequested($this->reload($user), 'token', 7);
            $undo = json_decode((string) $this->decide('approve', $own, $token)->getContent(), true)['undo'];
        }
        $status = $this->undo($undo, $token)->getStatusCode();
        $actual['undo'] = [$status, $this->load($undo['ids'][0])?->getStatus()->value];

        self::assertSame($this->expected($allowed), $actual);
    }

    /** @return iterable<string, array{string, list<string>, int}> role, people in the calendar, status for another team */
    public static function calendars(): iterable
    {
        yield User::ROLE_USER => [User::ROLE_USER, [], Response::HTTP_OK];
        yield User::ROLE_TEAMLEAD => [User::ROLE_TEAMLEAD, ['member', 'teamless'], Response::HTTP_FORBIDDEN];
        yield User::ROLE_ADMIN => [User::ROLE_ADMIN, ['member', 'teamless', 'stranger'], Response::HTTP_OK];
        yield User::ROLE_SUPER_ADMIN => [User::ROLE_SUPER_ADMIN, ['member', 'teamless', 'stranger'], Response::HTTP_OK];
    }

    /**
     * @dataProvider calendars
     * @param list<string> $visible
     */
    public function testCalendar(string $role, array $visible, int $otherTeam): void
    {
        $people = $this->createPeople($role);
        $teamId = $this->entityManager->getRepository(Team::class)->findOneBy(['name' => 'role_other_team'])?->getId();
        $this->login($people['self']);

        self::assertSame($visible, $this->calendarNames());

        // Employees see only themselves, whatever team they ask for
        $response = $this->send(self::CALENDAR . '?team=' . $teamId);
        self::assertSame($otherTeam, $response->getStatusCode());
        self::assertSame(\in_array('stranger', $visible, true), str_contains((string) $response->getContent(), 'role_stranger'));
    }

    /** @return list<string> whom of the others the absence calendar lists */
    private function calendarNames(): array
    {
        $page = (string) $this->send(self::CALENDAR)->getContent();

        return array_values(array_filter(['member', 'teamless', 'stranger'], static fn (string $name): bool => str_contains($page, 'role_' . $name)));
    }

    public function testRequestApproveEditReject(): void
    {
        $people = $this->createPeople(User::ROLE_TEAMLEAD);
        $lead = $people['self'];
        $employee = $people['member'];
        $leadId = $lead->getId();

        $this->login($employee);
        $formToken = $this->formToken(self::BASE . '/create');
        $response = $this->send(self::BASE . '/create', $this->vacation('3/4/2030', '3/6/2030', $formToken));
        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode(), (string) $response->getContent());
        $absence = $this->findByDay($employee, 'create');
        self::assertNotNull($absence);
        $id = (int) $absence->getId();
        self::assertSame(AbsenceStatus::REQUESTED, $absence->getStatus());
        // taken, requested, sick, left
        self::assertSame(['0', '3', '0', '30'], $this->tiles($employee));

        $this->login($lead);
        $response = $this->decide('approve', $id, $this->actionToken($this->createRequested($this->reload($lead), 'token')));
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $undo = json_decode((string) $response->getContent(), true)['undo'];
        $this->assertDecision($id, AbsenceStatus::APPROVED, $leadId);
        self::assertSame(['3', '0', '0', '27'], $this->tiles($employee));

        // The undo is bound to the approver and their session
        $this->login($this->reload($employee));
        self::assertSame(Response::HTTP_CONFLICT, $this->undo($undo, $this->actionToken($id))->getStatusCode());
        $this->assertDecision($id, AbsenceStatus::APPROVED, $leadId);

        // Editing an approved vacation asks for approval again
        $formToken = $this->formToken(self::BASE . '/create');
        $response = $this->send(self::BASE . '/' . $id . '/edit', $this->vacation('3/4/2030', '3/7/2030', $formToken));
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $this->assertDecision($id, AbsenceStatus::REQUESTED, null);
        self::assertSame(['0', '4', '0', '30'], $this->tiles($employee));

        $this->login($this->reload($lead));
        $token = $this->actionToken((int) $this->findByDay($lead, 'token')?->getId());
        self::assertSame(Response::HTTP_OK, $this->decide('reject', $id, $token)->getStatusCode());
        $this->assertDecision($id, AbsenceStatus::REJECTED, $leadId);
        self::assertSame(['0', '0', '0', '30'], $this->tiles($employee));
    }

    /**
     * Status and resulting state of every action: done where allowed, otherwise refused and unchanged.
     *
     * @param list<string> $allowed
     * @return array<string, array<int, mixed>>
     */
    private function expected(array $allowed): array
    {
        $may = static fn (string $action): bool => \in_array($action, $allowed, true);
        $result = static fn (string $action, int $status, mixed $done, mixed $unchanged): array => $may($action)
            ? [$status, $done]
            : [Response::HTTP_FORBIDDEN, $unchanged];
        $requested = AbsenceStatus::REQUESTED->value;

        return [
            'view' => [$may('view') ? Response::HTTP_OK : Response::HTTP_FORBIDDEN],
            'export' => [$may('export') ? Response::HTTP_OK : Response::HTTP_FORBIDDEN],
            'link' => [$may('link') ? Response::HTTP_OK : Response::HTTP_FORBIDDEN],
            'renew' => [$may('renew') ? Response::HTTP_OK : Response::HTTP_FORBIDDEN],
            'create' => $result('create', Response::HTTP_CREATED, $requested, null),
            'edit' => $result('edit', Response::HTTP_OK, 'edited', 'seeded'),
            'approve' => $result('approve', Response::HTTP_OK, AbsenceStatus::APPROVED->value, $requested),
            'reject' => $result('reject', Response::HTTP_OK, AbsenceStatus::REJECTED->value, $requested),
            'delete' => $result('delete', Response::HTTP_OK, true, false),
            // A foreign decision is not in the own session: "expired", before the permission is asked
            'undo' => $may('undo') ? [Response::HTTP_OK, $requested] : [Response::HTTP_CONFLICT, AbsenceStatus::APPROVED->value],
        ];
    }

    /**
     * The actor leads the member's team, whatever their role: the role's permissions alone must refuse.
     *
     * @return array{self: User, member: User, teamless: User, stranger: User, boss: User}
     */
    private function createPeople(string $role): array
    {
        $people = [];
        foreach (['self' => $role, 'member' => null, 'teamless' => null, 'stranger' => null, 'boss' => User::ROLE_SUPER_ADMIN] as $name => $extra) {
            $user = $this->createUser('role_' . $name);
            // Team leads only reach enabled users
            $user->setEnabled(true);
            $user->setHolidaysPerYear(self::ENTITLEMENT);
            if ($extra !== null) {
                $user->addRole($extra);
            }
            // Otherwise Kimai sends a new user to its wizards
            $wizards = new UserPreference('__wizards__', 'intro,profile');
            $user->addPreference($wizards);
            $this->store($user, $wizards);
            $people[$name] = $user;
        }

        $team = new Team('role_team');
        $team->addTeamlead($people['self']);
        $team->addUser($people['member']);
        $other = new Team('role_other_team');
        $other->addUser($people['stranger']);
        $this->store($team, $other);

        return $people;
    }

    private function createRequested(User $user, string $slot, int $daysLater = 0): int
    {
        $day = $this->day($slot)->modify('+' . $daysLater . ' days');
        $absence = (new Absence())
            ->setUser($user)
            ->setType(AbsenceType::VACATION)
            ->setStatus(AbsenceStatus::REQUESTED)
            ->setStartDate($day)
            ->setEndDate($day)
            ->setComment('seeded');
        $this->store($absence);

        return (int) $absence->getId();
    }

    private function day(string $slot): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::YEAR . '-' . self::DAYS[$slot]);
    }

    /** Requests reset Kimai's services, which detaches everything loaded before. */
    private function reload(User $user): User
    {
        return $this->entityManager->find(User::class, $user->getId());
    }

    private function load(int $id): ?Absence
    {
        $this->entityManager->clear();

        return $this->entityManager->find(Absence::class, $id);
    }

    private function findByDay(User $user, string $slot): ?Absence
    {
        $this->entityManager->clear();

        return $this->entityManager->getRepository(Absence::class)->findOneBy(['user' => $user->getId(), 'startDate' => $this->day($slot)]);
    }

    private function assertDecision(int $id, AbsenceStatus $status, ?int $approver): void
    {
        $absence = $this->load($id);
        self::assertSame($status, $absence?->getStatus());
        self::assertSame($approver, $absence->getApprovedBy()?->getId());
    }

    /**
     * The KPI tiles of the user's absence page, which is the account the user sees.
     *
     * @return list<string> taken, requested, sick, left
     */
    private function tiles(User $user): array
    {
        $response = $this->send(self::BASE . '/' . self::YEAR . '?user=' . $user->getId());
        preg_match_all('/class="kpu-kpi-value">\s*([^<]*?)\s*</', (string) $response->getContent(), $values);

        return $values[1];
    }

    private function login(User $user): void
    {
        $this->session = new Session(new MockArraySessionStorage(self::SESSION_NAME));
        $this->session->set('_security_' . self::FIREWALL, serialize(new UsernamePasswordToken($user, self::FIREWALL, $user->getRoles())));
    }

    /**
     * GET without $post, POST with it, both as Kimai's modal does it.
     *
     * @param array<string, mixed>|null $post
     * @param array<string, string> $server
     */
    private function send(string $url, ?array $post = null, array $server = []): Response
    {
        $method = $post === null ? Request::METHOD_GET : Request::METHOD_POST;
        $request = Request::create($url, $method, $post ?? [], [], [], $server + ['HTTP_X_REQUESTED_WITH' => 'Kimai-Modal']);
        $request->setSession($this->session);
        $request->cookies->set(self::SESSION_NAME, 'test');

        return $this->kernel->handle($request, HttpKernelInterface::MAIN_REQUEST);
    }

    private function formToken(string $url): string
    {
        return $this->token($url, 'absence_type_form[_token]');
    }

    /** The token of approve, reject, delete and undo, from the delete dialog of an absence the user may delete. */
    private function actionToken(int $deletable): string
    {
        return $this->token(self::BASE . '/' . $deletable . '/delete', '_token');
    }

    private function token(string $url, string $field): string
    {
        $dialog = (string) $this->send($url)->getContent();
        self::assertSame(1, preg_match('/name="' . preg_quote($field, '/') . '"[^>]*value="([^"]+)"/', $dialog, $token), $dialog);

        return $token[1];
    }

    /** @return array<string, mixed> a one day vacation on the day of $slot, commented "edited" */
    private function form(string $slot, string $token): array
    {
        $day = $this->day($slot)->format('n/j/Y');

        return $this->vacation($day, $day, $token);
    }

    /** @return array<string, mixed> */
    private function vacation(string $start, string $end, string $token): array
    {
        return ['absence_type_form' => [
            'type' => AbsenceType::VACATION->value,
            'startDate' => $start,
            'endDate' => $end,
            'comment' => 'edited',
            '_token' => $token,
        ]];
    }

    /** The buttons below the table and in the row menu; $action is "approve" or "reject". */
    private function decide(string $action, int $id, string $token): Response
    {
        return $this->send(self::BASE . '/' . $action, ['ids' => [$id], '_token' => $token], ['HTTP_ACCEPT' => 'application/json']);
    }

    /** @param array{url: string, ids: list<int>} $undo as returned by decide() */
    private function undo(array $undo, string $token): Response
    {
        return $this->send($undo['url'], ['ids' => $undo['ids'], '_token' => $token], ['HTTP_ACCEPT' => 'application/json']);
    }
}
