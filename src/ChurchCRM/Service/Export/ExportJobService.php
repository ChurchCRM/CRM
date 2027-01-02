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
use Propel\Runtime\Propel;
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
    private const MAX_ATTEMPTS = 2;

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
        // Exports start from plain links, and SameSite=Lax sends the session with a link from another site.
        if ($request->getHeaderLine('Sec-Fetch-Site') === 'cross-site') {
            $response->getBody()->write(gettext('Access Denied'));

            return $response->withStatus(403)->withHeader('Content-Type', 'text/plain; charset=UTF-8');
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

    /**
     * The database frees the job's lock when the connection ends, also after a fatal error in a
     * web server process that lives on. recover() reads the lock to tell a running job from a dead one.
     */
    public function run(int $id): void
    {
        if (!$this->lock('GET_LOCK(?, 0) = 1', $id)) {
            return;
        }
        try {
            $this->build($id);
        } finally {
            $this->lock('RELEASE_LOCK(?) = 1', $id);
        }
    }

    private function build(int $id): void
    {
        $job = $this->claim($id);
        if ($job === null) {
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
            $this->fail($job, self::ERROR_FAILED);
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
        foreach (ExportJobQuery::create()->filterByStatus(self::RUNNING)->find() as $job) {
            if ($this->lock('IS_USED_LOCK(?) IS NOT NULL', (int) $job->getId())) {
                continue;
            }
            if ((int) $job->getAttempts() >= self::MAX_ATTEMPTS) {
                $this->fail($job, self::ERROR_STOPPED);
                continue;
            }
            $this->updateRunning($job, ['Status' => self::PENDING]);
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

    private function claim(int $id): ?ExportJob
    {
        $job = ExportJobQuery::create()->findPk($id);
        if (!$job instanceof ExportJob) {
            return null;
        }
        $attempts = (int) $job->getAttempts();
        $claimed = ExportJobQuery::create()
            ->filterById($id)
            ->filterByStatus(self::PENDING)
            ->filterByAttempts($attempts)
            ->update([
                'Status' => self::RUNNING,
                'Attempts' => $attempts + 1,
                'Started' => DateTimeUtils::getNowDateTime(),
            ]);
        if ($claimed !== 1) {
            return null;
        }
        ExportJobTableMap::removeInstanceFromPool($id);

        return ExportJobQuery::create()->findPk($id);
    }

    /**
     * Writes only while this attempt still holds the job, so a deleted or retried job is left alone.
     *
     * @param array<string, mixed> $values
     */
    private function updateRunning(ExportJob $job, array $values): bool
    {
        $updated = ExportJobQuery::create()
            ->filterById((int) $job->getId())
            ->filterByStatus(self::RUNNING)
            ->filterByAttempts((int) $job->getAttempts())
            ->update($values);
        ExportJobTableMap::removeInstanceFromPool((int) $job->getId());

        return $updated === 1;
    }

    private function finish(ExportJob $job, ExportArtifact $artifact): void
    {
        $name = $this->storage->write($artifact->bytes);
        $saved = false;
        try {
            $saved = $this->updateRunning($job, [
                'StorageName' => $name,
                'Filename' => mb_strcut(str_replace(["\r", "\n", "\0"], '', $artifact->filename), 0, 255),
                'ContentType' => mb_substr($artifact->contentType, 0, 127),
                'Status' => self::READY,
                'Error' => null,
                'Finished' => DateTimeUtils::getNowDateTime(),
                'Notified' => 0,
            ]);
        } finally {
            if (!$saved) {
                $this->storage->delete($name);
            }
        }
    }

    private function fail(ExportJob $job, string $message): void
    {
        try {
            $this->updateRunning($job, [
                'Status' => self::FAILED,
                'Error' => mb_substr($message, 0, 500),
                'Finished' => DateTimeUtils::getNowDateTime(),
                'Notified' => 0,
            ]);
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

    /** Evaluates one named-lock expression. The name is unique per database and job, within 64 characters. */
    private function lock(string $expression, int $id): bool
    {
        $connection = Propel::getWriteConnection(ExportJobTableMap::DATABASE_NAME);
        $database = (string) $connection->query('SELECT DATABASE()')->fetchColumn();
        $statement = $connection->prepare('SELECT ' . $expression);
        $statement->execute(['churchcrm-export-' . substr(sha1($database), 0, 32) . '-' . $id]);

        return (int) $statement->fetchColumn() === 1;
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
