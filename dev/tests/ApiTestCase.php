<?php

declare(strict_types=1);

namespace KimaiPlugin\HolidayBundle\Tests;

use App\Entity\AccessToken;
use App\Entity\Role;
use App\Entity\RolePermission;
use App\Entity\Team;
use App\Entity\User;
use App\User\PermissionService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Calls the API with a token, as an actor with a given role and permissions.
 */
abstract class ApiTestCase extends DatabaseTestCase
{
    private const TOKEN = 'holiday-api-test';

    protected function tearDown(): void
    {
        parent::tearDown();

        // Kimai caches the role permissions beyond the rollback
        $this->kernel->boot();
        $this->kernel->getContainer()->get('cache.app')->delete('permissions');
        $this->kernel->shutdown();
    }

    /**
     * The actor with the API token, a member of the team they lead and a stranger in another team.
     * "role" is a Kimai role of the actor, "grant" a single permission for them, "revoke" takes one from every user.
     *
     * @param array<string, mixed> $case
     * @return array{self: User, member: User, stranger: User}
     */
    protected function createActors(array $case): array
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

    /**
     * @param array<string, mixed>|string|null $body an array is sent as JSON, a string as it is
     */
    protected function request(string $method, string $url, array|string|null $body = null): Response
    {
        $request = Request::create($url, $method, [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::TOKEN,
            'CONTENT_TYPE' => 'application/json',
        ], \is_array($body) ? (string) json_encode($body) : $body);

        return $this->kernel->handle($request, HttpKernelInterface::MAIN_REQUEST);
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
}
