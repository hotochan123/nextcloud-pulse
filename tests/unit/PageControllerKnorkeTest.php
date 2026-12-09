<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use OCA\Pulse\Controller\PageController;
use OCA\Pulse\Service\Limits;
use OCP\App\IAppManager;
use OCP\AppFramework\Services\IInitialState;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * "To Knorke board": the moderator page says whether Knorke is enabled for
 * the signed-in account (initial state `knorke`); without it the desk shows
 * no button and never calls Knorke.
 */
#[CoversClass(PageController::class)]
class PageControllerKnorkeTest extends TestCase {

    /** @return array<string, array{bool}> */
    public static function enabledCases(): array {
        return ['enabled for the account' => [true], 'not enabled or not installed' => [false]];
    }

    #[DataProvider('enabledCases')]
    public function testInitialStateFollowsKnorkeForTheUser(bool $enabled): void {
        $user = $this->createMock(IUser::class);
        $session = $this->createMock(IUserSession::class);
        $session->method('getUser')->willReturn($user);
        $apps = $this->createMock(IAppManager::class);
        $apps->expects($this->once())->method('isEnabledForUser')->with('knorke', $user)->willReturn($enabled);
        $state = $this->stateExpecting(['knorke' => $enabled, 'questionMax' => 1000]);

        $controller = new PageController($this->createMock(IRequest::class), $apps, $session, $state, $this->limits(null));
        $response = $controller->index();
        $this->assertSame('index', $response->getTemplateName());
    }

    public function testNoUserMeansNoKnorke(): void {
        $session = $this->createMock(IUserSession::class);
        $session->method('getUser')->willReturn(null);
        $apps = $this->createMock(IAppManager::class);
        $apps->expects($this->never())->method('isEnabledForUser');
        $state = $this->stateExpecting(['knorke' => false, 'questionMax' => 1000]);

        (new PageController($this->createMock(IRequest::class), $apps, $session, $state, $this->limits(null)))->index();
    }

    /**
     * The composer's question counter: the page hands over the instance's
     * question length limit; a broken setting (0, negative) gives the default.
     *
     * @return array<string, array{?int, int}>
     */
    public static function questionMaxCases(): array {
        return ['default' => [null, 1000], 'raised by the admin' => [4000, 4000], 'set to 0' => [0, 1000], 'negative' => [-5, 1000]];
    }

    #[DataProvider('questionMaxCases')]
    public function testQuestionMaxFollowsTheLimit(?int $stored, int $expected): void {
        $session = $this->createMock(IUserSession::class);
        $session->method('getUser')->willReturn(null);
        $state = $this->stateExpecting(['knorke' => false, 'questionMax' => $expected]);

        (new PageController($this->createMock(IRequest::class), $this->createMock(IAppManager::class), $session, $state, $this->limits($stored)))->index();
    }

    /** @param array<string, mixed> $expected key => value, each provided exactly once */
    private function stateExpecting(array $expected): IInitialState {
        $state = $this->createMock(IInitialState::class);
        $state->expects($this->exactly(count($expected)))->method('provideInitialState')
            ->willReturnCallback(function (string $key, mixed $value): void {
                $this->seen[$key] = $value;
            });
        $this->expected = $expected;
        return $state;
    }

    /** @var array<string, mixed> */
    private array $seen = [];
    /** @var array<string, mixed> */
    private array $expected = [];

    protected function assertPostConditions(): void {
        if ($this->expected !== []) {
            $this->assertSame($this->expected, $this->seen);
        }
    }

    private function limits(?int $stored): Limits {
        $config = $this->createMock(IAppConfig::class);
        $config->method('getValueInt')->willReturnCallback(fn (string $app, string $key, int $default): int => $key === Limits::QUESTION_LENGTH && $stored !== null ? $stored : $default);
        return new Limits($config);
    }
}
