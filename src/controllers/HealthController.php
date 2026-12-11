<?php

declare(strict_types=1);

namespace ledgehq\craftledge\controllers;

use Craft;
use craft\web\Controller;
use ledgehq\craftledge\Ledge;
use ledgehq\craftledge\services\UpdateInfoService;
use Throwable;
use yii\helpers\Json;
use yii\web\HeaderCollection;
use yii\web\Response;

class HealthController extends Controller
{
    use AuthenticatesWithSecretKey;

    /**
     * Ledge sends this header set to `1` when it wants Craft's update info
     * refreshed sooner than the hourly refresh would, as when another of its
     * sites just reported a critical release. It is read only on requests
     * that passed the secret key check.
     */
    public const REFRESH_HEADER = 'X-Ledge-Refresh-Updates';

    protected array|bool|int $allowAnonymous = ['index'];

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        Craft::$app->getResponse()->setNoCacheHeaders();

        if ($action->id === 'index') {
            $error = $this->validateSecretKey();
            if ($error !== null) {
                return $this->rejectWithSecretKeyError($error);
            }
        }

        return true;
    }

    public function actionIndex(): Response
    {
        $updateInfo = Ledge::getInstance()->updateInfo;

        $healthData = Ledge::getInstance()->health->runChecks();

        $this->response->setStatusCode(
            $healthData['status'] === 'unhealthy' ? 503 : 200
        );

        $requested = self::refreshRequested($this->request->getHeaders());
        $refreshing = $this->shouldRefreshAfterResponse($updateInfo, $requested);

        // Tell Ledge whether the refresh it asked for will run, so it polls
        // again to read the result only when there will be one.
        if ($requested) {
            $healthData['updateRefreshScheduled'] = $refreshing;
        }

        if (!$refreshing) {
            return $this->asJson($healthData);
        }

        // Refresh Craft's update info once the poll has its answer, so a
        // slow API call never delays it. The next poll reports the result.
        self::encodeForClose($this->response, $healthData);
        $this->response->sendAndClose();
        $updateInfo->refresh($requested);

        return $this->response;
    }

    /**
     * A refresh runs after the response only where PHP can actually hand
     * the response over first (php-fpm, FrankenPHP); elsewhere the poll
     * would wait on Craft's API, so Craft's own daily refresh stands. A
     * failing cache never costs the poll its answer.
     */
    private function shouldRefreshAfterResponse(UpdateInfoService $updateInfo, bool $requested): bool
    {
        try {
            // When the version checks found nothing cached they asked
            // Craft's API themselves. An answer is this hour's refresh; a
            // failure starts the backoff, so the refresh below doesn't ask
            // again a moment after the API just failed.
            $fetched = UpdateInfoService::fetchOutcome();

            if ($fetched === true) {
                $updateInfo->markRefreshed();
            } elseif ($fetched === false) {
                $updateInfo->markFailed();
            }

            return UpdateInfoService::canRefreshAfterResponse() && $updateInfo->isStale($requested);
        } catch (Throwable $e) {
            Craft::warning('Ledge skipped the update info refresh: ' . $e->getMessage(), __METHOD__);

            return false;
        }
    }

    /**
     * Whether this poll asks for Craft's update info to be refreshed sooner
     * than the hourly refresh would.
     */
    public static function refreshRequested(HeaderCollection $headers): bool
    {
        return trim((string) $headers->get(self::REFRESH_HEADER)) === '1';
    }

    /**
     * Encode the health payload into the response body up front.
     * sendAndClose() sets Content-Length from the body before Yii would
     * format `data`, so a JSON response left in `data` goes out declaring
     * zero bytes.
     *
     * @param array<string, mixed> $healthData
     */
    public static function encodeForClose(Response $response, array $healthData): void
    {
        $response->format = Response::FORMAT_RAW;
        $response->data = null;
        $response->getHeaders()->set('Content-Type', 'application/json; charset=UTF-8');
        $response->content = Json::encode($healthData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
