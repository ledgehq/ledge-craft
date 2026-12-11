<?php

declare(strict_types=1);

namespace ledgehq\craftledge\tests;

use craft\web\Response;
use ledgehq\craftledge\controllers\HealthController;
use PHPUnit\Framework\TestCase;
use yii\web\HeaderCollection;

final class HealthControllerTest extends TestCase
{
    public function testPayloadIsInTheBodyBeforeTheConnectionCloses(): void
    {
        $response = new Response(['charset' => 'UTF-8']);
        $response->format = Response::FORMAT_JSON;
        $response->data = ['status' => 'healthy', 'url' => 'https://example.com/a', 'name' => 'Café'];

        HealthController::encodeForClose($response, ['status' => 'healthy', 'url' => 'https://example.com/a', 'name' => 'Café']);

        $this->assertSame('{"status":"healthy","url":"https://example.com/a","name":"Café"}', $response->content);
        $this->assertSame(Response::FORMAT_RAW, $response->format);
        $this->assertNull($response->data);
        $this->assertSame('application/json; charset=UTF-8', $response->getHeaders()->get('Content-Type'));
    }

    public function testOnlyAOneInTheRefreshHeaderAsksForARefresh(): void
    {
        $this->assertFalse(HealthController::refreshRequested(new HeaderCollection()));

        foreach (['0', 'true', 'yes', ''] as $value) {
            $headers = new HeaderCollection();
            $headers->set(HealthController::REFRESH_HEADER, $value);
            $this->assertFalse(HealthController::refreshRequested($headers), "'{$value}' asked for a refresh");
        }

        $headers = new HeaderCollection();
        $headers->set('x-ledge-refresh-updates', ' 1 ');
        $this->assertTrue(HealthController::refreshRequested($headers));
    }
}
