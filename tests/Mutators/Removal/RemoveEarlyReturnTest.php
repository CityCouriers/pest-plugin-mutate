<?php

declare(strict_types=1);

use Pest\Mutate\Factories\NodeTraverserFactory;
use Pest\Mutate\Mutators\Removal\RemoveEarlyReturn;
use Pest\Mutate\Support\PhpParserFactory;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;

// mutate()
//    ->class(RemoveEarlyReturn::class);

it('removes an early return statement', function (): void {
    expect(mutateCode(RemoveEarlyReturn::class, <<<'CODE'
        <?php

        class Foo
        {
            function foo()
            {
                if ($a > $b) {
                    return true;
                }
                return false;
            }
        }
        CODE
    ))->toBe(<<<'CODE'
        <?php
        
        class Foo
        {
            function foo()
            {
                if ($a > $b) {
                    
                }
                return false;
            }
        }
        CODE
    );
});

it('does not remove a single return', function (): void {
    mutateCode(RemoveEarlyReturn::class, <<<'CODE'
        <?php

        class Foo
        {
            function foo()
            {
                return true;
            }
        }
        CODE
    );
})->expectExceptionMessage('No mutation performed');

it('handles return statements', function (): void {
    expect(RemoveEarlyReturn::nodesToHandle())->toBe([Return_::class]);
});

it('removes an early return followed by other statements before the next return', function (): void {
    expect(mutateCode(RemoveEarlyReturn::class, <<<'CODE'
        <?php

        class Foo
        {
            function foo()
            {
                if ($a > $b) {
                    return true;
                }
                $a = $b;
                return false;
            }
        }
        CODE
    ))->toBe(<<<'CODE'
        <?php
        
        class Foo
        {
            function foo()
            {
                if ($a > $b) {
                    
                }
                $a = $b;
                return false;
            }
        }
        CODE
    );
});

it('does not remove a return followed by statements but no other return', function (): void {
    mutateCode(RemoveEarlyReturn::class, <<<'CODE'
        <?php

        class Foo
        {
            function foo()
            {
                if ($a > $b) {
                    return true;
                }
                $a = $b;
            }
        }
        CODE
    );
})->expectExceptionMessage('No mutation performed');

it('does not remove a return outside a class method', function (): void {
    mutateCode(RemoveEarlyReturn::class, <<<'CODE'
        <?php

        function foo()
        {
            if ($a > $b) {
                return true;
            }
            return false;
        }
        CODE
    );
})->expectExceptionMessage('No mutation performed');

it('takes only a return with another return after it for an early return', function (): void {
    $stmts = NodeTraverserFactory::create()->traverse((array) PhpParserFactory::make()->parse(<<<'CODE'
        <?php

        class Foo
        {
            function foo()
            {
                if ($a > $b) {
                    return true;
                }
                return false;
            }
        }
        CODE));

    expect(array_map(
        RemoveEarlyReturn::can(...),
        (new NodeFinder)->findInstanceOf($stmts, Return_::class),
    ))->toBe([true, false]);
});

it('finds the return it is given by identity, not by an equal return', function (): void {
    $early = new Return_(new ConstFetch(new Name('true')));
    $middle = new Return_(new ConstFetch(new Name('false')));
    $last = new Return_(new ConstFetch(new Name('true')));
    $method = new ClassMethod('foo', ['stmts' => [$early, $middle, $last]]);
    foreach ([$early, $middle, $last] as $return) {
        $return->setAttribute('parent', $method);
    }

    expect($early == $last)->toBeTrue()
        ->and(RemoveEarlyReturn::can($last))->toBeFalse();
});

it('fails on a parent that is neither a node nor null', function (): void {
    $return = new Return_;
    $return->setAttribute('parent', false);

    RemoveEarlyReturn::can($return);
})->throws(Error::class, 'Call to a member function getAttribute() on false');
