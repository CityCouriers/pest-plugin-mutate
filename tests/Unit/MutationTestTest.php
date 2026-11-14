<?php

declare(strict_types=1);

use Pest\Mutate\Event\Events\Test\Outcome\Tested;
use Pest\Mutate\Event\Events\Test\Outcome\TestedSubscriber;
use Pest\Mutate\Event\Events\Test\Outcome\Timeout;
use Pest\Mutate\Event\Events\Test\Outcome\TimeoutSubscriber;
use Pest\Mutate\Event\Events\Test\Outcome\Untested;
use Pest\Mutate\Event\Events\Test\Outcome\UntestedSubscriber;
use Pest\Mutate\Event\Facade;
use Pest\Mutate\Mutation;
use Pest\Mutate\MutationTest;
use Pest\Mutate\Mutators\Equality\EqualToIdentical;
use Pest\Mutate\Repositories\TelemetryRepository;
use Pest\Mutate\Support\Configuration\Configuration;
use Pest\Mutate\Support\MutationTestResult;
use Pest\Support\Container;
use Symfony\Component\Finder\SplFileInfo;

const ONE_TEST_REPORT = '<?xml version="1.0"?><testsuites><testsuite name="t" tests="1"><testcase name="test_it"/></testsuite></testsuites>';

/**
 * The command of a mutant child that runs $code. The code travels as base64 in an argument, not as a
 * script file: a mutant of MutationTest::start() that drops leading arguments would otherwise leave a
 * file path first, and cmd.exe on Windows opens a document it cannot run in an "Open with" window.
 *
 * @return list<string>
 */
function childCommand(string $code): array
{
    return [PHP_BINARY, '-r', 'eval(base64_decode($argv[1]));', '--', base64_encode($code)];
}

/**
 * Runs a mutant child that executes $code instead of the tests, after writing $report (if any) as its
 * JUnit report, and returns the finished MutationTest. The outcome events it emitted and the warnings
 * raised while it finished are collected in $events and $warnings; $ini settings apply only while it
 * finishes. Extends the crash cases ported from UAMS-Web/patches-pest-plugin-mutate tests/crash.php.
 *
 * @param  list<string>  $events
 * @param  list<string>  $warnings
 * @param  array<string, string>  $ini
 */
