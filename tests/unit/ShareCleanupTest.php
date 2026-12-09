<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\AppInfo\Application;
use OCA\Pulse\Db\RoomMapper;
use OCA\Pulse\Listener\GroupDeletedListener;
use OCA\Pulse\Listener\UserDeletedListener;
use OCA\Pulse\Service\RoomService;
use OCA\Pulse\Service\ShareService;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\EventDispatcher\Event;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\IGroup;
use OCP\IUser;
use OCP\User\Events\UserDeletedEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A deleted account or group takes the room shares made to it: a new
 * account or group with the same id must not inherit colleagues' decks.
 */
#[CoversClass(GroupDeletedListener::class)]
#[CoversClass(UserDeletedListener::class)]
class ShareCleanupTest extends TestCase {
    public function testDeletedAccountTakesItsShares(): void {
        $shares = $this->createMock(ShareService::class);
        $shares->expects($this->once())->method('deleteForUser')->with('bob');
        $rooms = $this->createMock(RoomMapper::class);
        $rooms->method('findByOwner')->willReturn([]);
        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn('bob');

        (new UserDeletedListener($rooms, $this->createMock(RoomService::class), $this->createMock(LoggerInterface::class), $shares))
            ->handle(new UserDeletedEvent($user));
    }

    public function testAFailingShareCleanupStillDeletesTheRooms(): void {
        $shares = $this->createMock(ShareService::class);
        $shares->method('deleteForUser')->willThrowException(new \RuntimeException('db down'));
        $rooms = $this->createMock(RoomMapper::class);
        $rooms->expects($this->once())->method('findByOwner')->with('bob')->willReturn([]);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');
        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn('bob');

        (new UserDeletedListener($rooms, $this->createMock(RoomService::class), $logger, $shares))
            ->handle(new UserDeletedEvent($user));
    }

    public function testDeletedGroupTakesItsShares(): void {
        $shares = $this->createMock(ShareService::class);
        $shares->expects($this->once())->method('deleteForGroup')->with('math');
        $group = $this->createMock(IGroup::class);
        $group->method('getGID')->willReturn('math');
        $listener = new GroupDeletedListener($shares, $this->createMock(LoggerInterface::class));

        $listener->handle(new GroupDeletedEvent($group));
        $listener->handle(new Event()); // a foreign event changes nothing
    }

    public function testApplicationRegistersTheGroupListener(): void {
        $context = $this->createMock(IRegistrationContext::class);
        $registered = [];
        $context->method('registerEventListener')->willReturnCallback(
            function (string $event, string $listener) use (&$registered): void {
                $registered[] = [$event, $listener];
            },
        );
        $app = (new \ReflectionClass(Application::class))->newInstanceWithoutConstructor();
        $app->register($context);

        $this->assertContains([GroupDeletedEvent::class, GroupDeletedListener::class], $registered);
    }
}
