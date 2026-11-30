<?php

declare(strict_types=1);

namespace ledgehq\craftledge\tests;

use craft\web\Response;
use ledgehq\craftledge\controllers\HealthController;
use PHPUnit\Framework\TestCase;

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
}
