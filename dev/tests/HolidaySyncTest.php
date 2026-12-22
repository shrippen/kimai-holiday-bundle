<?php

declare(strict_types=1);

namespace KimaiPlugin\HolidayBundle\Tests;

use KimaiPlugin\HolidayBundle\Command\SyncIcsCommand;
use KimaiPlugin\HolidayBundle\Entity\PublicHolidayGroup;
use KimaiPlugin\HolidayBundle\Repository\PublicHolidayGroupRepository;
use KimaiPlugin\HolidayBundle\Repository\PublicHolidayRepository;
use KimaiPlugin\HolidayBundle\Service\HolidayIcsCatalog;
use KimaiPlugin\HolidayBundle\Service\HolidayImporter;
use KimaiPlugin\HolidayBundle\Service\IcsHolidayParser;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The re-sync of all ICS subscriptions, without network access.
 */
final class HolidaySyncTest extends DatabaseTestCase
{
    // A public IP as host: passes the private-network guard without DNS.
    private const BROKEN_URL = 'https://93.184.216.34/broken.ics';
    private const IMPOSSIBLE_URL = 'https://93.184.216.34/impossible.ics';
    private const WORKING_URL = 'https://93.184.216.34/working.ics';

    public function testBrokenCalendarDoesNotStopSync(): void
    {
        $this->createGroup('A broken', self::BROKEN_URL);
        $working = $this->createGroup('B working', self::WORKING_URL);

        $tester = $this->runSync();

        $holidays = $this->service(PublicHolidayRepository::class)->findByGroupAndYear($working, 2030);
        self::assertCount(1, $holidays);
        self::assertSame(Command::FAILURE, $tester->getStatusCode());

        // SymfonyStyle wraps long lines.
        $output = preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('A broken: Could not download or parse the ICS calendar.', $output);
        self::assertStringContainsString('Synced 1 holiday group(s), added 1 new holiday(s).', $output);
    }

    public function testSuccessfulSync(): void
    {
        $this->createGroup('B working', self::WORKING_URL);

        $tester = $this->runSync();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('[OK] Synced 1 holiday group(s), added 1 new holiday(s).', $tester->getDisplay());
    }

    public function testImpossibleDateIsSkipped(): void
    {
        $this->createGroup('A impossible', self::IMPOSSIBLE_URL);
        $this->createGroup('B working', self::WORKING_URL);

        $tester = $this->runSync();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Synced 2 holiday group(s), added 2 new holiday(s).', $tester->getDisplay());
    }

    public function testRejectedUrlGetsReadableMessage(): void
    {
        $this->createGroup('A rejected', 'https://');

        $output = preg_replace('/\s+/', ' ', $this->runSync()->getDisplay());

        self::assertStringContainsString('A rejected: Could not download or parse the ICS calendar.', $output);
    }

    private function createGroup(string $name, string $url): PublicHolidayGroup
    {
        $group = (new PublicHolidayGroup())->setName($name);
        $group->setIcsUrl($url);
        $group->setIcsFromYear(2030);
        $this->service(PublicHolidayGroupRepository::class)->save($group);

        return $group;
    }

    private function runSync(): CommandTester
    {
        $client = new MockHttpClient(static function (string $method, string $url): MockResponse {
            if ($url === self::BROKEN_URL) {
                return new MockResponse('', ['http_code' => 404]);
            }

            $events = self::event('20300101');
            if ($url === self::IMPOSSIBLE_URL) {
                $events = self::event('20301345') . $events;
            }

            return new MockResponse("BEGIN:VCALENDAR\n" . $events . "END:VCALENDAR\n");
        });

        $importer = new HolidayImporter(
            $this->service(PublicHolidayRepository::class),
            $this->service(PublicHolidayGroupRepository::class),
            $client,
            new NullLogger(),
            new HolidayIcsCatalog(),
            new IcsHolidayParser(),
        );
        $tester = new CommandTester(new SyncIcsCommand($importer, $this->service('translator')));
        $tester->execute([]);

        return $tester;
    }

    private static function event(string $date): string
    {
        return "BEGIN:VEVENT\nDTSTART;VALUE=DATE:$date\nSUMMARY:New Year\nEND:VEVENT\n";
    }
}
