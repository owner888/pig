<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Test\Extensions;

use PHPUnit\Framework\TestCase;
use Pig\Ai\UserMessage;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Session\CustomEntry;
use Pig\CodingAgent\Session\SessionEntry;
use Pig\CodingAgent\Session\SessionManager;

final class ReadonlySessionManagerTest extends TestCase
{
    public function testTheContextOffersOnlyTheReadSideOfTheSession(): void
    {
        $store = SessionManager::previewOf('/workspace', [new UserMessage('question')]);
        $context = new ExtensionContext('/workspace', $store);
        $view = $context->sessionManager;
        self::assertNotNull($view);
        self::assertFalse(property_exists($context, 'store'));
        self::assertFalse(method_exists($view, 'append'));
        self::assertFalse(method_exists($view, 'goTo'));
        self::assertFalse(method_exists($view, 'setSessionName'));
        self::assertFalse(method_exists($view, 'appendCustomEntry'));

        self::assertSame($store->cwd, $view->getCwd());
        self::assertSame($store->id, $view->getSessionId());
        self::assertSame($store->path, $view->getSessionFile());
        self::assertSame(dirname($store->path), $view->getSessionDir());
        self::assertSame($store->header(), $view->getHeader());
        $root = $view->getLeafId();
        self::assertNotNull($root);
        self::assertEquals($view->getEntry($root), $view->getLeafEntry());
        self::assertNull($view->getEntry('missing'));

        $store->setSessionName('The title');
        $store->appendLabel($root, 'bookmark');
        self::assertSame('The title', $view->getSessionName());
        self::assertSame('bookmark', $view->getLabel($root));
        $store->appendCustomEntry('test', 'abandoned');
        $store->goTo($root);
        $store->appendCustomEntry('test', 'current');

        $notes = array_values(array_filter($view->getBranch(), static fn (SessionEntry $entry): bool => $entry->message instanceof CustomEntry));
        self::assertCount(1, $notes);
        self::assertSame('current', $notes[0]->message->data);
        self::assertCount(1, $view->getBranch($root));
        self::assertEquals($store->entries(), $view->getEntries());
        self::assertEquals($store->tree(), $view->getTree());
        self::assertEquals(SessionManager::buildSessionProjection($store->branchEntries()), $view->buildSessionProjection());
        self::assertEquals($store->branchEntries(), $view->buildContextEntries());
        self::assertNull((new ExtensionContext('/workspace'))->sessionManager);
    }
}
