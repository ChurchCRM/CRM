<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceipt;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceiptQuery;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceiptYearQuery;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Service\CanadianDonationReceiptService;
use ChurchCRM\Service\CanadianReceiptArchiveService;
use ChurchCRM\Service\FinanceReportOptions;
use ChurchCRM\Service\FlashService;
use ChurchCRM\Service\GivingStatementService;
use ChurchCRM\Service\SystemService;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\PdfResponse;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Propel\Runtime\ActiveQuery\Criteria;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Stream;
use Slim\Routing\RouteCollectorProxy;
use Slim\Views\PhpRenderer;

// The Canadian official receipt register. Every route sits behind the Finance
// role (the module's middleware), so only Finance users see receipts or download
// the retained originals.
$app->group('/receipts', function (RouteCollectorProxy $group): void {
    $base = SystemURLs::getRootPath() . '/finance/receipts';
    $breadcrumbs = static fn (array $tail = []): array => PageHeader::breadcrumbs(array_merge([
        [gettext('Year-End Giving'), '/finance/reports/year-end'],
        $tail === [] ? [gettext('Receipt Register')] : [gettext('Receipt Register'), '/finance/receipts'],
    ], $tail));
    $back = static fn (Response $response, string $path = ''): Response => SlimUtils::renderRedirect($response, $base . $path);
    $failed = static function (Response $response, Throwable $error, string $path = '') use ($back): Response {
        FlashService::set($error->getMessage(), 'danger');

        return $back($response, $path);
    };
    $key = static fn (array $body): string => is_string($body['idempotencyKey'] ?? null) ? $body['idempotencyKey'] : '';
    $tooLarge = static fn (): string => sprintf(gettext('This export is larger than the server upload limit of %s. Raise the limit, or export and restore one gift year at a time.'), SystemService::getMaxUploadFileSize());

    $group->get('', function (Request $request, Response $response) use ($breadcrumbs): Response {
        $query = $request->getQueryParams();
        $year = InputUtils::filterInt($query['year'] ?? '');
        $state = in_array($query['state'] ?? '', [CanadianDonationReceipt::STATE_PREPARED, CanadianDonationReceipt::STATE_ISSUED, CanadianDonationReceipt::STATE_CANCELLED], true) ? $query['state'] : '';
        $receipts = CanadianDonationReceiptQuery::create()
            ->_if($year > 0)->filterByYear($year)->_endif()
            ->_if($state !== '')->filterByState($state)->_endif()
            ->orderByYear('desc')->orderBySerial()
            ->find();
        $receipts = iterator_to_array($receipts);
        $serials = [];
        foreach (CanadianDonationReceiptQuery::create()->select(['Id', 'Serial'])->find() as $row) {
            $serials[(int) $row['Id']] = $row['Serial'];
        }
        $replacedBy = [];
        foreach (CanadianDonationReceiptQuery::create()->filterByReplacesId(null, Criteria::ISNOTNULL)->filterByIssuedAt(null, Criteria::ISNOTNULL)->select(['Serial', 'ReplacesId'])->find() as $row) {
            $replacedBy[(int) $row['ReplacesId']] = $row['Serial'];
        }

        return (new PhpRenderer(__DIR__ . '/../views/'))->render($response, 'receipts/register.php', [
            'sRootPath' => SystemURLs::getRootPath(),
            'sPageTitle' => gettext('Receipt Register'),
            'sPageSubtitle' => gettext('Every Canadian official receipt number: issued, cancelled and imported, with the retained originals.'),
            'aBreadcrumbs' => $breadcrumbs(),
            'sPageHeaderButtons' => PageHeader::buttons([
                ['label' => gettext('Import a Receipt'), 'url' => '/finance/receipts/import', 'icon' => 'fa-file-import', 'adminOnly' => false],
                ['label' => gettext('Giving Statements'), 'url' => '/finance/reports/giving-statements?template=canadian', 'icon' => 'fa-file-invoice-dollar', 'adminOnly' => false],
            ]),
            'receipts' => $receipts,
            'flags' => CanadianDonationReceiptService::reviewFlags($receipts),
            'serials' => $serials,
            'replacedBy' => $replacedBy,
            'year' => $year,
            'state' => $state,
            'years' => CanadianDonationReceiptYearQuery::create()->orderByYear('desc')->find(),
            'archiveProblem' => CanadianReceiptArchiveService::problem(),
            'canadianEnabled' => GivingStatementService::isCanadianChurch(),
            'flash' => FlashService::take(),
        ]);
    });

    $group->post('/reconcile', function (Request $request, Response $response) use ($back, $failed): Response {
        $body = (array) $request->getParsedBody();
        try {
            if (($body['acknowledge'] ?? '') !== '1') {
                throw new InvalidArgumentException(gettext('Confirm that every receipt made outside the register for this year has been imported, or that there are none.'));
            }
            $year = InputUtils::filterInt($body['year'] ?? '');
            CanadianDonationReceiptService::reconcileYear($year, (string) ($body['note'] ?? ''));
            FlashService::set(sprintf(gettext('%d is reconciled. Annual receipts can now be issued for it.'), $year));
        } catch (InvalidArgumentException | UnexpectedValueException $error) {
            return $failed($response, $error);
        }

        return $back($response);
    })->add(new CSRFMiddleware('canadian_receipts'));

    $group->get('/export', function (Request $request, Response $response) use ($failed): Response {
        $year = InputUtils::filterInt($request->getQueryParams()['year'] ?? '');
        try {
            $path = CanadianDonationReceiptService::export($year > 0 ? $year : null);
        } catch (RuntimeException $error) {
            return $failed($response, $error);
        }
        $stream = fopen($path, 'rb');
        @unlink($path);

        return $response->withBody(new Stream($stream))
            ->withHeader('Content-Type', 'application/zip')
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Disposition', 'attachment; filename="CanadianReceiptRegister-' . ($year > 0 ? $year . '-' : '') . DateTimeUtils::getTodayDate() . '.zip"');
    });

    $group->post('/restore', function (Request $request, Response $response) use ($back, $failed, $tooLarge): Response {
        $file = $request->getUploadedFiles()['archive'] ?? null;
        try {
            if ($file instanceof UploadedFileInterface && in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                throw new InvalidArgumentException($tooLarge());
            }
            if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
                throw new InvalidArgumentException(gettext('Upload a receipt register export (.zip).'));
            }
            $path = tempnam(sys_get_temp_dir(), 'crm-restore-');
            $file->moveTo($path);
            try {
                $counts = CanadianDonationReceiptService::restore($path);
            } finally {
                @unlink($path);
            }
            FlashService::set(sprintf(gettext('Restored %1$d originals; %2$d were already intact, %3$d did not match the register and %4$d were not in the file.'), $counts['restored'], $counts['intact'], $counts['rejected'], $counts['absent']), $counts['rejected'] + $counts['absent'] > 0 ? 'warning' : 'success');
        } catch (InvalidArgumentException | RuntimeException $error) {
            return $failed($response, $error);
        }

        return $back($response);
    })->add(new CSRFMiddleware('canadian_receipts'))->add(function (Request $request, RequestHandlerInterface $handler) use ($back, $tooLarge): Response {
        if (SlimUtils::isBodyDiscardedForSize($request)) {
            FlashService::set($tooLarge(), 'danger');

            return $back(new \Slim\Psr7\Response());
        }

        return $handler->handle($request);
    });

    $renderImport = function (Response $response, array $input, string $error = '', int $status = 200) use ($breadcrumbs): Response {
        $familyId = InputUtils::filterInt($input['familyId'] ?? '');
        $year = InputUtils::filterInt($input['year'] ?? '');
        $payments = $familyId > 0 && $year >= 1991
            ? iterator_to_array(PledgeQuery::create()->filterForTaxReport($year . '-01-01', $year . '-12-31', [], [$familyId])->find())
            : [];

        return (new PhpRenderer(__DIR__ . '/../views/'))->render($response->withStatus($status), 'receipts/import.php', [
            'sRootPath' => SystemURLs::getRootPath(),
            'sPageTitle' => gettext('Import a Receipt'),
            'sPageSubtitle' => gettext('Record a receipt made before the register, so its number is never reused and its gifts are never receipted again.') . ' ' . gettext('Importing a receipt creates its register entry; uploading a register export only repairs the PDFs of entries that already exist, and moving the entries themselves needs a database restore.'),
            'aBreadcrumbs' => $breadcrumbs([[gettext('Import a Receipt')]]),
            'families' => FinanceReportOptions::families(),
            'familyId' => $familyId,
            'year' => $year,
            'payments' => $payments,
            'input' => $input,
            'flash' => $error === '' ? FlashService::take() : ['message' => $error, 'class' => 'danger'],
            'idempotencyKey' => is_string($input['idempotencyKey'] ?? null) ? $input['idempotencyKey'] : bin2hex(random_bytes(16)),
        ]);
    };

    $group->get('/import', function (Request $request, Response $response) use ($renderImport): Response {
        $query = $request->getQueryParams();

        return $renderImport($response, ['familyId' => $query['familyId'] ?? '', 'year' => $query['year'] ?? '']);
    });

    $group->post('/import', function (Request $request, Response $response) use ($renderImport, $back, $key): Response {
        $body = (array) $request->getParsedBody();
        $file = $request->getUploadedFiles()['original'] ?? null;
        $attached = $file instanceof UploadedFileInterface && $file->getError() !== UPLOAD_ERR_NO_FILE;
        try {
            $pdf = null;
            if ($attached) {
                if ($file->getError() !== UPLOAD_ERR_OK || $file->getSize() > 20 * 1024 * 1024) {
                    throw new InvalidArgumentException(gettext('The attached original must be a PDF file no larger than 20 MB.'));
                }
                $pdf = (string) $file->getStream();
            }
            $payments = array_map(intval(...), array_filter((array) ($body['payments'] ?? []), is_scalar(...)));
            $receipt = CanadianDonationReceiptService::import($body, $payments, $pdf, $key($body));
            FlashService::set(sprintf(gettext('Receipt No. %s is in the register.'), $receipt->getSerial()));

            return $back($response, '/' . $receipt->getId());
        } catch (InvalidArgumentException | RuntimeException $error) {
            return $renderImport($response, $body, $error->getMessage() . ($attached ? ' ' . gettext('Choose the PDF again.') : ''), 400);
        }
    })->add(new CSRFMiddleware('canadian_receipts'));

    $group->get('/{id:[0-9]+}', function (Request $request, Response $response, array $args) use ($breadcrumbs): Response {
        $receipt = CanadianDonationReceiptQuery::create()->findPk((int) $args['id']);
        if ($receipt === null) {
            return SlimUtils::renderErrorJSON($response, gettext('Receipt not found.'), [], 404);
        }

        return (new PhpRenderer(__DIR__ . '/../views/'))->render($response, 'receipts/detail.php', [
            'sRootPath' => SystemURLs::getRootPath(),
            'sPageTitle' => sprintf(gettext('Receipt No. %s'), $receipt->getSerial()),
            'sPageSubtitle' => $receipt->getDonorName(),
            'aBreadcrumbs' => $breadcrumbs([[$receipt->getSerial()]]),
            'receipt' => $receipt,
            'snapshot' => $receipt->getSnapshotData(),
            'chain' => CanadianDonationReceiptService::chain($receipt),
            'replacement' => CanadianDonationReceiptService::replacement($receipt),
            'events' => CanadianDonationReceiptService::events($receipt),
            'unmatched' => CanadianDonationReceiptService::needsMatching($receipt) ? CanadianDonationReceiptService::unreceiptedPayments($receipt) : null,
            'flags' => CanadianDonationReceiptService::reviewFlags([$receipt])[$receipt->getId()] ?? [],
            'family' => $receipt->getFamId() !== null ? FamilyQuery::create()->findPk($receipt->getFamId()) : null,
            'originalIntact' => $receipt->hasRetainedOriginal() && CanadianReceiptArchiveService::isConfigured()
                && CanadianReceiptArchiveService::isIntact((string) $receipt->getPdfRef(), (string) $receipt->getPdfSha256()),
            'copyAvailable' => CanadianDonationReceiptService::copyAvailable($receipt),
            'flash' => FlashService::take(),
            'idempotencyKey' => bin2hex(random_bytes(16)),
        ]);
    });

    $group->get('/{id:[0-9]+}/original', function (Request $request, Response $response, array $args): Response {
        try {
            $original = CanadianDonationReceiptService::original((int) $args['id']);
        } catch (InvalidArgumentException $error) {
            return SlimUtils::renderErrorJSON($response, $error->getMessage(), [], 404);
        } catch (RuntimeException $error) {
            return SlimUtils::renderErrorJSON($response, $error->getMessage(), [], 409);
        }

        return PdfResponse::create($response, $original['bytes'], $original['filename']);
    });

    $group->get('/{id:[0-9]+}/copy', function (Request $request, Response $response, array $args): Response {
        try {
            $copy = CanadianDonationReceiptService::copy((int) $args['id']);
        } catch (InvalidArgumentException $error) {
            return SlimUtils::renderErrorJSON($response, $error->getMessage(), [], 404);
        } catch (RuntimeException $error) {
            return SlimUtils::renderErrorJSON($response, $error->getMessage(), [], 409);
        }

        return PdfResponse::create($response, $copy['bytes'], $copy['filename']);
    });

    $group->post('/{id:[0-9]+}/cancel', function (Request $request, Response $response, array $args) use ($back, $failed, $key): Response {
        $body = (array) $request->getParsedBody();
        try {
            $receipt = CanadianDonationReceiptService::cancel((int) $args['id'], (string) ($body['reason'] ?? ''), $key($body));
            FlashService::set(sprintf(gettext('Receipt No. %s is cancelled. Its number is never reused.'), $receipt->getSerial()));
        } catch (InvalidArgumentException | UnexpectedValueException $error) {
            return $failed($response, $error, '/' . (int) $args['id']);
        }

        return $back($response, '/' . (int) $args['id']);
    })->add(new CSRFMiddleware('canadian_receipts'));

    $group->post('/{id:[0-9]+}/finish', function (Request $request, Response $response, array $args) use ($back, $failed): Response {
        try {
            $result = CanadianDonationReceiptService::finish((int) $args['id']);
            FlashService::set($result['message'], $result['ok'] ? 'success' : 'danger');
        } catch (InvalidArgumentException $error) {
            return $failed($response, $error, '/' . (int) $args['id']);
        }

        return $back($response, '/' . (int) $args['id']);
    })->add(new CSRFMiddleware('canadian_receipts'));

    $group->post('/{id:[0-9]+}/match', function (Request $request, Response $response, array $args) use ($back, $failed): Response {
        $body = (array) $request->getParsedBody();
        try {
            $payments = array_map(intval(...), array_filter((array) ($body['payments'] ?? []), is_scalar(...)));
            CanadianDonationReceiptService::matchGifts((int) $args['id'], $payments, ($body['noneMatch'] ?? '') === '1');
            FlashService::set(gettext('The gifts on this receipt are matched. Receipts can be issued for this family and year again.'));
        } catch (InvalidArgumentException | UnexpectedValueException $error) {
            return $failed($response, $error, '/' . (int) $args['id']);
        }

        return $back($response, '/' . (int) $args['id']);
    })->add(new CSRFMiddleware('canadian_receipts'));

    $renderReplace = function (Response $response, CanadianDonationReceipt $receipt, array $input, string $error = '', int $status = 200) use ($breadcrumbs): Response {
        $review = [];
        $familyId = (int) $receipt->getFamId();
        if ($familyId > 0 && $receipt->getState() === CanadianDonationReceipt::STATE_ISSUED) {
            try {
                $review = GivingStatementService::canadianReview(['year' => (int) $receipt->getYear(), 'familyIds' => [$familyId]], $receipt->getId())[0];
            } catch (InvalidArgumentException $failure) {
                $error = $error !== '' ? $error : $failure->getMessage();
            }
        }

        return (new PhpRenderer(__DIR__ . '/../views/'))->render($response->withStatus($status), 'receipts/replace.php', [
            'sRootPath' => SystemURLs::getRootPath(),
            'sPageTitle' => sprintf(gettext('Replace Receipt No. %s'), $receipt->getSerial()),
            'sPageSubtitle' => gettext('The replacement gets a new number and today\'s date, and names the receipt it replaces. This receipt is cancelled and kept.'),
            'aBreadcrumbs' => PageHeader::breadcrumbs([
                [gettext('Year-End Giving'), '/finance/reports/year-end'],
                [gettext('Receipt Register'), '/finance/receipts'],
                [$receipt->getSerial(), '/finance/receipts/' . $receipt->getId()],
                [gettext('Replace')],
            ]),
            'receipt' => $receipt,
            'review' => $review,
            'input' => $input,
            'error' => $error,
            'problems' => CanadianDonationReceiptService::issuanceProblems((int) $receipt->getYear()),
            'idempotencyKey' => is_string($input['idempotencyKey'] ?? null) ? $input['idempotencyKey'] : bin2hex(random_bytes(16)),
        ]);
    };

    $group->get('/{id:[0-9]+}/replace', function (Request $request, Response $response, array $args) use ($renderReplace): Response {
        $receipt = CanadianDonationReceiptQuery::create()->findPk((int) $args['id']);
        if ($receipt === null) {
            return SlimUtils::renderErrorJSON($response, gettext('Receipt not found.'), [], 404);
        }

        return $renderReplace($response, $receipt, []);
    });

    $group->post('/{id:[0-9]+}/replace', function (Request $request, Response $response, array $args) use ($renderReplace, $back, $key): Response {
        $body = (array) $request->getParsedBody();
        $receipt = CanadianDonationReceiptQuery::create()->findPk((int) $args['id']);
        if ($receipt === null) {
            return SlimUtils::renderErrorJSON($response, gettext('Receipt not found.'), [], 404);
        }
        try {
            $result = CanadianDonationReceiptService::replace($receipt->getId(), $body, $key($body));
        } catch (InvalidArgumentException $error) {
            return $renderReplace($response, $receipt, $body, $error->getMessage(), 400);
        }
        FlashService::set($result['message'], $result['ok'] ? 'success' : 'danger');

        return $back($response, '/' . ($result['receiptId'] ?? $receipt->getId()));
    })->add(new CSRFMiddleware('canadian_receipts'));
});
