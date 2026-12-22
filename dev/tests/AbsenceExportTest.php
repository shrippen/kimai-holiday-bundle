<?php

declare(strict_types=1);

namespace KimaiPlugin\HolidayBundle\Tests;

use App\Entity\User;
use KimaiPlugin\HolidayBundle\Entity\Absence;
use KimaiPlugin\HolidayBundle\Enum\AbsenceStatus;
use KimaiPlugin\HolidayBundle\Enum\AbsenceType;
use KimaiPlugin\HolidayBundle\Service\AbsenceExcelExporter;

/**
 * The CSV export of one year. 2026: Fri 6 March, Sat 7, Sun 8, Mon 9; Thu 31 December, Fri 1 January 2027.
 */
final class AbsenceExportTest extends DatabaseTestCase
{
    private const BOM = "\xEF\xBB\xBF";

    public function testGerman(): void
    {
        $user = $this->createUser('anna');
        $vacation = $this->absence($user, AbsenceType::VACATION, '2026-03-06', '2026-03-09');

        self::assertSame([
            ['Benutzer', 'Typ', 'Status', 'Beginn', 'Ende', 'Tage', 'Halber Tag', 'Dauer (Stunden)', 'Kommentar'],
            ['anna', 'Urlaub', 'Beantragt', '2026-03-06', '2026-03-09', '2', 'Nein', '', ''],
        ], $this->export('de', $user, [$vacation], 2026));
    }

    public function testEnglish(): void
    {
        $user = $this->createUser('anna');
        $sickness = $this->absence($user, AbsenceType::SICKNESS, '2026-03-06');
        $sickness->setStatus(AbsenceStatus::APPROVED);
        $sickness->setHalfDay(true);

        self::assertSame([
            ['User', 'Type', 'Status', 'Start', 'End', 'Days', 'Half day', 'Duration (hours)', 'Comment'],
            ['anna', 'Sickness', 'Approved', '2026-03-06', '2026-03-06', '0.5', 'Yes', '', ''],
        ], $this->export('en', $user, [$sickness], 2026));
    }

    /** The page shows a new absence as "open", not as "new". */
    public function testNewStatusAsOnPage(): void
    {
        $user = $this->createUser('anna');
        $absence = $this->absence($user, AbsenceType::VACATION, '2026-03-06');
        $absence->setStatus(AbsenceStatus::NEW);

        self::assertSame('Offen', $this->export('de', $user, [$absence], 2026)[1][2]);
    }

    public function testDaysOfExportedYear(): void
    {
        $user = $this->createUser('anna');
        $vacation = $this->absence($user, AbsenceType::VACATION, '2026-12-31', '2027-01-04');

        self::assertSame('1', $this->export('en', $user, [$vacation], 2026)[1][5]);
        self::assertSame('2', $this->export('en', $user, [$vacation], 2027)[1][5]);
    }

    public function testHalfDayInGerman(): void
    {
        $user = $this->createUser('anna');
        $vacation = $this->absence($user, AbsenceType::VACATION, '2026-03-06')->setHalfDay(true);

        self::assertSame('0,5', $this->export('de', $user, [$vacation], 2026)[1][5]);
    }

    public function testDurationInHours(): void
    {
        $user = $this->createUser('anna');
        $other = $this->absence($user, AbsenceType::OTHER, '2026-03-06');
        $other->setDuration(9000);

        // A German spreadsheet reads "2.5" as text and leaves it out of sums.
        self::assertSame('2,5', $this->export('de', $user, [$other], 2026)[1][7]);
        self::assertSame('2.5', $this->export('en', $user, [$other], 2026)[1][7]);
    }

    public function testFormulaProtection(): void
    {
        $user = $this->createUser('anna');
        $absences = [];
        foreach (['=1+1', '+49', '-5', '@cmd'] as $comment) {
            $absence = $this->absence($user, AbsenceType::VACATION, '2026-03-06');
            $absence->setComment($comment);
            $absences[] = $absence;
        }

        $rows = \array_slice($this->export('de', $user, $absences, 2026), 1);

        self::assertSame(["'=1+1", "'+49", "'-5", "'@cmd"], array_column($rows, 8));
    }

    private function absence(User $user, AbsenceType $type, string $start, ?string $end = null): Absence
    {
        $absence = new Absence();
        $absence->setUser($user);
        $absence->setType($type);
        $absence->setStatus(AbsenceStatus::REQUESTED);
        $absence->setStartDate(new \DateTimeImmutable($start));
        $absence->setEndDate(new \DateTimeImmutable($end ?? $start));

        return $absence;
    }

    /**
     * The file as rows of fields, without the byte order mark that makes Excel read UTF-8.
     *
     * @param list<Absence> $absences
     * @return list<list<string>>
     */
    private function export(string $locale, User $user, array $absences, int $year): array
    {
        $this->kernel->getContainer()->get('translator')->setLocale($locale);
        $csv = $this->service(AbsenceExcelExporter::class)->exportCsv($user, $absences, $year);

        self::assertStringStartsWith(self::BOM, $csv);
        $lines = explode("\n", rtrim(substr($csv, \strlen(self::BOM)), "\n"));

        return array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''), $lines);
    }
}
