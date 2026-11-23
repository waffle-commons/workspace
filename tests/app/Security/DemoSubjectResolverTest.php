<?php

declare(strict_types=1);

namespace WorkspaceTests\Security;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Waffle\Commons\Contracts\Constant\Constant;
use Waffle\Commons\Http\Factory\ServerRequestFactory;
use Workspace\Controller\HomeController;
use Workspace\Dto\GreetedResource;
use Workspace\Security\DemoSubjectResolver;

/**
 * M-kernel-18 : le résolveur lit les paramètres de route sous l'attribut que
 * définit le contrat (`Constant::ATTR_PARAMS`), jamais un nom écrit à la main.
 */
final class DemoSubjectResolverTest extends TestCase
{
    public function testTheOwnerComesFromTheContractParamsAttribute(): void
    {
        $subject = new DemoSubjectResolver()->resolve($this->helloRequest()->withAttribute(Constant::ATTR_PARAMS, [
            'name' => 'alice',
        ]));

        static::assertInstanceOf(GreetedResource::class, $subject);
        static::assertSame('alice', $subject->owner);
    }

    public function testAnotherRouteOrAMissingNameGivesNoSubject(): void
    {
        $resolver = new DemoSubjectResolver();

        static::assertNull($resolver->resolve($this->helloRequest()));
        static::assertNull($resolver->resolve($this->helloRequest()->withAttribute(Constant::ATTR_PARAMS, [
            'name' => '',
        ])));
        static::assertNull($resolver->resolve($this->helloRequest()->withAttribute(Constant::ATTR_METHOD, 'index')));
    }

    /** Le nom de l'attribut ne s'écrit qu'une fois, dans le contrat. */
    public function testTheResolverNeverSpellsTheAttributeName(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/app/Security/DemoSubjectResolver.php');

        static::assertIsString($source);
        static::assertStringContainsString('Constant::ATTR_PARAMS', $source);
        static::assertStringNotContainsString("getAttribute('_params')", $source);
    }

    private function helloRequest(): ServerRequestInterface
    {
        return new ServerRequestFactory()
            ->createServerRequest('GET', 'https://localhost/hello/alice')
            ->withAttribute(Constant::ATTR_CLASSNAME, HomeController::class)
            ->withAttribute(Constant::ATTR_METHOD, 'hello');
    }
}
