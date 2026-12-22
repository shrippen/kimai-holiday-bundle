<?php

namespace KimaiPlugin\HolidayBundle\Service;

/**
 * Minimal ICS (iCalendar) parser for public-holiday VEVENT entries.
 */
class IcsHolidayParser
{
    /** Width of the name column of public holidays. */
    private const MAX_NAME_LENGTH = 255;

    /**
     * @param int|null $fromYear If set, keep events on/after 1 January of this year (future years included).
     *
     * @return list<array{date: string, name: string}>
     */
    public function parse(string $ics, ?int $fromYear = null): array
    {
        $ics = str_replace(["\r\n", "\r"], "\n", $ics);
        // Unfold continued lines (RFC 5545)
        $ics = preg_replace("/\n[ \t]/", '', $ics) ?? $ics;

        $events = [];
        if (!preg_match_all('/BEGIN:VEVENT(.*?)END:VEVENT/s', $ics, $blocks)) {
            return [];
        }

        foreach ($blocks[1] as $block) {
            $date = $this->extractDate($block);
            $name = $this->extractSummary($block);
            if ($date === null || $name === null || $name === '') {
                continue;
            }
            if ($fromYear !== null && (int) substr($date, 0, 4) < $fromYear) {
                continue;
            }
            $events[] = ['date' => $date, 'name' => $name];
        }

        // Dedupe by date+name
        $unique = [];
        foreach ($events as $event) {
            $key = $event['date'] . "\0" . $event['name'];
            $unique[$key] = $event;
        }
        $events = array_values($unique);
        usort($events, static fn (array $a, array $b): int => strcmp($a['date'], $b['date']));

        return $events;
    }

    private function extractDate(string $block): ?string
    {
        // DTSTART;VALUE=DATE:20260101  or  DTSTART:20260101T000000Z  or  DTSTART;TZID=...:20260101T000000
        if (!preg_match('/^DTSTART[^:]*:([0-9]{8})/mi', $block, $m)) {
            return null;
        }

        $year = substr($m[1], 0, 4);
        $month = substr($m[1], 4, 2);
        $day = substr($m[1], 6, 2);

        // Skip impossible dates, e.g. 20261345: they would abort the import when stored.
        if (!checkdate((int) $month, (int) $day, (int) $year)) {
            return null;
        }

        return sprintf('%s-%s-%s', $year, $month, $day);
    }

    private function extractSummary(string $block): ?string
    {
        if (!preg_match('/^SUMMARY[^:]*:(.*)$/mi', $block, $m)) {
            return null;
        }

        $name = trim($m[1]);
        // Unescape ICS text
        $name = str_replace(['\\\\', '\\;', '\\,', '\\n', '\\N'], ['\\', ';', ',', "\n", "\n"], $name);

        // The database refuses other encodings and longer names, which would abort the whole sync.
        if (!mb_check_encoding($name, 'UTF-8')) {
            $name = mb_convert_encoding($name, 'UTF-8', 'Windows-1252');
        }

        return mb_substr(trim($name), 0, self::MAX_NAME_LENGTH);
    }
}
