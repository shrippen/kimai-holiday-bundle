<?php

declare(strict_types=1);

namespace KimaiPlugin\HolidayBundle\Tests;

use App\Entity\User;
use App\Entity\UserPreference;
use KimaiPlugin\HolidayBundle\Entity\Absence;
use KimaiPlugin\HolidayBundle\Enum\AbsenceType;
use KimaiPlugin\HolidayBundle\Repository\ManualBookingRepository;
use KimaiPlugin\HolidayBundle\Service\AbsenceApprovalService;
use KimaiPlugin\HolidayBundle\Service\MonthLockService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Lock and unlock a month from the row menu of Kimai's working times page.
 */
final class MonthLockTest extends DatabaseTestCase
{
    private const SESSION_NAME = 'KIMAI_SESSION';
    private const FIREWALL = 'secured_area';
    private const YEAR = 2025;
    private const INDICATOR = 'aria-label="Absences and bookings locked"';

    private Session $session;

    public function testLockAndUnlock(): void
    {
        $this->login('ROLE_SUPER_ADMIN');
        $employee = $this->createUser('holiday_locked');
        // Kimai's user picker on the working times page offers enabled users only
        $employee->setEnabled(true);
        $this->store($employee);
        $page = $this->page($employee);
        self::assertStringContainsString($this->url(3, 'lock', $employee), $page);
        self::assertStringNotContainsString($this->url(3, 'unlock', $employee), $page);
        self::assertStringNotContainsString(self::INDICATOR, $page);

        $this->submit($this->url(3, 'lock', $employee));

        // Earlier months of the year are locked with it
        self::assertSame([1, 2, 3], $this->lockedMonths($employee));
        $page = $this->page($employee);
        self::assertStringContainsString($this->url(3, 'unlock', $employee), $page);
        self::assertStringContainsString($this->url(4, 'lock', $employee), $page);
        self::assertSame(3, substr_count($page, self::INDICATOR));

        $this->submit($this->url(2, 'unlock', $employee));

        self::assertSame([1], $this->lockedMonths($employee));
        self::assertSame(1, substr_count($this->page($employee), self::INDICATOR));
    }

    public function testLockedMonthRejectsAbsence(): void
    {
        $admin = $this->login('ROLE_SUPER_ADMIN');
        $this->service(MonthLockService::class)->lock($admin, self::YEAR, 3, $admin);
        $day = new \DateTimeImmutable(self::YEAR . '-03-03');
        $absence = (new Absence())->setUser($admin)->setType(AbsenceType::VACATION)->setStartDate($day)->setEndDate($day);

        $this->expectExceptionMessage('holiday.error.month_locked');
        $this->service(AbsenceApprovalService::class)->create($absence, $admin);
    }

    public function testLockedMonthRejectsBooking(): void
    {
        $admin = $this->login('ROLE_SUPER_ADMIN');
        $this->service(MonthLockService::class)->lock($admin, self::YEAR, 3, $admin);

        // Working time and vacation days alike
        foreach (['time', 'holiday'] as $kind) {
            $response = $this->book($kind, '3/31/' . self::YEAR);
            self::assertStringContainsString('This month is locked and cannot be modified.', (string) $response->getContent());
        }
        self::assertSame([], $this->bookings($admin));

        self::assertSame(Response::HTTP_FOUND, $this->book('time', '4/1/' . self::YEAR)->getStatusCode());
        self::assertSame([self::YEAR . '-04-01'], $this->bookings($admin));
    }

