<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test\Extensions;

use PHPUnit\Framework\TestCase;
use Pig\CodingAgent\Extensions\WidgetStore;

final class WidgetStoreTest extends TestCase
{
    public function testSectionsReplaceMoveAndClearByKey(): void
    {
        $store = new WidgetStore();
        $store->set('todo', ['old'], ['placement' => 'workspace', 'title' => 'Tasks']);
        $store->set('review', ['pending'], ['placement' => 'workspace', 'title' => '']);
        $store->set('todo', ['new'], ['placement' => 'workspace']);
        $this->assertSame(['todo', 'review'], array_keys($store->all('workspace')));
        $this->assertSame(['content' => ['new'], 'placement' => 'workspace', 'title' => 'todo'], $store->all('workspace')['todo']);
        $this->assertSame('review', $store->all('workspace')['review']['title']);
        $store->set('todo', ['inline']);
        $this->assertSame(['review'], array_keys($store->all('workspace')));
        $store->set('review', null);
        $this->assertSame([], $store->all('workspace'));
        $this->assertSame(['todo'], array_keys($store->all()));
        $store->clear();
        $this->assertSame([], $store->all());
    }

    public function testWorkspaceRejectsTerminalFactories(): void
    {
        $store = new WidgetStore();
        $this->expectException(\InvalidArgumentException::class);
        $store->set('factory', static fn () => null, ['placement' => 'workspace']);
    }
}
