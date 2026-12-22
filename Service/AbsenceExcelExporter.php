<?php

namespace KimaiPlugin\HolidayBundle\Service;

use App\Entity\User;
use KimaiPlugin\HolidayBundle\Entity\Absence;
use KimaiPlugin\HolidayBundle\Enum\AbsenceStatus;
use Symfony\Contracts\Translation\TranslatorInterface;

class AbsenceExcelExporter
{
    /** Byte order mark, without it Excel garbles umlauts. */
    private const UTF8_BOM = "\xEF\xBB\xBF";
    private const SECONDS_PER_HOUR = 3600;

    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly AbsenceWorkdayHelper $workdayHelper,
    ) {
    }

    /**
     * Texts and numbers in the language of the request, e.g. 2,5 in German: a spreadsheet reads 2.5 as text there.
     *
     * @param Absence[] $absences
     * @param int $year limits the days of an absence to this year, as on the absence page
     */
    public function exportCsv(User $user, array $absences, int $year): string
    {
        $numbers = new \NumberFormatter($this->translator->getLocale(), \NumberFormatter::DECIMAL);
        $numbers->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, 2);
        $numbers->setAttribute(\NumberFormatter::GROUPING_USED, 0);

        $lines = [];
        $lines[] = $this->csvLine(array_map($this->translator->trans(...), [
            'user',
            'holiday.absence.type',
            'status',
            'holiday.absence.start',
            'holiday.absence.end',
            'holiday.absence.days',
            'holiday.absence.half_day',
            'holiday.absence.duration',
            'comment',
        ]));

        foreach ($absences as $absence) {
            $duration = $absence->getDuration();
            $lines[] = $this->csvLine([
                $user->getDisplayName(),
                $this->translator->trans($absence->getType()->label()),
                $this->statusText($absence->getStatus()),
                $absence->getStartDate()?->format('Y-m-d') ?? '',
                $absence->getEndDate()?->format('Y-m-d') ?? '',
                (string) $numbers->format($this->workdayHelper->countDays($absence, $year)),
                $this->translator->trans($absence->isHalfDay() ? 'yes' : 'no'),
                $duration === null ? '' : (string) $numbers->format($duration / self::SECONDS_PER_HOUR),
                $absence->getComment() ?? '',
            ]);
        }

        return self::UTF8_BOM . implode("\n", $lines) . "\n";
    }

    /** The text of the status badge on the absence page (kit), which calls a new absence "open". */
    private function statusText(AbsenceStatus $status): string
    {
        $key = $status === AbsenceStatus::NEW ? 'open' : $status->value;

        return $this->translator->trans('kpu.status.' . $key, [], 'kpu');
    }

    /**
     * @param list<string> $fields
     */
    private function csvLine(array $fields): string
    {
        return implode(',', array_map(static function (string $field): string {
            // Prevent formula injection when the file is opened in a spreadsheet application.
            if ($field !== '' && \in_array($field[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                $field = "'" . $field;
            }
            $escaped = str_replace('"', '""', $field);

            return '"' . $escaped . '"';
        }, $fields));
    }
}
