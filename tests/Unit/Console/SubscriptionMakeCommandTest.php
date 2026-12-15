<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Tests\Unit\Console;

use PHPUnit\Framework\Attributes\DataProvider;
use Rebing\GraphQL\Console\SubscriptionMakeCommand;
use Rebing\GraphQL\Tests\Support\Traits\MakeCommandAssertionTrait;
use Rebing\GraphQL\Tests\TestCase;

class SubscriptionMakeCommandTest extends TestCase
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
            'Subscription',
            SubscriptionMakeCommand::class,
            $inputName,
            $expectedFilename,
            'App\\\\GraphQL\\\\Subscriptions',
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
                'expectedFilename' => 'GraphQL/Subscriptions/Example.php',
                'expectedClassDefinition' => 'Example extends Subscription',
                'expectedGraphqlName' => "'name' => 'example',",
            ],
            'ExampleSubscription' => [
                'inputName' => 'ExampleSubscription',
                'expectedFilename' => 'GraphQL/Subscriptions/ExampleSubscription.php',
                'expectedClassDefinition' => 'ExampleSubscription extends Subscription',
                'expectedGraphqlName' => "'name' => 'example',",
            ],
        ];
    }
}
