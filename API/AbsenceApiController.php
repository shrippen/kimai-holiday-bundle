<?php

namespace KimaiPlugin\HolidayBundle\API;

use App\Entity\User;
use App\Repository\UserRepository;
use KimaiPlugin\HolidayBundle\Entity\Absence;
use KimaiPlugin\HolidayBundle\Enum\AbsenceType;
use KimaiPlugin\HolidayBundle\Repository\AbsenceRepository;
use KimaiPlugin\HolidayBundle\Repository\PublicHolidayRepository;
use KimaiPlugin\HolidayBundle\Service\AbsenceApprovalService;
use KimaiPlugin\HolidayBundle\Service\AbsencePermissions;
use KimaiPlugin\HolidayBundle\Service\UserWorkContract;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route(path: '/holiday')]
class AbsenceApiController extends AbstractController
{
    public function __construct(
        private readonly AbsenceRepository $absenceRepository,
        private readonly AbsenceApprovalService $approvalService,
        private readonly AbsencePermissions $permissions,
        private readonly UserRepository $userRepository,
        private readonly UserWorkContract $userWorkContract,
        private readonly PublicHolidayRepository $publicHolidayRepository,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(path: '/absences/types', name: 'api_holiday_absence_types', methods: ['GET'])]
    #[IsGranted('absence')]
    public function types(): JsonResponse
    {
        $types = [];
        foreach (AbsenceType::cases() as $type) {
            $types[] = [
                'value' => $type->value,
                'label' => $this->translator->trans($type->label()),
                'requiresApproval' => $type->requiresApproval(),
            ];
        }

        return $this->json($types);
    }

    #[Route(path: '/absences', name: 'api_holiday_absences', methods: ['GET'])]
    #[IsGranted('absence')]
    public function list(Request $request): JsonResponse
    {
        /** @var User $current */
        $current = $this->getUser();
        $year = $request->query->getInt('year', (int) date('Y'));
        $userId = $request->query->getInt('user');
        $user = $current;

        if ($userId > 0 && $userId !== $current->getId()) {
            if (!$this->permissions->canListOthers()) {
                throw $this->createAccessDeniedException();
            }
            $user = $this->userRepository->find($userId);
            if (!$user instanceof User) {
                throw $this->createNotFoundException();
            }
            $this->assertCanAccessUser($user);
        }

        $absences = $this->absenceRepository->findByUserAndYear($user, $year);

        return $this->json(array_map([$this, 'serializeAbsence'], $absences));
    }

    #[Route(path: '/absences', name: 'api_holiday_absences_create', methods: ['POST'])]
    #[IsGranted('absence')]
    public function create(Request $request): JsonResponse
    {
        /** @var User $current */
        $current = $this->getUser();
        $data = json_decode($request->getContent(), true);
        if (!\is_array($data)) {
            return $this->error('holiday.error.invalid_json');
        }

        $user = $current;
        if (!empty($data['user']) && (int) $data['user'] !== $current->getId()) {
            if (!$this->permissions->canEditOthers()) {
                throw $this->createAccessDeniedException();
            }
            $user = $this->userRepository->find((int) $data['user']);
            if (!$user instanceof User) {
                throw $this->createNotFoundException();
            }
        }
        if (!$this->permissions->canEditFor($user)) {
            throw $this->createAccessDeniedException();
        }

        $absence = new Absence();
        $absence->setUser($user);
        $absence->setStartDate(new \DateTimeImmutable('today'));
        $absence->setEndDate(new \DateTimeImmutable('today'));
        // without an end date the absence is one day
        $data['endDate'] ??= $data['startDate'] ?? null;
        $error = $this->readFields($absence, $data);
        if ($error !== null) {
            return $this->error($error);
        }

        try {
            $this->approvalService->create($absence, $current);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return $this->error($e->getMessage());
        }

        return $this->json($this->serializeAbsence($absence), 201);
    }

    // update and delete: like the edit and delete pages, no "absence" gate. The owner stays.
    #[Route(path: '/absences/{id}', name: 'api_holiday_absence_update', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function update(Request $request, Absence $absence): JsonResponse
    {
        $this->assertCanEdit($absence);

        $data = json_decode($request->getContent(), true);
        if (!\is_array($data)) {
            return $this->error('holiday.error.invalid_json');
        }

        // Saving asks for approval again: not for a request that changes nothing, e.g. {"coment": "x"}
        if (!$this->hasField($data)) {
            return $this->error('holiday.error.no_field');
        }

        // the service also checks the locks of the old range
        $previousStart = $absence->getStartDate();
        $previousEnd = $absence->getEndDate();
        $error = $this->readFields($absence, $data);
        if ($error !== null) {
            return $this->error($error);
        }

        try {
            $this->approvalService->update($absence, $this->getUser(), $previousStart, $previousEnd);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return $this->error($e->getMessage());
        }

        return $this->json($this->serializeAbsence($absence));
    }

