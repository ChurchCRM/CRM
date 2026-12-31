<?php

namespace ChurchCRM\Utils;

use ChurchCRM\model\ChurchCRM\ExpenseReceipt;
use ChurchCRM\Service\ExpenseReceiptService;
use Psr\Http\Message\ResponseInterface as Response;

/** An uploaded receipt, sent so that nothing in it can run and nothing keeps a copy. */
final class ReceiptResponse
{
    public static function create(Response $response, ExpenseReceipt $receipt, string $content): Response
    {
        $response->getBody()->write($content);
        // Browsers will not run their PDF viewer in a sandboxed response, so a PDF is downloaded.
        $disposition = $receipt->getType() === 'application/pdf' ? 'attachment' : 'inline';
        $filename = 'receipt-' . $receipt->getId() . '.' . ExpenseReceiptService::EXTENSIONS[$receipt->getType()];

        return $response->withHeader('Content-Type', $receipt->getType())
            ->withHeader('Content-Disposition', $disposition . '; filename="' . $filename . '"; filename*=UTF-8\'\'' . rawurlencode($receipt->getName()))
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Security-Policy', 'sandbox');
    }
}
