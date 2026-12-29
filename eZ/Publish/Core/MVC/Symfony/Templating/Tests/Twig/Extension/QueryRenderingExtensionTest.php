<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Publish\Core\MVC\Symfony\Templating\Tests\Twig\Extension;

use eZ\Publish\Core\MVC\Symfony\Templating\Twig\Extension\QueryRenderingExtension;
use Symfony\Component\HttpKernel\Fragment\FragmentHandler;

final class QueryRenderingExtensionTest extends FileSystemTwigIntegrationTestCase
{
    protected function getExtensions(): array
    {
        $fragmentHandler = $this->createMock(FragmentHandler::class);
        $fragmentHandler
            ->method('render')
            ->willReturnCallback(static function (...$args): string {
                // since PHP 8.2 class names are exported with a leading backslash
                return preg_replace('/^(\s*)\\\\(?=\w+\\\\)/m', '$1', var_export($args, true));
            });

        return [
            new QueryRenderingExtension($fragmentHandler),
        ];
    }

    protected function getFixturesDir(): string
    {
        return __DIR__ . '/_fixtures/query_rendering_functions/';
    }
}
