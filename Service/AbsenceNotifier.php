<?php

namespace KimaiPlugin\HolidayBundle\Service;

use App\Configuration\LocaleService;
use App\Entity\User;
use App\Utils\LocaleFormatter;
use KimaiPlugin\HolidayBundle\Entity\Absence;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class AbsenceNotifier
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly LoggerInterface $logger,
        private readonly TranslatorInterface $translator,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly LocaleService $localeService,
        private readonly AbsencePermissions $permissions,
    ) {
    }

    public function notifyRequested(Absence $absence): void
    {
        $user = $absence->getUser();
        if ($user === null) {
            return;
        }

        $supervisor = method_exists($user, 'getSupervisor') ? $user->getSupervisor() : null;

        // Without a supervisor the approving team leads are told, so no request is left lying
        $deciders = $supervisor !== null ? [$supervisor] : $this->permissions->findApprovingLeads($user);

        $this->notify($absence, 'holiday.mail.requested', $user, ...$deciders);
    }

    public function notifyApproved(Absence $absence): void
    {
        $this->notify($absence, 'holiday.mail.approved', $absence->getUser());
    }

    public function notifyRejected(Absence $absence): void
    {
        $this->notify($absence, 'holiday.mail.rejected', $absence->getUser());
    }

    // One mail per address, so each is written for its reader; a failure does not stop the others.
    private function notify(Absence $absence, string $key, ?User ...$recipients): void
    {
        $sent = [];
        foreach ($recipients as $recipient) {
            $address = $recipient?->getEmail();
            if ($recipient === null || $address === null || $address === '' || isset($sent[$address])) {
                continue;
            }
            $sent[$address] = true;

            try {
                $this->mailer->send($this->compose($absence, $key, $recipient)->to($address));
            } catch (\Throwable $e) {
                $this->logger->warning('HolidayBundle: failed to send absence email: ' . $e->getMessage());
            }
        }
    }

    // As in Kimai: texts and URL follow the user's language, dates the user's locale.
    private function compose(Absence $absence, string $key, User $recipient): Email
    {
        $language = $this->localeService->getNearestTranslationLocale($recipient->getLanguage());
        $formatter = new LocaleFormatter($this->localeService, $recipient->getLocale());
        $owner = $absence->getUser();

        // e.g. /de/holiday/absence/2026?user=5 for a supervisor
        $link = ['_locale' => $language, 'year' => $absence->getStartDate()?->format('Y')];
        if ($recipient !== $owner) {
            $link['user'] = $owner?->getId();
        }

        $body = $this->translator->trans($key . '.body', [
            '%user%' => $owner?->getDisplayName() ?? '',
            '%type%' => $this->translator->trans($absence->getType()->label(), [], null, $language),
            '%start%' => $formatter->dateShort($absence->getStartDate()) ?? '',
            '%end%' => $formatter->dateShort($absence->getEndDate()) ?? '',
            '%comment%' => $absence->getComment() ?? '',
            '%url%' => $this->urlGenerator->generate('holiday_absence', $link, UrlGeneratorInterface::ABSOLUTE_URL),
        ], null, $language);

        return (new Email())
            ->subject($this->translator->trans($key . '.subject', [], null, $language))
            ->text($body);
    }
}
