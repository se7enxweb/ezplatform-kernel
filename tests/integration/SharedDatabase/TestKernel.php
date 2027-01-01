<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use eZ\Publish\Core\FieldType\Null\Type as NullType;
use eZ\Publish\Core\FieldType\Unindexed;
use eZ\Publish\Core\Persistence\Legacy\Content\FieldValue\Converter\NullConverter;
use EzSystems\DoctrineSchemaBundle\DoctrineSchemaBundle;
use EzSystems\PlatformInstallerBundle\EzSystemsPlatformInstallerBundle;
use Ibexa\Contracts\Core\Test\IbexaTestKernel;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * The platform on a database of Exponential.
 */
class TestKernel extends IbexaTestKernel
{
    /** Field types of Exponential that the platform has no class for */
    private const OTHER_FIELD_TYPES = ['ezpackage', 'ezxmltext'];

    private const NO_CACHE = 'test.no_persistence_cache';

    public function registerBundles(): iterable
    {
        yield from parent::registerBundles();

        yield new DoctrineSchemaBundle();
        yield new EzSystemsPlatformInstallerBundle();
    }

    protected function loadConfiguration(LoaderInterface $loader): void
    {
        parent::loadConfiguration($loader);

        $loader->load(static function (ContainerBuilder $container): void {
            foreach (self::OTHER_FIELD_TYPES as $identifier) {
                $container->setDefinition('test.field_type.' . $identifier, new Definition(NullType::class, [$identifier]))
                    ->addTag('ezplatform.field_type', ['alias' => $identifier]);
                $container->setDefinition('test.converter.' . $identifier, new Definition(NullConverter::class))
                    ->addTag('ezplatform.field_type.legacy_storage.converter', ['alias' => $identifier]);
                $container->setDefinition('test.indexable.' . $identifier, new Definition(Unindexed::class))
                    ->addTag('ezplatform.field_type.indexable', ['alias' => $identifier]);
            }
            $container->setDefinition(self::NO_CACHE, new Definition(TagAwareAdapter::class, [new Definition(NullAdapter::class)]))
                ->setPublic(true);
            $container->loadFromExtension('ezpublish', [
                'system' => [
                    'default' => [
                        'cache_service_name' => self::NO_CACHE,
                        'languages' => ['eng-US'],
                    ],
                ],
            ]);
        });
    }
}
