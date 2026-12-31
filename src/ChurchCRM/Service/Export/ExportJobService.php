<?php

namespace ChurchCRM\Service\Export;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Bootstrapper;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\ExportJob;
use ChurchCRM\model\ChurchCRM\ExportJobQuery;
use ChurchCRM\model\ChurchCRM\Map\ExportJobTableMap;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\AfterResponse;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\LoggerUtils;
use Propel\Runtime\ActiveQuery\Criteria;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * One background export. The request saves the inputs and returns at once. The file is built
 * after the response, or by the timer when that worker never finishes. A claim is one conditional
 * update, so the request and the timer cannot both build the same file.
 */
final class ExportJobService
{
    public const PENDING = 'pending';
    public const RUNNING = 'running';
    public const READY = 'ready';
    public const FAILED = 'failed';

    public const ERROR_FAILED = 'The export could not be created. Try again.';
    public const ERROR_STOPPED = 'The export stopped before it finished.';
    public const PREPARING = 'Preparing your export. You can keep working.';

    private const PAYLOAD_LIMIT = 1000000;
    private const LEASE_HOURS = 2;

    public function __construct(
        private readonly ExportCatalog $catalog = new ExportCatalog(),
        private readonly ExportStorage $storage = new ExportStorage(),
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function accept(Request $request, Response $response, User $user, string $kind, string $title, array $payload): Response
    {
        if (strtoupper($request->getMethod()) === 'HEAD') {
            return $response->withStatus(200);
        }
        if (!$this->catalog->supports($kind) || !$this->catalog->allows($kind, $user, $payload)) {
            $response->getBody()->write(gettext('Access Denied'));

            return $response->withStatus(403)->withHeader('Content-Type', 'text/plain; charset=UTF-8');
        }

        $job = $this->enqueue($user, $kind, $title, $payload);
        $id = (int) $job->getId();
        AfterResponse::defer(function () use ($id): void {
            $this->run($id);
        });

        return $this->preparingResponse($request, $response, $job);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function enqueue(User $user, string $kind, string $title, array $payload): ExportJob
    {
        $this->assertPayload($payload);
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (strlen($json) > self::PAYLOAD_LIMIT) {
            throw new \InvalidArgumentException('Export input is too large.');
        }

        $job = new ExportJob();
        $job->setUserId((int) $user->getId());
        $job->setKind($kind);
        $job->setTitle(mb_substr(trim($title), 0, 255));
        $job->setStatus(self::PENDING);
        $job->setPayload($json);
        $job->setAttempts(0);
        $job->setNotified(0);
        $job->setCreated(DateTimeUtils::getNowDateTime());
        $job->save();

        return $job;
    }

    public function run(int $id): void
    {
        $job = ExportJobQuery::create()->findPk($id);
        if (!$job instanceof ExportJob || $job->getStatus() !== self::PENDING) {
            return;
        }
        if (!$this->claim($job)) {
            return;
        }
        $job = ExportJobQuery::create()->findPk($id);
        if (!$job instanceof ExportJob) {
            return;
        }

        @set_time_limit(0);
        try {
            $user = UserQuery::create()->findPk($job->getUserId());
            if (!$user instanceof User) {
                $this->fail($job, self::ERROR_FAILED);

                return;
            }
            $payload = $this->payloadOf($job);
            AuthenticationManager::runAs($user, function () use ($job, $user, $payload): void {
                try {
                    Bootstrapper::getCurrentLocale()->activate();
                    setlocale(LC_NUMERIC, 'C');
                } catch (\Throwable) {
                    // Keep the locale this process already has.
                }
                if (!$this->catalog->allows((string) $job->getKind(), $user, $payload)) {
                    $this->fail($job, self::ERROR_FAILED);

                    return;
                }
                $artifact = $this->catalog->produce((string) $job->getKind(), $payload);
                $this->finish($job, $artifact);
            });
        } catch (\Throwable $e) {
            LoggerUtils::getAppLogger()->error('Export job failed', [
                'exportJobId' => $id,
                'kind' => $job->getKind(),
                'exception' => $e::class,
            ]);
            $fresh = ExportJobQuery::create()->findPk($id);
            if ($fresh instanceof ExportJob && $fresh->getStatus() === self::RUNNING) {
                $this->fail($fresh, self::ERROR_FAILED);
            }
        }
    }

    /**
     * Picks up a job that never started, and a job whose worker died. One automatic retry, then failed.
     * Pending work is deferred so a page-load timer does not build the file inside its response.
     */
    public function recover(): void
    {
        if (ExportJobQuery::create()->count() === 0) {
            $this->storage->deleteUnreferenced([]);

            return;
        }

        $this->purgeExpired();
        $now = DateTimeUtils::getNowDateTime();
        foreach (ExportJobQuery::create()->filterByStatus(self::RUNNING)->find() as $job) {
            $alive = $this->processAlive($job->getPid() === null ? null : (int) $job->getPid());
            $lease = (string) ($job->getClaimedUntil('Y-m-d H:i:s') ?? '');
            $leaseExpired = $lease === '' || $lease <= $now;
            if ($alive === true) {
                if ($leaseExpired) {
                    $this->extendLease($job);
                }
                continue;
            }
            if ($alive === null && !$leaseExpired) {
                continue;
            }
            if ((int) $job->getAttempts() >= 2) {
                $this->fail($job, self::ERROR_STOPPED);
                continue;
            }
            $job->setStatus(self::PENDING);
            $job->setClaimedUntil(null);
            $job->setPid(null);
            $job->save();
        }

        foreach (ExportJobQuery::create()->filterByStatus(self::PENDING)->orderById()->find() as $pendingJob) {
            $id = (int) $pendingJob->getId();
            AfterResponse::defer(function () use ($id): void {
                $this->run($id);
            });
        }
    }

    public function retry(ExportJob $job): void
    {
        $this->storage->delete($job->getStorageName());
        $job->setStatus(self::PENDING);
        $job->setAttempts(0);
        $job->setError(null);
        $job->setStorageName(null);
        $job->setFilename('');
        $job->setContentType('');
        $job->setStarted(null);
        $job->setFinished(null);
        $job->setClaimedUntil(null);
        $job->setPid(null);
        $job->setNotified(0);
        $job->save();
        $id = (int) $job->getId();
        AfterResponse::defer(function () use ($id): void {
            $this->run($id);
        });
    }

    public function delete(ExportJob $job): void
    {
        $this->storage->delete($job->getStorageName());
        $job->delete();
    }

    public function owned(int $id, User $user): ?ExportJob
    {
        $job = ExportJobQuery::create()->findPk($id);
        if (!$job instanceof ExportJob || (int) $job->getUserId() !== (int) $user->getId()) {
            return null;
        }

        return $job;
    }

    public function permitted(ExportJob $job, User $user): bool
    {
        return $this->catalog->allows((string) $job->getKind(), $user, $this->payloadOf($job));
    }

    public function read(ExportJob $job): string
    {
        $name = (string) $job->getStorageName();
        if ($job->getStatus() !== self::READY || $name === '') {
            throw new \RuntimeException('Export file is missing.');
        }

        return $this->storage->read($name);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listFor(User $user): array
    {
        $rows = [];
        $jobs = ExportJobQuery::create()
            ->filterByUserId((int) $user->getId())
            ->orderByCreated(Criteria::DESC)
            ->find();
        foreach ($jobs as $job) {
            $rows[] = $this->present($job, $user);
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    public function present(ExportJob $job, User $user): array
    {
        $row = $this->describe($job);
        $row['allowed'] = $this->permitted($job, $user);
        if ($row['status'] === self::READY && $row['allowed'] === true) {
            $row['download'] = '/api/exports/' . $job->getId() . '/file';
        }

        return $row;
    }

    /**
     * @return array{inProgress: bool, notices: list<array<string, mixed>>}
     */
    public function notices(User $user): array
    {
        $inProgress = false;
        $notices = [];
        $jobs = ExportJobQuery::create()->filterByUserId((int) $user->getId())->orderById()->find();
        foreach ($jobs as $job) {
            $status = (string) $job->getStatus();
            if ($status === self::PENDING || $status === self::RUNNING) {
                $inProgress = true;
            }
            if ((int) $job->getNotified() === 1 || ($status !== self::READY && $status !== self::FAILED)) {
                continue;
            }
            $notice = [
                'id' => (int) $job->getId(),
                'status' => $status,
                'title' => (string) $job->getTitle(),
            ];
            if ($status === self::READY) {
                $notice['download'] = '/api/exports/' . $job->getId() . '/file';
            } else {
                $notice['message'] = $this->translatedError($job->getError() ?: self::ERROR_FAILED);
            }
            $notices[] = $notice;
        }

        return ['inProgress' => $inProgress, 'notices' => $notices];
    }

    public function markSeen(ExportJob $job): void
    {
        $job->setNotified(1);
        $job->save();
    }

    public function contentDisposition(ExportJob $job): string
    {
        $filename = (string) $job->getFilename();
        if (str_starts_with((string) $job->getContentType(), 'application/pdf')) {
            $stem = str_ends_with(strtolower($filename), '.pdf') ? substr($filename, 0, -4) : $filename;
            $ascii = trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $stem), '-');
            $mode = SystemConfig::getIntValue('iPDFOutputType') === 1 ? 'attachment' : 'inline';

            return sprintf(
                '%s; filename="%s.pdf"; filename*=UTF-8\'\'%s',
                $mode,
                $ascii !== '' ? $ascii : 'Report',
                rawurlencode($filename)
            );
        }
        $ascii = str_replace(['"', '\\', "\r", "\n"], '', $filename);

        return 'attachment; filename="' . $ascii . '"';
    }

    private function preparingResponse(Request $request, Response $response, ExportJob $job): Response
    {
        $message = gettext(self::PREPARING);
        $path = $request->getUri()->getPath();
        $wantsJson = str_contains($request->getHeaderLine('Accept'), 'application/json') || str_contains($path, '/api/');
        if ($wantsJson) {
            return SlimUtils::renderJSON($response, [
                'exportId' => (int) $job->getId(),
                'status' => 'preparing',
                'message' => $message,
            ]);
        }

        return $response
            ->withHeader('Location', SystemURLs::getRootPath() . '/account/exports?started=1&export=' . $job->getId())
            ->withStatus(302);
    }

    private function claim(ExportJob $job): bool
    {
        $now = DateTimeUtils::getNowDateTime();
        $attempts = (int) $job->getAttempts();
        $claimed = ExportJobQuery::create()
            ->filterById((int) $job->getId())
            ->filterByStatus(self::PENDING)
            ->filterByAttempts($attempts)
            ->update([
                'Status' => self::RUNNING,
                'Attempts' => $attempts + 1,
                'Started' => $now,
                'ClaimedUntil' => $this->leaseUntil($now),
                'Pid' => getmypid() ?: null,
            ]);
        if ($claimed !== 1) {
            return false;
        }
        ExportJobTableMap::removeInstanceFromPool((int) $job->getId());

        return true;
    }

    private function finish(ExportJob $job, ExportArtifact $artifact): void
    {
        $fresh = ExportJobQuery::create()->findPk($job->getId());
        if (!$fresh instanceof ExportJob || $fresh->getStatus() !== self::RUNNING) {
            return;
        }
        $name = $this->storage->write($artifact->bytes);
        $filename = str_replace(["\r", "\n", "\0"], '', $artifact->filename);
        if (strlen($filename) > 255) {
            $filename = substr($filename, 0, 255);
        }
        $fresh->setStorageName($name);
        $fresh->setFilename($filename);
        $fresh->setContentType(mb_substr($artifact->contentType, 0, 127));
        $fresh->setStatus(self::READY);
        $fresh->setError(null);
        $fresh->setFinished(DateTimeUtils::getNowDateTime());
        $fresh->setClaimedUntil(null);
        $fresh->setPid(null);
        $fresh->setNotified(0);
        $fresh->save();
    }

    private function fail(ExportJob $job, string $message): void
    {
        try {
            $fresh = ExportJobQuery::create()->findPk($job->getId());
            $this->storage->delete($fresh instanceof ExportJob ? $fresh->getStorageName() : $job->getStorageName());
            if (!$fresh instanceof ExportJob) {
                return;
            }
            $fresh->setStorageName(null);
            $fresh->setStatus(self::FAILED);
            $fresh->setError(mb_substr($message, 0, 500));
            $fresh->setFinished(DateTimeUtils::getNowDateTime());
            $fresh->setClaimedUntil(null);
            $fresh->setPid(null);
            $fresh->setNotified(0);
            $fresh->save();
        } catch (\Throwable $e) {
            LoggerUtils::getAppLogger()->error('Export job could not be marked failed', [
                'exportJobId' => $job->getId(),
                'exception' => $e::class,
            ]);
        }
    }

    private function purgeExpired(): void
    {
        $cutoff = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', DateTimeUtils::getNowDateTime());
        if ($cutoff === false) {
            return;
        }
        $when = $cutoff->modify('-24 hours')->format('Y-m-d H:i:s');
        $old = ExportJobQuery::create()
            ->filterByStatus([self::READY, self::FAILED])
            ->filterByFinished($when, Criteria::LESS_THAN)
            ->find();
        foreach ($old as $job) {
            $this->storage->delete($job->getStorageName());
            $job->delete();
        }
        $names = [];
        foreach (ExportJobQuery::create()->filterByStorageName(null, Criteria::ISNOTNULL)->find() as $kept) {
            $name = (string) $kept->getStorageName();
            if ($name !== '') {
                $names[] = $name;
            }
        }
        $this->storage->deleteUnreferenced($names);
    }

    private function extendLease(ExportJob $job): void
    {
        ExportJobQuery::create()
            ->filterById((int) $job->getId())
            ->filterByStatus(self::RUNNING)
            ->filterByPid((int) $job->getPid())
            ->update(['ClaimedUntil' => $this->leaseUntil(DateTimeUtils::getNowDateTime())]);
    }

    private function leaseUntil(string $now): string
    {
        $parsed = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $now);
        if ($parsed === false) {
            return $now;
        }

        return $parsed->modify('+' . self::LEASE_HOURS . ' hours')->format('Y-m-d H:i:s');
    }

    /**
     * true when the pid is alive, false when it is gone, null when this host cannot tell.
     * errno 3 is ESRCH on Linux and macOS. Any other error, including EPERM, is treated as alive
     * so a large PDF is not stolen while its process still exists.
     */
    private function processAlive(?int $pid): ?bool
    {
        if ($pid === null || $pid <= 0 || !function_exists('posix_kill')) {
            return null;
        }
        if (posix_kill($pid, 0)) {
            return true;
        }

        return posix_get_last_error() === 3 ? false : true;
    }

    /**
     * @param array<mixed> $payload
     */
    private function assertPayload(array $payload): void
    {
        $walk = function (mixed $value) use (&$walk): void {
            if (is_array($value)) {
                foreach ($value as $item) {
                    $walk($item);
                }

                return;
            }
            if ($value === null || is_scalar($value)) {
                return;
            }
            throw new \InvalidArgumentException('Export input must be plain values.');
        };
        $walk($payload);
    }

    /**
     * @return array<string, mixed>
     */
    private function payloadOf(ExportJob $job): array
    {
        $decoded = json_decode((string) $job->getPayload(), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * The row stores a fixed English sentence. Translate the two known sentences
     * from a literal so the catalog can see them.
     */
    private function translatedError(?string $error): string
    {
        return match ($error) {
            self::ERROR_FAILED => gettext('The export could not be created. Try again.'),
            self::ERROR_STOPPED => gettext('The export stopped before it finished.'),
            default => $error ?? '',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(ExportJob $job): array
    {
        $created = (string) ($job->getCreated('Y-m-d H:i:s') ?? '');

        return [
            'id' => (int) $job->getId(),
            'title' => (string) $job->getTitle(),
            'status' => (string) $job->getStatus(),
            'created' => $created,
            'filename' => (string) $job->getFilename(),
            'error' => $this->translatedError($job->getError()),
        ];
    }
}
