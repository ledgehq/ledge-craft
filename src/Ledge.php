<?php

declare(strict_types=1);

namespace ledgehq\craftledge;

use Craft;
use craft\base\Model;
use craft\base\Plugin;
use craft\console\Application as ConsoleApplication;
use craft\events\RegisterUrlRulesEvent;
use craft\helpers\App;
use craft\web\twig\variables\CraftVariable;
use craft\web\UrlManager;
use ledgehq\craftledge\console\controllers\DefaultController;
use ledgehq\craftledge\mail\SandboxMailCapture;
use ledgehq\craftledge\models\Settings;
use ledgehq\craftledge\services\AcquireService;
use ledgehq\craftledge\services\ContentService;
use ledgehq\craftledge\services\DependenciesService;
use ledgehq\craftledge\services\HealthService;
use ledgehq\craftledge\services\SecurityService;
use ledgehq\craftledge\services\UpdateInfoService;
use ledgehq\craftledge\variables\LedgeVariable;
use yii\base\Event;

/**
 * @method static Ledge getInstance()
 * @method Settings getSettings()
 * @property-read HealthService $health
 * @property-read AcquireService $acquire
 * @property-read DependenciesService $dependencies
 * @property-read ContentService $content
 * @property-read SecurityService $security
 * @property-read UpdateInfoService $updateInfo
 */
class Ledge extends Plugin
{
    public string $schemaVersion = '1.0.0';
    public bool $hasCpSettings = false;

    public static function config(): array
    {
        return [
            'components' => [
                'health' => HealthService::class,
                'acquire' => AcquireService::class,
                'dependencies' => DependenciesService::class,
                'content' => ContentService::class,
                'security' => SecurityService::class,
                'updateInfo' => UpdateInfoService::class,
            ],
        ];
    }

    /**
     * Effective settings, or the defaults when the plugin is not loaded (unit
     * tests exercise checks without a Craft application or plugin instance).
     */
    public static function currentSettings(): Settings
    {
        $instance = static::getInstance();

        return $instance !== null ? $instance->getSettings() : new Settings();
    }

    /**
     * Whether this request or command runs in a Ledge sandbox (the copy of
     * the site an update run or dry run rehearses on), from the
     * `LEDGE_SANDBOX` env var the Ledge runner sets there. `CRAFT_ENVIRONMENT`
     * stays `production` in the sandbox so the rehearsal behaves like the
     * live site; use this to hold back side effects such as payments, CRM
     * syncs and outgoing webhooks rather than to skip code paths.
     */
    public static function isSandbox(): bool
    {
        return App::parseBooleanEnv(App::env('LEDGE_SANDBOX')) === true;
    }

    public function init(): void
    {
        parent::init();

        Event::on(CraftVariable::class, CraftVariable::EVENT_INIT, function(Event $event) {
            /** @var CraftVariable $variable */
            $variable = $event->sender;
            $variable->set('ledge', LedgeVariable::class);
        });

        // Not deferred to onInit(), which runs only after every plugin has
        // initialised: mail sent from their init() would not be captured.
        if (self::isSandbox()) {
            SandboxMailCapture::register($this->getSettings());
        }

        Craft::$app->onInit(function() {
            SandboxMailCapture::reassertLast();
            $this->registerRoutes();
            $this->registerConsoleCommands();
        });
    }

    protected function createSettingsModel(): ?Model
    {
        $fileConfig = Craft::$app->getConfig()->getConfigFromFile('ledge');

        return Settings::fromConfig(is_array($fileConfig) ? $fileConfig : []);
    }

    private function registerRoutes(): void
    {
        $settings = $this->getSettings();
        $endpointPath = $settings->endpointPath;
        $dependenciesPath = $settings->isDependenciesEnabled() ? $settings->dependenciesPath : null;
        $urisPath = $settings->isUrisEnabled() ? $settings->urisPath : null;
        $contentPath = $settings->isContentEnabled() ? $settings->contentPath : null;
        $securityPath = $settings->isSecurityEnabled() ? $settings->securityPath : null;
        $acquirePath = $settings->isAcquireEnabled() ? $settings->acquirePath : null;

        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_SITE_URL_RULES,
            function(RegisterUrlRulesEvent $event) use ($endpointPath, $dependenciesPath, $urisPath, $contentPath, $securityPath, $acquirePath) {
                $event->rules[$endpointPath] = 'ledge/health/index';
                if ($dependenciesPath !== null) {
                    $event->rules["GET {$dependenciesPath}"] = 'ledge/dependencies/index';
                }

                if ($urisPath !== null) {
                    $event->rules["GET {$urisPath}"] = 'ledge/uris/index';
                }

                if ($contentPath !== null) {
                    $event->rules["GET {$contentPath}"] = 'ledge/content/index';
                }

                if ($securityPath !== null) {
                    $event->rules["GET {$securityPath}"] = 'ledge/security/index';
                }

                if ($acquirePath !== null) {
                    $event->rules["POST {$acquirePath}"] = 'ledge/acquire/index';
                    $event->rules["GET {$acquirePath}/<runId:[A-Za-z0-9\\-]{1,64}>"] = 'ledge/acquire/status';
                }
            }
        );
    }

    private function registerConsoleCommands(): void
    {
        if (Craft::$app instanceof ConsoleApplication) {
            Craft::$app->controllerMap['ledge'] = DefaultController::class;
        }
    }
}
