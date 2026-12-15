<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Support;

use GraphQL\Language\DirectiveLocation;
use GraphQL\Type\Definition\Directive as BaseDirective;
use LogicException;
use Rebing\GraphQL\Support\Contracts\FieldDirective;
use Rebing\GraphQL\Support\Contracts\InputDirective;
use Rebing\GraphQL\Support\Contracts\OperationDirective;
use Rebing\GraphQL\Support\Contracts\SchemaDirective;
use Rebing\GraphQL\Support\Contracts\ValueDirective;

/**
 * A directive which is executed. What it does is defined by the interfaces of
 * `Rebing\GraphQL\Support\Contracts` it implements, each one for some locations.
 *
 * The arguments of the directive are always called `$directiveArgs`. If multiple
 * directives are used at the same location, values are passed from left to right.
 */
abstract class Directive extends BaseDirective
{
    /** Part of the specification since September 2026, but not yet known by webonyx/graphql-php. */
    public const DIRECTIVE_DEFINITION = 'DIRECTIVE_DEFINITION';

    /** Interfaces of which at least one is needed per location */
    private const INTERFACES = [
        DirectiveLocation::QUERY => [OperationDirective::class],
        DirectiveLocation::MUTATION => [OperationDirective::class],
        DirectiveLocation::SUBSCRIPTION => [OperationDirective::class],
        DirectiveLocation::FIELD => [FieldDirective::class, ValueDirective::class],
        DirectiveLocation::FRAGMENT_DEFINITION => [FieldDirective::class, ValueDirective::class],
        DirectiveLocation::FRAGMENT_SPREAD => [FieldDirective::class, ValueDirective::class],
        DirectiveLocation::INLINE_FRAGMENT => [FieldDirective::class, ValueDirective::class],
        DirectiveLocation::VARIABLE_DEFINITION => [InputDirective::class],
        DirectiveLocation::OBJECT => [FieldDirective::class, ValueDirective::class, SchemaDirective::class],
        DirectiveLocation::FIELD_DEFINITION => [FieldDirective::class, ValueDirective::class, SchemaDirective::class],
        DirectiveLocation::SCALAR => [ValueDirective::class, InputDirective::class, SchemaDirective::class],
        DirectiveLocation::ARGUMENT_DEFINITION => [InputDirective::class, SchemaDirective::class],
        DirectiveLocation::INPUT_OBJECT => [InputDirective::class, SchemaDirective::class],
        DirectiveLocation::INPUT_FIELD_DEFINITION => [InputDirective::class, SchemaDirective::class],
    ];

    /** @var array<string,mixed> */
    protected $attributes = [];

    /** @var array<class-string,true> */
    private static array $constructing = [];

    /** @var array<string,list<array{Directive,array<string,mixed>}>> */
    private array $appliedToArgs = [];

    public function __construct()
    {
        if (isset(self::$constructing[static::class])) {
            throw new LogicException(static::class . ' must not reference itself');
        }

        self::$constructing[static::class] = true;

        try {
            $config = array_merge($this->attributes, ['args' => $this->args()], $this->attributes());
            [$config] = AppliedDirectives::apply($config, $config['directives'] ?? [], self::DIRECTIVE_DEFINITION);
            [$config['args'], $this->appliedToArgs] = AppliedDirectives::args($config['args']);
        } finally {
            unset(self::$constructing[static::class]);
        }

        foreach ($this->locations() as $location) {
            $interfaces = self::INTERFACES[$location] ?? [SchemaDirective::class];

            if (!array_filter($interfaces, fn (string $interface): bool => $this instanceof $interface)) {
                throw new LogicException(\sprintf(
                    '%s may be used on %s, so it has to implement %s',
                    static::class,
                    $location,
                    implode(' or ', $interfaces),
                ));
            }
        }

        // Unknown locations would break the introspection
        $config['locations'] = array_values(array_filter($this->locations(), DirectiveLocation::has(...)));

        parent::__construct($config); // @phpstan-ignore argument.type (dynamic config can't be statically verified)
    }

    /**
     * @return array<string,mixed>
     */
    public function attributes(): array
    {
        return [];
    }

    /**
     * @return array<string,array<string,mixed>>
     */
    public function args(): array
    {
        return [];
    }

    /**
     * @return list<string> See the constants of `\GraphQL\Language\DirectiveLocation`
     */
    abstract public function locations(): array;

    /**
     * Applies the directives used for the arguments of this directive.
     *
     * @internal
     *
     * @param array<string,mixed> $directiveArgs
     * @return array<string,mixed>
     */
    final public function transformArgs(array $directiveArgs): array
    {
        return AppliedDirectives::transformInputs($directiveArgs, $this->appliedToArgs);
    }
}
