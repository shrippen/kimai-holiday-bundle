<?php

namespace KimaiPlugin\HolidayBundle\Service;

use App\Entity\User;
use App\Pdf\HtmlToPdfConverter;
use App\Pdf\PdfContext;
use App\Pdf\PdfRendererTrait;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

/**
 * The month report of the working times as a PDF, built like Kimai's own PDF exports.
 */
class WorkingTimePdfExporter
{
    use PdfRendererTrait;

    public function __construct(
        private readonly Environment $twig,
        private readonly HtmlToPdfConverter $converter,
    ) {
    }

    /**
     * @param array<string, mixed> $yearData from WorkingTimeCalculator::calculateYear
     */
    public function renderPdf(User $user, array $yearData, int $month): Response
    {
        $context = new PdfContext();
        $context->setOption('filename', sprintf('working-times-%d-%02d', $yearData['year'], $month));
        $content = $this->converter->convertToPdf($this->renderHtml($user, $yearData, $month), $context->getOptions());

        // shown in the browser's viewer, not saved right away
        $this->setDispositionInline(true);

        return $this->createPdfResponse($content, $context);
    }

    /**
     * The page the PDF is made of, in the language of the request.
     *
     * @param array<string, mixed> $yearData from WorkingTimeCalculator::calculateYear
     */
    public function renderHtml(User $user, array $yearData, int $month): string
    {
        $monthData = $yearData['months'][$month] ?? null;
        if ($monthData === null) {
            throw new \InvalidArgumentException('Invalid month');
        }

        return $this->twig->render('@Holiday/contract/month_pdf.html.twig', [
            'user' => $user,
            'year' => $yearData['year'],
            'month' => $monthData,
        ]);
    }
}
