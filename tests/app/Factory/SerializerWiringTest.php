<?php

declare(strict_types=1);

namespace WorkspaceTests\Factory;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionProperty;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Serializer\Normalizer\CompiledNormalizerLoader;
use Workspace\Factory\AppKernelFactory;

/**
 * Les normaliseurs compilés (API-02) hors dev et test : un build que le worker peut
 * écrire est refusé et la lecture par réflexion sert à sa place, pour qu'une écriture
 * de fichier dans le worker ne devienne jamais une exécution de code au boot suivant.
 */
final class SerializerWiringTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function environments(): iterable
    {
        yield 'dev' => [Constant::ENV_DEV, false];
        yield 'test' => [Constant::ENV_TEST, false];
        yield 'prod' => [Constant::ENV_PROD, true];
        yield 'un environnement inconnu' => ['staging', true];
    }

    #[DataProvider('environments')]
    public function testHorsDevEtTestLeBuildDoitEtreProtegeEnEcriture(string $env, bool $required): void
    {
        $loader = AppKernelFactory::serializerLoader('/srv/app', new NullLogger(), $env);

        static::assertSame(
            $required,
            new ReflectionProperty(CompiledNormalizerLoader::class, 'requireWriteProtected')->getValue($loader),
        );
    }
}
