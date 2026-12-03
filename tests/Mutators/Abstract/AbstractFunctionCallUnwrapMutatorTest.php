<?php

declare(strict_types=1);
use Pest\Mutate\Mutators\Abstract\AbstractFunctionCallUnwrapMutator;
use Pest\Mutate\Mutators\String\UnwrapChop;
use PhpParser\Node\ArgPlaceholder;
use PhpParser\Node\Attribute;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;

it('does not unwrap expression function calls', function (): void {
    mutateCode(UnwrapChop::class, <<<'CODE'
        <?php

        $a = ($this->chop)('foo');
        CODE);
})->expectExceptionMessage('No mutation performed');

it('can not mutate non function call nodes', function (): void {
    expect(UnwrapChop::can(new Attribute(new Name('chop'))))
        ->toBeFalse();
});

it('handles function calls', function (): void {
    expect(UnwrapChop::nodesToHandle())->toBe([FuncCall::class]);
});

it('matches the function name as a string, not as a number', function (): void {
    $mutator = new class extends AbstractFunctionCallUnwrapMutator
    {
        public static function functionName(): string
        {
            return '10';
        }
    };

    expect($mutator::can(new FuncCall(new Name('1e1'))))->toBeFalse()
        ->and($mutator::can(new FuncCall(new Name('10'))))->toBeTrue();
});

it('refuses to mutate a node that is not a function call', function (): void {
    UnwrapChop::mutate(new Attribute(new Name('chop')));
})->throws(AssertionError::class)->skip(ini_get('zend.assertions') !== '1', 'assertions are compiled out');

it('requires every unwrap mutator to name its function publicly', function (): void {
    expect(get_class_methods(AbstractFunctionCallUnwrapMutator::class))->toContain('functionName');
});

it('replaces a partial application of the function with an empty callable', function (): void {
    expect(mutateCode(UnwrapChop::class, <<<'CODE'
        <?php

        array_map(chop(?), $array);
        CODE))->toBe(<<<'CODE'
        <?php

        array_map(fn($value) => $value, $array);
        CODE);
})->skip(! class_exists(ArgPlaceholder::class), 'nikic/php-parser before 5.9 has no partial function application');
