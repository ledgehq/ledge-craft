<?php

declare(strict_types=1);

namespace ledgehq\craftledge\controllers;

use Craft;
use craft\web\Controller;
use ledgehq\craftledge\Ledge;
use ledgehq\craftledge\services\UpdateInfoService;
use Throwable;
use yii\helpers\Json;
use yii\web\Response;

class HealthController extends Controller
{
    use AuthenticatesWithSecretKey;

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
        $updatesWereCached = $this->updatesWereCached();

        $healthData = Ledge::getInstance()->health->runChecks();

        $this->response->setStatusCode(
            $healthData['status'] === 'unhealthy' ? 503 : 200
        );

        if (!$this->shouldRefreshAfterResponse($updateInfo, $updatesWereCached)) {
            return $this->asJson($healthData);
        }

        // Refresh Craft's update info once the poll has its answer, so a
        // slow API call never delays it. The next poll reports the result.
        self::encodeForClose($this->response, $healthData);
        $this->response->sendAndClose();
        $updateInfo->refresh();

        return $this->response;
    }

    /**
     * Whether Craft already had update info cached before the checks ran.
     * Without it, the version checks fetch it themselves, so this poll
     * already carries fresh data.
     */
    private function updatesWereCached(): bool
    {
        try {
            return Craft::$app->getUpdates()->getIsUpdateInfoCached();
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * A refresh runs after the response only where PHP can actually hand
     * the response over first (php-fpm, FrankenPHP); elsewhere the poll
     * would wait on Craft's API, so Craft's own daily refresh stands. A
     * failing cache never costs the poll its answer.
     */
    private function shouldRefreshAfterResponse(UpdateInfoService $updateInfo, bool $updatesWereCached): bool
    {
        try {
            if (!$updatesWereCached) {
                $updateInfo->markRefreshed();
            }

            return function_exists('fastcgi_finish_request') && $updateInfo->isStale();
        } catch (Throwable $e) {
            Craft::warning('Ledge skipped the update info refresh: ' . $e->getMessage(), __METHOD__);

            return false;
        }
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
