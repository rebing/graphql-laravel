<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Tests\Unit\Console;

use PHPUnit\Framework\Attributes\DataProvider;
use Rebing\GraphQL\Console\DirectiveMakeCommand;
use Rebing\GraphQL\Tests\Support\Traits\MakeCommandAssertionTrait;
use Rebing\GraphQL\Tests\TestCase;

class DirectiveMakeCommandTest extends TestCase
{
    use MakeCommandAssertionTrait;

    #[DataProvider('dataForMakeCommand')]
    public function testCommand(
        string $inputName,
        string $expectedFilename,
        string $expectedClassDefinition,
        string $expectedGraphqlName,
    ): void {
        $this->assertMakeCommand(
            'Directive',
            DirectiveMakeCommand::class,
            $inputName,
            $expectedFilename,
            'App\\\\GraphQL\\\\Directives',
            $expectedClassDefinition,
            $expectedGraphqlName,
        );
    }

    /**
     * @return array<string,array<string,string>>
     */
    public static function dataForMakeCommand(): array
    {
        return [
            'Example' => [
                'inputName' => 'Example',
                'expectedFilename' => 'GraphQL/Directives/Example.php',
                'expectedClassDefinition' => 'Example extends Directive implements ValueDirective',
                'expectedGraphqlName' => 'example',
            ],
            'ExampleDirective' => [
                'inputName' => 'ExampleDirective',
                'expectedFilename' => 'GraphQL/Directives/ExampleDirective.php',
                'expectedClassDefinition' => 'ExampleDirective extends Directive implements ValueDirective',
                'expectedGraphqlName' => 'example',
            ],
        ];
    }
}
