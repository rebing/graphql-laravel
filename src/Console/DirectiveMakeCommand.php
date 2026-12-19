<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Console;

use Illuminate\Console\GeneratorCommand;
use Illuminate\Support\Str;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand('make:graphql:directive')]
class DirectiveMakeCommand extends GeneratorCommand
{
    protected $signature = 'make:graphql:directive {name}';
    protected $description = 'Create a new GraphQL directive class';
    protected $type = 'Directive';

    protected function getStub(): string
    {
        return __DIR__ . '/stubs/directive.stub';
    }

    protected function getDefaultNamespace($rootNamespace): string
    {
        return $rootNamespace . '\GraphQL\Directives';
    }

    protected function buildClass($name): string
    {
        $graphqlName = Str::camel(\Safe\preg_replace('/(?<=.)Directive$/', '', class_basename($name)));

        return str_replace('DummyGraphqlName', $graphqlName, parent::buildClass($name));
    }
}
