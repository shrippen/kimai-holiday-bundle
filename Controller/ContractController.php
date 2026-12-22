<?php

namespace KimaiPlugin\HolidayBundle\Controller;

use App\Controller\AbstractController;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Utils\PageSetup;
use KimaiPlugin\HolidayBundle\Entity\ManualBooking;
use KimaiPlugin\HolidayBundle\Enum\ManualBookingKind;
use KimaiPlugin\HolidayBundle\Form\ManualBookingType;
use KimaiPlugin\HolidayBundle\Repository\ManualBookingRepository;
use KimaiPlugin\HolidayBundle\Service\MonthLockService;
use KimaiPlugin\HolidayBundle\Service\WorkingTimeCalculator;
use KimaiPlugin\HolidayBundle\Service\WorkingTimePdfExporter;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route(path: '/holiday')]
class ContractController extends AbstractController
{
    use HolidayUiTrait;
    use TargetUserTrait;

    private const LOCK_CSRF_ID = 'holiday_month_lock';

    public function __construct(
        private readonly WorkingTimeCalculator $calculator,
        private readonly MonthLockService $monthLockService,
        private readonly ManualBookingRepository $bookingRepository,
        private readonly WorkingTimePdfExporter $pdfExporter,
        private readonly UserRepository $userRepository,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(path: '/working-times/{year}', name: 'holiday_working_times', defaults: ['year' => null], methods: ['GET', 'POST'], requirements: ['year' => '\d{4}'])]
    #[IsGranted('hours_own_profile')]
    public function workingTimes(Request $request, ?int $year = null): Response
    {
        // Use Kimai's built-in Arbeitszeiten page (extended by this plugin's boxes/events).
        return $this->redirectToRoute('user_contract', array_filter([
            'user' => $request->query->get('user'),
            'date' => $year !== null ? sprintf('%d-01-01', $year) : null,
        ], static fn ($v) => $v !== null && $v !== ''));
    }

    #[Route(path: '/contract/edit', name: 'holiday_contract_edit', methods: ['GET', 'POST'])]
    #[IsGranted('hours_own_profile')]
    public function editContract(Request $request): Response
    {
        $user = $this->getTargetUser($request, $this->userRepository);
        if ($user !== $this->getUser() && !$this->isGranted('contract_other_profile')) {
            throw $this->createAccessDeniedException();
        }

        // Use Kimai's built-in profile → Arbeitsvertrag (extended by this plugin).
        return $this->redirectToRoute('user_profile_contract', [
            'username' => $user->getUserIdentifier(),
        ]);
    }

    #[Route(path: '/working-times/{year}/{month}/lock', name: 'holiday_month_lock', methods: ['GET', 'POST'], requirements: ['year' => '\d{4}', 'month' => '\d{1,2}'])]
    #[IsGranted('approve_times_contract')]
    public function lockMonth(Request $request, int $year, int $month): Response
    {
        $this->assertValidMonth($month);
        $user = $this->getTargetUser($request, $this->userRepository);
        if ($request->isMethod('GET')) {
            return $this->renderLockDialog($user, $year, $month, 'holiday_month_lock', 'holiday.month_lock.lock');
        }
        $this->assertLockCsrf($request);
        $this->monthLockService->lock($user, $year, $month, $this->getUser());
        $this->flashSuccess('action.update.success');

        return $this->formSuccess($request, 'holiday_working_times', ['year' => $year, 'user' => $user->getId()]);
    }

    #[Route(path: '/working-times/{year}/{month}/unlock', name: 'holiday_month_unlock', methods: ['GET', 'POST'], requirements: ['year' => '\d{4}', 'month' => '\d{1,2}'])]
    #[IsGranted('unlock_times_contract')]
    public function unlockMonth(Request $request, int $year, int $month): Response
    {
        $this->assertValidMonth($month);
        $user = $this->getTargetUser($request, $this->userRepository);
        if ($request->isMethod('GET')) {
            return $this->renderLockDialog($user, $year, $month, 'holiday_month_unlock', 'holiday.month_lock.unlock');
        }
        $this->assertLockCsrf($request);
        $this->monthLockService->unlock($user, $year, $month);
        $this->flashSuccess('action.update.success');

        return $this->formSuccess($request, 'holiday_working_times', ['year' => $year, 'user' => $user->getId()]);
    }

