<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Console;

use Illuminate\Console\GeneratorCommand;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand('make:graphql:subscription')]
class SubscriptionMakeCommand extends GeneratorCommand
{
    protected $signature = 'make:graphql:subscription {name}';
    protected $description = 'Create a new GraphQL subscription class';
    protected $type = 'Subscription';

    protected function getStub(): string
    {
        return __DIR__ . '/stubs/subscription.stub';
    }

    protected function getDefaultNamespace($rootNamespace): string
    {
        return $rootNamespace . '\GraphQL\Subscriptions';
    }

    protected function buildClass($name): string
    {
        $stub = parent::buildClass($name);

        return $this->replaceGraphqlName($stub);
    }

    protected function replaceGraphqlName(string $stub): string
    {
        $graphqlName = lcfirst($this->getNameInput());
        $graphqlName = \Safe\preg_replace('/Subscription$/', '', $graphqlName);

        return str_replace(
            'DummyGraphqlName',
            $graphqlName,
            $stub,
        );
    }
}
