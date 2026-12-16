<?php

declare(strict_types=1);

namespace ledgehq\craftledge\controllers;

use Craft;
use craft\web\Controller;
use ledgehq\craftledge\Ledge;
use ledgehq\craftledge\security\ScanBusyException;
use Throwable;
use yii\web\Response;

class SecurityController extends Controller
{
    use AuthenticatesWithSecretKey;

    protected array|bool|int $allowAnonymous = ['index'];

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        Craft::$app->getResponse()->setNoCacheHeaders();

        if (!Ledge::getInstance()->getSettings()->isSecurityEnabled()) {
            $response = Craft::$app->getResponse();
            $response->setStatusCode(404);
            $response->format = Response::FORMAT_JSON;
            $response->data = ['error' => 'Not enabled'];
            return false;
        }

        $error = $this->validateSecretKey();
        if ($error !== null) {
            return $this->rejectWithSecretKeyError($error);
        }

        return true;
    }

    public function actionIndex(): Response
    {
        try {
            $report = Ledge::getInstance()->security->getReport();
        } catch (ScanBusyException) {
            $response = Craft::$app->getResponse();
            $response->setStatusCode(409);
            $response->getHeaders()->set('Retry-After', (string)Ledge::currentSettings()->securityTimeBudget);

            return $this->asJson(['code' => 'scan_busy', 'error' => 'A scan is already running']);
        } catch (Throwable $e) {
            Craft::error('Ledge security report failed: ' . get_class($e), __METHOD__);
            Craft::$app->getResponse()->setStatusCode(503);

            return $this->asJson(['error' => 'The security report is unavailable']);
        }

        return $this->asJson($report);
    }
}
