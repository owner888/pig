<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Web;

use Closure;
use Pig\CodingAgent\Auth;
use Pig\CodingAgent\ProviderAccountView;
use Pig\CodingAgent\Extensions\WebPanel;
use RuntimeException;

/** Core's provider credentials panel, distinct from the Web server's own user accounts. */
final readonly class ProviderAccountsPanel
{
    public const string ID = 'provider-accounts';

    /** @param (Closure(): bool)|null $canChange host's current-session guard */
    public function __construct(private Auth $auth, private ?Closure $canChange = null)
    {
    }

    public function webPanel(): WebPanel
    {
        return new WebPanel(
            self::ID,
            ['en' => 'Provider accounts', 'zh-CN' => '模型账号'],
            fn (array $request): array => $this->render($request['locale']),
            function (string $action, array $args): ?string {
                if ($this->canChange !== null && !($this->canChange)()) {
                    throw new RuntimeException('Wait for the current Web sessions to finish before changing provider accounts.');
                }
                $provider = $args['provider'] ?? null;
                $id = $args['id'] ?? null;
                if (!is_string($provider) || !is_string($id) || $provider === '' || $id === '') {
                    throw new RuntimeException('Select an exact provider and account.');
                }
                match ($action) {
                    'select' => $this->auth->selectAccount($provider, $id),
                    'remove' => $this->auth->removeAccount($provider, $id),
                    default => throw new RuntimeException('Unknown account action.'),
                };

                return null;
            },
            icon: '👤',
            commands: ['accounts'],
            placement: 'header',
        );
    }

    /** @return list<array<string, mixed>> */
    public function render(string $locale, ?int $now = null): array
    {
        $zh = str_starts_with(strtolower($locale), 'zh');
        $now ??= \Pig\Ai\Timestamp::nowMs();
        $groups = $this->auth->accountGroups();
        $blocks = [];
        foreach ($groups as $provider => $rows) {
            $name = ProviderAccountView::name($provider);
            $blocks[] = ['type' => 'heading', 'text' => $name];
            $items = [];
            foreach ($rows as $row) {
                $args = ['provider' => $provider, 'id' => $row['id']];
                $actions = [];
                if (!$row['active']) {
                    $actions[] = [
                        'label' => $zh ? '启用' : 'Use', 'action' => 'select', 'args' => $args,
                        'confirm' => $zh ? '请先停止使用该 Provider 的其他会话，再切换账号。继续？' : 'Stop other sessions using this provider before changing accounts. Continue?',
                    ];
                }
                $actions[] = [
                    'label' => $zh ? '移除' : 'Remove', 'action' => 'remove', 'args' => $args, 'tone' => 'danger',
                    'confirm' => $zh ? "从 pig 移除 {$row['label']}？旧备份不受影响。" : "Remove {$row['label']} from pig? Legacy backups are not changed.",
                ];
                $items[] = [
                    'title' => $row['label'], 'detail' => $row['active'] ? ($zh ? '使用中' : 'active') : null,
                    'meta' => ProviderAccountView::expiry($row['expires'], $now, $zh),
                    'tone' => $row['expires'] <= $now ? 'warning' : 'muted',
                    'active' => $row['active'], 'actions' => $actions,
                ];
            }
            $blocks[] = ['type' => 'list', 'items' => $items];
        }
        $blocks[] = ['type' => 'text', 'tone' => 'muted', 'text' => $zh
            ? '在终端使用 /accounts add <provider> 添加 OAuth 账号。仅显示具有稳定身份的账号；旧记录需先迁移。'
            : 'Add OAuth accounts in the terminal with /accounts add <provider>. Only stable account identities are listed; migrate older records first.'];

        return $blocks;
    }

}
