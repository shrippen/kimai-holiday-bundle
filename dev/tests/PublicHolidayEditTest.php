<?php

declare(strict_types=1);

namespace KimaiPlugin\HolidayBundle\Tests;

use App\Entity\User;
use App\Entity\UserPreference;
use KimaiPlugin\HolidayBundle\Entity\PublicHoliday;
use KimaiPlugin\HolidayBundle\Entity\PublicHolidayGroup;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The edit dialogs, requested through Kimai like Kimai's modal does it.
 */
final class PublicHolidayEditTest extends DatabaseTestCase
{
    private const SESSION_NAME = 'KIMAI_SESSION';
    private const FIREWALL = 'secured_area';
    private const BASE = '/en/holiday/public-holidays';

    private Session $session;
    private PublicHolidayGroup $group;
    private PublicHoliday $holiday;

    protected function setUp(): void
    {
        parent::setUp();

        $this->group = (new PublicHolidayGroup())->setName('Before');
        $this->holiday = (new PublicHoliday())
            ->setHolidayGroup($this->group)
            ->setDate(new \DateTimeImmutable('2030-05-01'))
            ->setName('Old name');
        $this->store($this->group, $this->holiday);
    }

    public function testEditHoliday(): void
    {
        $this->login('ROLE_SUPER_ADMIN');
        $url = self::BASE . '/holiday/' . $this->holiday->getId() . '/edit';

        $response = $this->submit($url, 'public_holiday', [
            'date' => '1/2/2031',
            'name' => 'New name',
            'halfDay' => '1',
        ]);

        // The page of the new date's year, not the one the dialog was opened on
        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode(), (string) $response->getContent());
        self::assertStringEndsWith(self::BASE . '/2031?group=' . $this->group->getId(), (string) $response->headers->get('x-modal-redirect'));

        $stored = $this->entityManager->find(PublicHoliday::class, $this->holiday->getId());
        $this->entityManager->refresh($stored);
        self::assertSame('2031-01-02', $stored->getDate()?->format('Y-m-d'));
        self::assertSame('New name', $stored->getName());
        self::assertTrue($stored->isHalfDay());
    }

    public function testEditGroup(): void
    {
        $this->login('ROLE_SUPER_ADMIN');
        $url = self::BASE . '/group/' . $this->group->getId() . '/edit?year=2030';

        $response = $this->submit($url, 'public_holiday_group', ['name' => 'After']);

        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode(), (string) $response->getContent());
        self::assertStringEndsWith(self::BASE . '/2030?group=' . $this->group->getId(), (string) $response->headers->get('x-modal-redirect'));

        $stored = $this->entityManager->find(PublicHolidayGroup::class, $this->group->getId());
        $this->entityManager->refresh($stored);
        self::assertSame('After', $stored->getName());
    }

    public function testEditNeedsPermission(): void
    {
        $this->login(User::ROLE_USER);

        foreach (['/holiday/' . $this->holiday->getId(), '/group/' . $this->group->getId()] as $path) {
            self::assertSame(Response::HTTP_FORBIDDEN, $this->send(self::BASE . $path . '/edit')->getStatusCode(), $path);
        }
    }

    /** @return iterable<string, array{string, string, string}> form, field, value the column cannot take */
    public static function invalidValues(): iterable
    {
        yield 'holiday without name' => ['public_holiday', 'name', ''];
        yield 'holiday name of spaces' => ['public_holiday', 'name', '   '];
        yield 'holiday name too long' => ['public_holiday', 'name', str_repeat('n', 256)];
        yield 'holiday without date' => ['public_holiday', 'date', ''];
        yield 'holiday in the year 31' => ['public_holiday', 'date', '1/2/31'];
        yield 'group without name' => ['public_holiday_group', 'name', ''];
        yield 'group name too long' => ['public_holiday_group', 'name', str_repeat('n', 101)];
        yield 'country too long' => ['public_holiday_group', 'country', str_repeat('c', 65)];
        yield 'region too long' => ['public_holiday_group', 'region', str_repeat('r', 65)];
    }

    /** @dataProvider invalidValues */
    public function testCreateRejects(string $form, string $field, string $value): void
    {
        $url = $form === 'public_holiday'
            ? self::BASE . '/group/' . $this->group->getId() . '/holiday/create?year=2030'
            : self::BASE . '/group/create';

        $this->assertRejected($url, $form, $field, $value);
    }

    /** @dataProvider invalidValues */
    public function testEditRejects(string $form, string $field, string $value): void
    {
        $url = $form === 'public_holiday'
            ? self::BASE . '/holiday/' . $this->holiday->getId() . '/edit'
            : self::BASE . '/group/' . $this->group->getId() . '/edit';

        $this->assertRejected($url, $form, $field, $value);
    }

    /** The dialog comes back with the error at $field, and nothing is stored. */
    private function assertRejected(string $url, string $form, string $field, string $value): void
    {
        $this->login('ROLE_SUPER_ADMIN');
        $valid = $form === 'public_holiday' ? ['date' => '1/2/2031', 'name' => 'Valid'] : ['name' => 'Valid'];
        $before = $this->storedRows();

        $response = $this->submit($url, $form, [$field => $value] + $valid);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $input = sprintf('/<input[^>]*name="%s\[%s\]"[^>]*is-invalid/', $form, $field);
        self::assertMatchesRegularExpression($input, (string) $response->getContent());
        self::assertSame($before, $this->storedRows());
    }

    /** @return list<array<string, mixed>> */
    private function storedRows(): array
    {
        $connection = $this->entityManager->getConnection();

        return array_merge(
            $connection->fetchAllAssociative('SELECT * FROM kimai2_ext_holiday_ph_group ORDER BY id'),
            $connection->fetchAllAssociative('SELECT * FROM kimai2_ext_holiday_public ORDER BY id'),
        );
    }

    private function login(string $role): void
    {
        $user = $this->createUser('holiday_editor');
        $user->addRole($role);
        // Otherwise Kimai sends a new user to its wizards
        $wizards = new UserPreference('__wizards__', 'intro,profile');
        $user->addPreference($wizards);
        // Kimai's users are tracked explicitly: without persist() the role is not stored
        $this->store($user, $wizards);

        $this->session = new Session(new MockArraySessionStorage(self::SESSION_NAME));
        $this->session->set('_security_' . self::FIREWALL, serialize(new UsernamePasswordToken($user, self::FIREWALL, $user->getRoles())));
    }

    /** @param array<string, mixed>|null $post */
    private function send(string $url, ?array $post = null): Response
    {
        $request = Request::create($url, $post === null ? Request::METHOD_GET : Request::METHOD_POST, $post ?? []);
        $request->setSession($this->session);
        $request->cookies->set(self::SESSION_NAME, 'test');
        $request->headers->set('X-Requested-With', 'Kimai-Modal');

        return $this->kernel->handle($request, HttpKernelInterface::MAIN_REQUEST);
    }

    /** Opens the dialog for its CSRF token, then saves it with $fields. */
    private function submit(string $url, string $form, array $fields): Response
    {
        $dialog = (string) $this->send($url)->getContent();
        self::assertSame(1, preg_match('/name="' . $form . '\[_token\]"[^>]*value="([^"]+)"/', $dialog, $token), $dialog);

        return $this->send($url, [$form => $fields + ['_token' => $token[1]]]);
    }
}
