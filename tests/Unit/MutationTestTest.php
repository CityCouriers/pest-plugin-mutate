<?php

declare(strict_types=1);

use Pest\Mutate\Mutation;
use Pest\Mutate\MutationTest;
use Pest\Mutate\Mutators\Equality\EqualToIdentical;
use Pest\Mutate\Repositories\TelemetryRepository;
use Pest\Mutate\Support\Configuration\Configuration;
use Pest\Mutate\Support\MutationTestResult;
use Pest\Support\Container;
use Symfony\Component\Finder\SplFileInfo;

/**
 * Runs a mutant child that executes $code instead of the tests, so it writes no report, and
 * returns the finished MutationTest. Ported from UAMS-Web/patches-pest-plugin-mutate tests/crash.php.
 */
function finishedMutationTest(string $code): MutationTest
{
    $telemetry = new TelemetryRepository;
    $telemetry->initialTestSuiteDuration(3.9);
    Container::getInstance()->add(TelemetryRepository::class, $telemetry);

    $child = (string) tempnam(sys_get_temp_dir(), 'pest-mutate-child-');
    file_put_contents($child, '<?php '.$code);

    $test = new MutationTest(new Mutation(
        file: new SplFileInfo(__FILE__, '', basename(__FILE__)),
        id: 'id',
        mutator: EqualToIdentical::class,
        startLine: 1,
        endLine: 1,
        diff: '',
        modifiedSourcePath: __FILE__,
    ));

    try {
        $test->start(
            [(string) realpath(__FILE__) => [1 => ['\Tests\ExampleTest::test_it']]],
            new Configuration(false, [], [], [], [], false, 1, false, null, false, false, false, null, false, false),
            [PHP_BINARY, $child],
        );

        while (! $test->hasFinished()) {
            usleep(10_000);
        }
    } finally {
        unlink($child);
    }

    return $test;
}

it('scores a child that crashed after printing a failed test as killed', function (): void {
    $test = finishedMutationTest('echo "  \033[90mTests:\033[39m    \033[31;1m1 failed\033[39;22m, 122 pending\n"; exit(1);');

    expect($test->result())->toBe(MutationTestResult::Tested)
        ->and($test->failureBeforeTests())->toBeNull();
});

it('scores a child that failed before any test as killed and keeps its first line', function (): void {
    $test = finishedMutationTest('echo "\n  \033[41;1m DatasetMissing \033[49;22m\n\n  The test expects 1 argument.\n"; exit(1);');

    expect($test->result())->toBe(MutationTestResult::Tested)
        ->and($test->failureBeforeTests())->toBe('DatasetMissing');
});

it('refuses a child that exited 0 without running a test', function (): void {
    finishedMutationTest('exit(0);');
})->throws(RuntimeException::class, 'did not report any executed tests');
