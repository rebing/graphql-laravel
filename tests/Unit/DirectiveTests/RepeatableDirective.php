<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Tests\Unit\DirectiveTests;

use GraphQL\Type\Definition\Type;

class RepeatableDirective extends SuffixDirective
{
    protected $attributes = [
        'name' => 'repeatable',
        'isRepeatable' => true,
        'directives' => [[SuffixDirective::class, ['text' => '?']]],
    ];

    public function args(): array
    {
        // Different from `@suffix`, to tell them apart
        return ['text' => ['type' => Type::string(), 'defaultValue' => '+']];
    }
}