    #[Route(path: '/absences/{id}', name: 'api_holiday_absence_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function delete(Absence $absence): Response
    {
        if (!$this->permissions->canDelete($absence)) {
            throw $this->createAccessDeniedException();
        }

        try {
            $this->approvalService->delete($absence);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return $this->error($e->getMessage());
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    // Takes any status, like saving the edit page: the absence is decided again. Also like there, a type
    // without approval (sickness) stays as it is.
    #[Route(path: '/absences/{id}/request', name: 'api_holiday_absence_request', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function requestApproval(Absence $absence): JsonResponse
    {
        $this->assertCanEdit($absence);
        if (!$absence->getType()->requiresApproval()) {
            return $this->error('holiday.error.no_approval_needed');
        }

        try {
            $this->approvalService->validate($absence);
            $this->approvalService->request($absence);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return $this->error($e->getMessage());
        }

        return $this->json($this->serializeAbsence($absence));
    }

    #[Route(path: '/absences/{id}/approve', name: 'api_holiday_absence_approve', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[IsGranted('absence')]
    public function approve(Absence $absence): JsonResponse
    {
        $this->assertCanApprove($absence);

        try {
            $this->approvalService->approve($absence, $this->getUser());
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return $this->error($e->getMessage());
        }

        return $this->json($this->serializeAbsence($absence));
    }

    #[Route(path: '/absences/{id}/reject', name: 'api_holiday_absence_reject', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[IsGranted('absence')]
    public function reject(Absence $absence): JsonResponse
    {
        $this->assertCanApprove($absence);

        try {
            $this->approvalService->reject($absence, $this->getUser());
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return $this->error($e->getMessage());
        }

        return $this->json($this->serializeAbsence($absence));
    }

    #[Route(path: '/public-holidays', name: 'api_holiday_public_holidays', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function publicHolidays(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();
        $year = $request->query->getInt('year', (int) date('Y'));
        $group = $this->userWorkContract->getPublicHolidayGroup($user);
        if ($group === null) {
            return $this->json([]);
        }

        $holidays = $this->publicHolidayRepository->findByGroupAndYear($group, $year);

        return $this->json(array_map(static fn ($h) => [
            'id' => $h->getId(),
            'date' => $h->getDate()?->format('Y-m-d'),
            'name' => $h->getName(),
            'halfDay' => $h->isHalfDay(),
            'group' => $group->getName(),
        ], $holidays));
    }

    #[Route(path: '/public-holidays/calendar', name: 'api_holiday_public_holidays_calendar', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function publicHolidaysCalendar(Request $request): JsonResponse
    {
        return $this->publicHolidays($request);
    }

    private function assertCanEdit(Absence $absence): void
    {
        if (!$this->permissions->canEdit($absence)) {
            throw $this->createAccessDeniedException();
        }
    }

    private function assertCanApprove(Absence $absence): void
    {
        if (!$this->permissions->canApprove($absence)) {
            throw $this->createAccessDeniedException();
        }
    }

    private function assertCanAccessUser(User $user): void
    {
        if (!$this->permissions->canAccessUser($user)) {
            throw $this->createAccessDeniedException();
        }
    }

    /**
     * Whether $data holds a field readFields() would write; null counts only where it clears.
     *
     * @param array<mixed> $data
     */
    private function hasField(array $data): bool
    {
        return isset($data['type']) || isset($data['startDate']) || isset($data['endDate']) || isset($data['halfDay'])
            || \array_key_exists('duration', $data) || \array_key_exists('comment', $data);
    }

    /**
     * Writes the sent fields to the absence, the others stay. Shared by POST and PATCH.
     *
     * @param array<mixed> $data e.g. {"type": "sickness", "endDate": "2026-03-04"}
     * @return string|null translation key of the first invalid field
     */
    private function readFields(Absence $absence, array $data): ?string
    {
        if (isset($data['type'])) {
            $type = \is_string($data['type']) ? AbsenceType::tryFrom($data['type']) : null;
            if ($type === null) {
                return 'holiday.error.invalid_type';
            }
            $absence->setType($type);
        }

        if (isset($data['startDate'])) {
            $start = $this->parseDate($data['startDate']);
            if ($start === null) {
                return 'holiday.error.invalid_date';
            }
            $absence->setStartDate($start);
        }

        if (isset($data['endDate'])) {
            $end = $this->parseDate($data['endDate']);
            if ($end === null) {
                return 'holiday.error.invalid_date';
            }
            $absence->setEndDate($end);
        }

        return $this->readDetails($absence, $data);
    }

    /**
     * @param array<mixed> $data
     */
    private function readDetails(Absence $absence, array $data): ?string
    {
        if (isset($data['halfDay'])) {
            // also 0/1 and "false", which a plain cast would read as true
            $halfDay = filter_var($data['halfDay'], \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE);
            if ($halfDay === null) {
                return 'holiday.error.invalid_half_day';
            }
            $absence->setHalfDay($halfDay);
        }

        // null clears duration and comment
        if (\array_key_exists('duration', $data)) {
            if ($data['duration'] !== null && !is_numeric($data['duration'])) {
                return 'holiday.error.invalid_duration';
            }
            $absence->setDuration($data['duration'] === null ? null : (int) $data['duration']);
        }

        if (\array_key_exists('comment', $data)) {
            if ($data['comment'] !== null && !\is_string($data['comment'])) {
                return 'holiday.error.invalid_comment';
            }
            $absence->setComment($data['comment']);
        }

        return null;
    }

    private function parseDate(mixed $value): ?\DateTimeImmutable
    {
        if (!\is_string($value)) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            return null;
        }

        return $date;
    }

    private function error(string $message): JsonResponse
    {
        return $this->json(['message' => $this->translator->trans($message, [], 'flashmessages')], 400);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeAbsence(Absence $absence): array
    {
        return [
            'id' => $absence->getId(),
            'user' => $absence->getUser()?->getId(),
            'type' => $absence->getType()->value,
            'status' => $absence->getStatus()->value,
            'startDate' => $absence->getStartDate()?->format('Y-m-d'),
            'endDate' => $absence->getEndDate()?->format('Y-m-d'),
            'halfDay' => $absence->isHalfDay(),
            'duration' => $absence->getDuration(),
            'comment' => $absence->getComment(),
        ];
    }
}