    public function testWithoutPermission(): void
    {
        $user = $this->login(User::ROLE_USER);
        $this->service(MonthLockService::class)->lock($user, self::YEAR, 1, $user);

        $page = $this->page($user);

        // Sees the state, gets no action
        self::assertSame(1, substr_count($page, self::INDICATOR));
        self::assertStringNotContainsString('/lock?user=', $page);
        self::assertStringNotContainsString('/unlock?user=', $page);
        foreach ([$this->url(2, 'lock', $user), $this->url(1, 'unlock', $user)] as $url) {
            self::assertSame(Response::HTTP_FORBIDDEN, $this->send($url)->getStatusCode(), $url);
            self::assertSame(Response::HTTP_FORBIDDEN, $this->send($url, ['_token' => 'x'])->getStatusCode(), $url);
        }
        self::assertSame([1], $this->lockedMonths($user));
    }

    public function testNeedsCsrfToken(): void
    {
        $admin = $this->login('ROLE_SUPER_ADMIN');

        $response = $this->send($this->url(3, 'lock', $admin), ['_token' => 'wrong']);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame([], $this->lockedMonths($admin));
    }

    private function url(int $month, string $action, User $user): string
    {
        return sprintf('/en/holiday/working-times/%d/%d/%s?user=%d', self::YEAR, $month, $action, $user->getId());
    }

    private function page(User $user): string
    {
        $response = $this->send(sprintf('/en/contract?user=%d&date=%d-01-01', $user->getId(), self::YEAR), null, false);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        return (string) $response->getContent();
    }

    /** Fills in the booking page, e.g. book('time', '3/31/2025'). */
    private function book(string $kind, string $date): Response
    {
        $url = '/en/holiday/booking/create';
        $page = (string) $this->send($url, null, false)->getContent();
        self::assertSame(1, preg_match('/name="manual_booking\[_token\]"[^>]*value="([^"]+)"/', $page, $token), $page);

        return $this->send($url, ['manual_booking' => [
            'kind' => $kind,
            'amount' => '2',
            'bookingDate' => $date,
            'comment' => 'Correction',
            '_token' => $token[1],
        ]], false);
    }

    /** @return list<string> dates of the user's bookings */
    private function bookings(User $user): array
    {
        $bookings = $this->service(ManualBookingRepository::class)->findByUserAndYear($user, self::YEAR);

        return array_map(static fn ($booking): string => (string) $booking->getBookingDate()?->format('Y-m-d'), $bookings);
    }

    /** @return list<int> */
    private function lockedMonths(User $user): array
    {
        return array_keys(array_filter($this->service(MonthLockService::class)->getLocksMap($user, self::YEAR)));
    }

    /** Opens the confirmation for its CSRF token, then confirms. */
    private function submit(string $url): void
    {
        $dialog = (string) $this->send($url)->getContent();
        self::assertSame(1, preg_match('/name="_token"[^>]*value="([^"]+)"/', $dialog, $token), $dialog);

        $response = $this->send($url, ['_token' => $token[1]]);

        // Kimai's modal closes on an empty answer and reloads the page
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('', $response->getContent());
    }

    private function login(string $role): User
    {
        $user = $this->createUser('holiday_locker');
        $user->addRole($role);
        // Otherwise Kimai sends a new user to its wizards
        $wizards = new UserPreference('__wizards__', 'intro,profile');
        $user->addPreference($wizards);
        // Kimai's users are tracked explicitly: without persist() the role is not stored
        $this->store($user, $wizards);

        $this->session = new Session(new MockArraySessionStorage(self::SESSION_NAME));
        $this->session->set('_security_' . self::FIREWALL, serialize(new UsernamePasswordToken($user, self::FIREWALL, $user->getRoles())));

        return $user;
    }

    /** @param array<string, mixed>|null $post */
    private function send(string $url, ?array $post = null, bool $modal = true): Response
    {
        $request = Request::create($url, $post === null ? Request::METHOD_GET : Request::METHOD_POST, $post ?? []);
        $request->setSession($this->session);
        $request->cookies->set(self::SESSION_NAME, 'test');
        if ($modal) {
            $request->headers->set('X-Requested-With', 'Kimai-Modal');
        }

        return $this->kernel->handle($request, HttpKernelInterface::MAIN_REQUEST);
    }
}
