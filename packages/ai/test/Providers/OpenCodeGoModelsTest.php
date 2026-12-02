<?php

declare(strict_types=1);

namespace Pig\Ai\Test\Providers;

use PHPUnit\Framework\TestCase;
use Pig\Ai\Api;
use Pig\Ai\Http\HttpClient;
use Pig\Ai\Model;
use Pig\Ai\Providers\OpenCodeGoModels;
use Pig\Async\Async;
use Pig\Test\CannedServer;

/** The OpenCode Go models one key may use: `GET /inference/go/v1/models` with the key. */
final class OpenCodeGoModelsTest extends TestCase
{
    public function testTheListIsAskedOfTheHostTheRowsSendRequestsTo(): void
    {
        $this->assertSame('https://opencode.ai/inference/go', OpenCodeGoModels::root('https://opencode.ai/inference/go/openai/v1'));
        $this->assertSame('https://opencode.ai/inference/go', OpenCodeGoModels::root('https://opencode.ai/inference/go/v1'));
        $this->assertSame('http://127.0.0.1:9/x/inference/go', OpenCodeGoModels::root('http://127.0.0.1:9/x/inference/go/openai/v1'));
        $this->assertNull(OpenCodeGoModels::root('https://proxy.example/v1'), 'a row pointed at a proxy has no list to ask');
    }

    public function testTheKeysModelIdsAreRead(): void
    {
        $server = new CannedServer();
        $body = (string) json_encode(['object' => 'list', 'data' => [['id' => 'kimi-k3', 'object' => 'model', 'name' => 'Kimi K3'], ['object' => 'model'], ['id' => 'glm-5.3']]]);
        $root = rtrim($server->start(["HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\n\r\n{$body}"]), '/') . '/inference/go';

        $ids = Async::run(static fn (): ?array => OpenCodeGoModels::fetch('sk-go', $root, new HttpClient(5.0)));

        $this->assertSame(['kimi-k3', 'glm-5.3'], $ids);
        $this->assertStringContainsString('GET /inference/go/v1/models ', $server->receivedHead());
        $this->assertStringContainsStringIgnoringCase('authorization: Bearer sk-go', $server->receivedHead());
    }

    public function testARejectedKeyOrAMissingEndpointLeavesTheCatalogAndOtherFailuresSaySo(): void
    {
        foreach ([401 => 'Unauthorized', 403 => 'Forbidden', 404 => 'Not Found'] as $status => $reason) {
            $server = new CannedServer();
            $root = rtrim($server->start(["HTTP/1.1 {$status} {$reason}\r\nContent-Length: 0\r\n\r\n"]), '/');
            $this->assertNull(Async::run(static fn (): ?array => OpenCodeGoModels::fetch('k', $root, new HttpClient(5.0))), (string) $status);
        }

        $server = new CannedServer();
        $root = rtrim($server->start(["HTTP/1.1 500 Internal Server Error\r\nContent-Length: 0\r\n\r\n"]), '/');
        $this->expectExceptionMessage('OpenCode Go model list request failed: 500');
        Async::run(static fn (): ?array => OpenCodeGoModels::fetch('k', $root, new HttpClient(5.0)));
    }

    public function testOnlyTheListedModelsAreKeptAsTheyAre(): void
    {
        $one = new Model('kimi-k3', 'Kimi K3', Api::OpenAiCompletions, 'opencode-go', OpenCodeGoModels::BASE_URL . '/openai/v1', 100_000, 8_000);
        $two = new Model('glm-5.3', 'GLM-5.3', Api::OpenAiCompletions, 'opencode-go', OpenCodeGoModels::BASE_URL . '/openai/v1', 100_000, 8_000);

        $this->assertSame([$two], OpenCodeGoModels::personalize([$one, $two], ['glm-5.3', 'not-in-the-catalog']));
    }
}