function finishedMutationTest(string $code, ?string $report = null, float $initialDuration = 3.9, array &$events = [], array &$warnings = [], array $ini = []): MutationTest
{
    static $subscribed = false;
    if (! $subscribed) {
        Facade::instance()->registerSubscribers(
            new class implements TestedSubscriber
            {
                public function notify(Tested $event): void
                {
                    $GLOBALS['mutation_test_events'][] = 'tested';
                }
            },
            new class implements UntestedSubscriber
            {
                public function notify(Untested $event): void
                {
                    $GLOBALS['mutation_test_events'][] = 'untested';
                }
            },
            new class implements TimeoutSubscriber
            {
                public function notify(Timeout $event): void
                {
                    $GLOBALS['mutation_test_events'][] = 'timeout';
                }
            },
        );
        $subscribed = true;
    }
    $GLOBALS['mutation_test_events'] = [];

    $telemetry = new TelemetryRepository;
    $telemetry->initialTestSuiteDuration($initialDuration);
    Container::getInstance()->add(TelemetryRepository::class, $telemetry);

    $writeReport = $report === null ? '' : 'foreach ($argv as $argument) { if (str_starts_with($argument, "--log-junit=")) { file_put_contents(substr($argument, 12), '.var_export($report, true).'); } } ';

    $test = new MutationTest(new Mutation(
        file: new SplFileInfo(__FILE__, '', basename(__FILE__)),
        id: 'id',
        mutator: EqualToIdentical::class,
        startLine: 1,
        endLine: 1,
        diff: '',
        modifiedSourcePath: __FILE__,
    ));

    set_error_handler(function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    try {
        $test->start(
            [(string) realpath(__FILE__) => [1 => ['\Tests\ExampleTest::test_it']]],
            new Configuration(false, [], [], [], [], false, 1, false, null, false, false, false, null, false, false),
            childCommand($writeReport.$code),
        );

        $previous = [];
        foreach ($ini as $name => $value) {
            $previous[$name] = (string) ini_set($name, $value);
        }

        try {
            while (! $test->hasFinished()) {
                usleep(10_000);
            }
        } finally {
            foreach ($previous as $name => $value) {
                ini_set($name, $value);
            }
        }
    } finally {
        restore_error_handler();
        $events = $GLOBALS['mutation_test_events'];
    }

    return $test;
}

it('names no file after the executable of a mutant child', function (): void {
    expect(array_filter(array_slice(childCommand('exit(0);'), 1), file_exists(...)))->toBe([]);
});

function reportPath(MutationTest $test): string
{
    return (fn (): string => $this->reportPath)->call($test);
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

it('names the exit code of a child that failed before any test without printing anything', function (): void {
    expect(finishedMutationTest('exit(3);')->failureBeforeTests())->toBe('exit 3');
});

it('names the exit code of a child that failed before any test when its output cannot be cleaned', function (): void {
    $test = finishedMutationTest('echo "\033[41;1m DatasetMissing \033[49;22m\n"; exit(3);', ini: ['pcre.backtrack_limit' => '0']);

    expect($test->result())->toBe(MutationTestResult::Tested)
        ->and($test->failureBeforeTests())->toBe('exit 3');
});

it('refuses a child that exited 0 without running a test, with its exit code and output', function (string $report): void {
    try {
        finishedMutationTest('echo "out"; fwrite(STDERR, "err"); exit(0);', $report);
        $message = null;
    } catch (RuntimeException $exception) {
        $message = $exception->getMessage();
    }

    expect($message)->toBe('Mutation test process did not report any executed tests (exit 0).'.PHP_EOL.'outerr');
})->with([
    'no report' => '',
    'a report without a test' => '<?xml version="1.0"?><testsuites><testsuite name="t" tests="0"/></testsuites>',
    'a report that is not XML' => '<testsuites><testcase',
]);

it('reads a report that is not XML without a warning', function (): void {
    $warnings = [];
    $events = [];

    try {
        finishedMutationTest('exit(0);', '<testsuites><testcase', events: $events, warnings: $warnings);
    } catch (RuntimeException) {
    }

    expect($warnings)->toBe([]);
});

it('refuses a child that removed its report', function (): void {
    finishedMutationTest('foreach ($argv as $argument) { if (str_starts_with($argument, "--log-junit=")) { unlink(substr($argument, 12)); } } exit(0);');
})->throws(RuntimeException::class, 'did not report any executed tests');

it('scores a child that ran a test and passed as escaped', function (): void {
    $events = [];
    $warnings = [];
    $test = finishedMutationTest('exit(0);', ONE_TEST_REPORT, events: $events, warnings: $warnings);

    expect($test->result())->toBe(MutationTestResult::Untested)
        ->and($test->failureBeforeTests())->toBeNull()
        ->and($test->duration())->toBeGreaterThan(0.0)
        ->and(file_exists(reportPath($test)))->toBeFalse()
        ->and($events)->toBe(['untested'])
        ->and($warnings)->toBe([]);
});

it('scores a child that ran a test and failed as killed', function (): void {
    $events = [];
    $test = finishedMutationTest('exit(1);', ONE_TEST_REPORT, events: $events);

    expect($test->result())->toBe(MutationTestResult::Tested)
        ->and($test->failureBeforeTests())->toBeNull()
        ->and($test->duration())->toBeGreaterThan(0.0)
        ->and(file_exists(reportPath($test)))->toBeFalse()
        ->and($events)->toBe(['tested']);
});

it('scores a child that outran its time limit as timed out', function (): void {
    $events = [];
    $warnings = [];
    $test = finishedMutationTest('sleep(20);', initialDuration: 0.0, events: $events, warnings: $warnings);

    expect($test->result())->toBe(MutationTestResult::Timeout)
        ->and($test->duration())->toBeGreaterThan(0.0)
        ->and(file_exists(reportPath($test)))->toBeFalse()
        ->and($events)->toBe(['timeout'])
        ->and($warnings)->toBe([]);
});
