<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The .htaccess that hides the development tree of a git checkout served by
 * Apache. It left factory/, screenshots/, the source maps and some config
 * files reachable (security audit 2026-12, I1). Its RedirectMatch patterns
 * are PCRE, as Apache reads them, so they are tried here on request paths.
 */
#[CoversNothing]
class HtaccessTest extends TestCase {

    public static function hidden(): array {
        return array_map(static fn (string $p): array => [$p], [
            'factory' => '/apps/pulse/factory/backlog.md',
            'factory.json' => '/apps/pulse/factory.json',
            'screenshots' => '/apps/pulse/screenshots/01-projector-live.png',
            'source map' => '/apps/pulse/js/pulse-main.js.map',
            'phpunit.xml' => '/apps/pulse/phpunit.xml',
            'traefik rule' => '/apps/pulse/office-addin/traefik/http.routers.pulse-embed.yml',
            'git' => '/apps/pulse/.git/config',
            'sources' => '/apps/pulse/src/main.js',
            'docs' => '/apps/pulse/docs/ADMIN.md',
            'package' => '/apps/pulse/package.json',
            'custom apps, webroot' => '/nextcloud/custom_apps/pulse/factory/CONTEXT.md',
        ]);
    }

    public static function served(): array {
        return array_map(static fn (string $p): array => [$p], [
            'bundle' => '/apps/pulse/js/pulse-main.js',
            'embed shell' => '/apps/pulse/js/pulse-embed.js',
            'styles' => '/apps/pulse/css/embed.css',
            'icon' => '/apps/pulse/img/app.svg',
            'add-in readme' => '/apps/pulse/office-addin/README.md',
            'a route' => '/index.php/apps/pulse/s/ABCDEF',
        ]);
    }

    #[DataProvider('hidden')]
    public function testHidden(string $path): void {
        $this->assertTrue($this->blocked($path), $path);
    }

    #[DataProvider('served')]
    public function testServed(string $path): void {
        $this->assertFalse($this->blocked($path), $path);
    }

    private function blocked(string $path): bool {
        $rules = (string)file_get_contents(dirname(__DIR__, 2) . '/.htaccess');
        preg_match_all('/^\s*RedirectMatch 404 "([^"]+)"/m', $rules, $m);
        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $pattern) {
            if (preg_match('~' . str_replace('~', '\~', $pattern) . '~', $path) === 1) {
                return true;
            }
        }
        return false;
    }
}