    #[Route(path: '/working-times/{year}/{month}/pdf', name: 'holiday_month_pdf', methods: ['GET'], requirements: ['year' => '\d{4}', 'month' => '\d{1,2}'])]
    #[IsGranted('view_booking_contract')]
    public function monthPdf(Request $request, int $year, int $month): Response
    {
        $this->assertValidMonth($month);
        $user = $this->getTargetUser($request, $this->userRepository);
        $yearData = $this->calculator->calculateYear($user, $year);
        $html = $this->pdfExporter->renderHtml($user, $yearData, $month);

        return new Response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Disposition' => sprintf('inline; filename="working-times-%d-%02d.html"', $year, $month),
        ]);
    }

    private function assertValidMonth(int $month): void
    {
        if ($month < 1 || $month > 12) {
            throw $this->createNotFoundException('Invalid month');
        }
    }

    /** Confirmation before (un)locking, in Kimai's modal or as a page; $key: translation key of the action. */
    private function renderLockDialog(User $user, int $year, int $month, string $route, string $key): Response
    {
        $back = ['year' => $year, 'user' => $user->getId()];
        $form = $this->container->get('form.factory')->createNamed('', FormType::class, null, [
            'action' => $this->generateUrl($route, ['year' => $year, 'month' => $month, 'user' => $user->getId()]),
            'method' => 'POST',
            'csrf_field_name' => '_token',
            'csrf_token_id' => self::LOCK_CSRF_ID,
            // Kimai's working times page reloads itself on this event
            'attr' => ['data-form-event' => 'kimai.workingTimesUpdate'],
        ]);

        $page = new PageSetup($key);
        $page->setHelp($this->helpUrl('month-lock'));

        return $this->render('@Holiday/contract/month_lock.html.twig', [
            'page_setup' => $page,
            'form' => $form->createView(),
            'title' => $key,
            'message' => $key . '_message',
            'target_user' => $user,
            'month' => new \DateTimeImmutable(sprintf('%d-%02d-01', $year, $month)),
            'back' => $this->generateUrl('holiday_working_times', $back),
        ]);
    }

    private function assertLockCsrf(Request $request): void
    {
        if (!$this->isCsrfTokenValid(self::LOCK_CSRF_ID, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token');
        }
    }

    #[Route(path: '/booking/create', name: 'holiday_booking_create', methods: ['GET', 'POST'])]
    #[IsGranted('create_booking_contract')]
    public function createBooking(Request $request): Response
    {
        $user = $this->getTargetUser($request, $this->userRepository);
        $form = $this->createForm(ManualBookingType::class);
        $form->handleRequest($request);

        // No booking is added to a locked month, e.g. no overtime on 31 March once March is locked
        $day = $form->get('bookingDate')->getData();
        if ($form->isSubmitted() && $day !== null && $this->monthLockService->isDateLocked($user, $day)) {
            $form->get('bookingDate')->addError(new FormError($this->translator->trans('holiday.error.month_locked', [], 'flashmessages')));
        }

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var ManualBookingKind $kind */
            $kind = $form->get('kind')->getData();
            $amount = (float) $form->get('amount')->getData();
            /** @var \DateTimeImmutable $date */
            $date = $form->get('bookingDate')->getData();
            $comment = (string) $form->get('comment')->getData();

            $booking = new ManualBooking();
            $booking->setUser($user);
            $booking->setKind($kind);
            $booking->setBookingDate($date);
            $booking->setComment($comment);
            $booking->setCreatedBy($this->getUser());

            if ($kind === ManualBookingKind::TIME) {
                $booking->setAmountSeconds((int) round($amount * 3600));
            } else {
                $booking->setAmountDays($amount);
            }

            $this->bookingRepository->save($booking);
            $this->flashSuccess('action.update.success');

            return $this->redirectToRoute('holiday_working_times', [
                'year' => (int) $date->format('Y'),
                'user' => $user->getId(),
            ]);
        }

        $page = new PageSetup('holiday.booking.create');
        $page->setActionName('holiday_booking');
        $page->setHelp('https://github.com/shrippen/kimai-holiday-bundle/blob/main/README.md#manual-bookings');

        return $this->render('@Holiday/contract/booking.html.twig', [
            'page_setup' => $page,
            'back' => $this->generateUrl('user_contract', array_filter(['user' => $user === $this->getUser() ? null : $user->getId()])),
            'form' => $form->createView(),
            'target_user' => $user,
        ]);
    }
}
