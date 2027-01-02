<?php

declare(strict_types=1);

use ChurchCRM\Exceptions\ExpenseValidationException;
use ChurchCRM\Service\ExpenseReceiptService;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
$jpeg = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xD9";
$pdf = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF\n";
$webp = "RIFF\x1a\x00\x00\x00WEBPVP8L\x0d\x00\x00\x00\x2f\x00\x00\x00\x10\x07\x10\x11\x11\x88\x88\xfe\x07\x00";

// The type comes from the bytes.
Assert::same('image/png', ExpenseReceiptService::detectType($png));
Assert::same('image/jpeg', ExpenseReceiptService::detectType($jpeg));
Assert::same('image/webp', ExpenseReceiptService::detectType($webp));
Assert::same('application/pdf', ExpenseReceiptService::detectType($pdf));
foreach (['just text', '<svg xmlns="http://www.w3.org/2000/svg"/>', '<?php echo 1;', '<html><body></body></html>', "GIF89a\x01\x00\x01\x00", ''] as $bytes) {
    Assert::null(ExpenseReceiptService::detectType($bytes));
}

$upload = static fn (string $bytes, string $name, int $error = UPLOAD_ERR_OK): UploadedFile => new UploadedFile(
    (new StreamFactory())->createStream($bytes), $name, 'image/png', strlen($bytes), $error
);
$refusal = static function (mixed $uploads, int $existing = 0): string {
    $e = Assert::exception(static fn () => ExpenseReceiptService::read($uploads, $existing), ExpenseValidationException::class);

    return $e->errors['receipts'];
};

Assert::same(
    [['name' => 'photo.png', 'type' => 'image/png', 'content' => $png]],
    ExpenseReceiptService::read([$upload($png, '../../photo.png'), $upload('', '', UPLOAD_ERR_NO_FILE)])
);
Assert::same([], ExpenseReceiptService::read(null));

// The claimed name and type do not count.
Assert::contains('not a JPEG, PNG, WebP or PDF', $refusal($upload('not a picture', 'photo.png')));
// One bad file refuses them all.
Assert::contains('bad.pdf', $refusal([$upload($png, 'ok.png'), $upload('text', 'bad.pdf')]));

$limit = ExpenseReceiptService::maxSizeLabel();
Assert::true(ExpenseReceiptService::maxBytes() <= ExpenseReceiptService::MAX_BYTES);
Assert::contains($limit, $refusal($upload($pdf . str_repeat(' ', ExpenseReceiptService::maxBytes()), 'big.pdf')));
Assert::contains($limit, $refusal($upload('', 'big.pdf', UPLOAD_ERR_INI_SIZE)));

Assert::contains('up to 5', $refusal(array_fill(0, 6, $upload($png, 'a.png'))));
Assert::contains('up to 5', $refusal($upload($png, 'a.png'), ExpenseReceiptService::MAX_FILES));
