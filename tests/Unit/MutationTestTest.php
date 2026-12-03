<?php

declare(strict_types=1);

use Pest\Mutate\Event\Events\Test\Outcome\Tested;
use Pest\Mutate\Event\Events\Test\Outcome\TestedSubscriber;
use Pest\Mutate\Event\Events\Test\Outcome\Timeout;
use Pest\Mutate\Event\Events\Test\Outcome\TimeoutSubscriber;
use Pest\Mutate\Event\Events\Test\Outcome\Uncovered;
use Pest\Mutate\Event\Events\Test\Outcome\UncoveredSubscriber;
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
use Symfony\Component\Process\Process;

const ONE_TEST_REPORT = '<?xml version="1.0"?><testsuites><testsuite name="t" tests="1"><testcase name="test_it"/></testsuite></testsuites>';

/**
 * A JUnit report as PHPUnit writes it for a failed test, a test that threw, and a passed test.
 */
const FAILED_TESTS_REPORT = '<?xml version="1.0"?><testsuites><testsuite name="t" tests="3" errors="1" failures="1">'
    .'<testcase name="test_fails"><failure type="PHPUnit\Framework\ExpectationFailedException">Failed asserting that 1 is identical to 2.</failure></testcase>'
    .'<testcase name="test_throws"><error type="RuntimeException">RuntimeException: boom</error></testcase>'
    .'<testcase name="test_passes"/></testsuite></testsuites>';

/**
 * The environment variables MutationTest::start() sets for a mutant child.
 */
const CHILD_ENVIRONMENT = ['PEST_MUTATION_TESTING', 'PEST_MUTATION_FILE', 'PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN', 'LARAVEL_PARALLEL_TESTING'];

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
 * Records every outcome event emitted from now on in $GLOBALS['mutation_test_events'].
 */
function recordOutcomeEvents(): void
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
            new class implements UncoveredSubscriber
            {
                public function notify(Uncovered $event): void
                {
                    $GLOBALS['mutation_test_events'][] = 'uncovered';
                }
            },
        );
        $subscribed = true;
    }
    $GLOBALS['mutation_test_events'] = [];
}

/**
 * The test of a mutation of lines $startLine to $endLine of this file, not started yet.
 */
function mutationTestOfThisFile(int $startLine = 1, int $endLine = 1, string $modifiedSourcePath = __FILE__): MutationTest
{
    return new MutationTest(new Mutation(
        file: new SplFileInfo(__FILE__, '', basename(__FILE__)),
        id: 'id',
        mutator: EqualToIdentical::class,
        startLine: $startLine,
        endLine: $endLine,
        diff: '',
        modifiedSourcePath: $modifiedSourcePath,
    ));
}

function runConfiguration(): Configuration
{
    return new Configuration(false, [], [], [], [], false, 1, false, null, false, false, false, null, false, false);
}

function useInitialTestSuiteDuration(float $seconds): void
{
    $telemetry = new TelemetryRepository;
    $telemetry->initialTestSuiteDuration($seconds);
    Container::getInstance()->add(TelemetryRepository::class, $telemetry);
}

/**
 * Starts a mutant child of line 1 of this file that runs $code instead of the tests, after writing
 * $report (if any) as its JUnit report. $timeLimit, if given, replaces the child's time limit once it
 * has started.
 */
function startedMutationTest(string $code, ?string $report = null, float $initialDuration = 3.9, ?float $timeLimit = null): MutationTest
{
    useInitialTestSuiteDuration($initialDuration);

    $writeReport = $report === null ? '' : 'foreach ($argv as $argument) { if (str_starts_with($argument, "--log-junit=")) { file_put_contents(substr($argument, 12), '.var_export($report, true).'); } } ';

    $test = mutationTestOfThisFile();
    $test->start(
        [(string) realpath(__FILE__) => [1 => ['\Tests\ExampleTest::test_it']]],
        runConfiguration(),
        childCommand($writeReport.$code),
    );

    if ($timeLimit !== null) {
        processOf($test)->setTimeout($timeLimit);
    }

    return $test;
}

/**
 * Runs a mutant child that executes $code instead of the tests, after writing $report (if any) as its
 * JUnit report, and returns the finished MutationTest. The outcome events it emitted and the warnings
 * raised while it finished are collected in $events and $warnings; $ini settings apply only while it
 * finishes, and $timeLimit as in startedMutationTest(). Extends the crash cases ported from
 * UAMS-Web/patches-pest-plugin-mutate tests/crash.php.
 *
 * @param  list<string>  $events
 * @param  list<string>  $warnings
 * @param  array<string, string>  $ini
 */
function finishedMutationTest(string $code, ?string $report = null, float $initialDuration = 3.9, array &$events = [], array &$warnings = [], array $ini = [], ?float $timeLimit = null): MutationTest
{
    recordOutcomeEvents();

    set_error_handler(function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    try {
        $test = startedMutationTest($code, $report, $initialDuration, $timeLimit);

        $previous = [];
        foreach ($ini as $name => $value) {
            $previous[$name] = (string) ini_set($name, $value);
        }

        try {
            waitUntilFinished($test);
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

/**
 * The command of a mutant child that records, as JSON in $capture, the arguments it got after its
 * own command and the CHILD_ENVIRONMENT it saw. It exits 1 without a report, so it is scored like a
 * child that failed before any test.
 *
 * @return list<string>
 */
function capturingChildCommand(string $capture): array
{
    return childCommand('file_put_contents('.var_export($capture, true).', json_encode(['
        .'"arguments" => array_slice($argv, 2), '
        .'"environment" => array_map(getenv(...), array_combine('.var_export(CHILD_ENVIRONMENT, true).', '.var_export(CHILD_ENVIRONMENT, true).')), '
        .'])); exit(1);');
}

/**
 * What a capturing child records in $capture, read once it is done.
 *
 * @return array{arguments: list<string>, environment: array<string, string|false>}
 */
function capturedByChild(string $capture): array
{
    /** @var array{arguments: list<string>, environment: array<string, string|false>} */
    return json_decode((string) file_get_contents($capture), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * Starts the mutant child of a mutation of lines $startLine to $endLine of this file, which the tests
 * $coveredLines lists per line cover, with the run's $arguments after the child's own command, under
 * an initial run of 10 seconds. Returns what start() returned, the time limit the child got, and what
 * the child received.
 *
 * @param  array<int, list<string>>  $coveredLines
 * @param  list<string>  $arguments
 * @return array{started: bool, timeout: float|null, arguments: list<string>, environment: array<string, string|false>}
 */
function childReceives(array $coveredLines, array $arguments = [], ?int $processId = null, int $startLine = 1, int $endLine = 1, ?string $capture = null): array
{
    $capture ??= (string) tempnam(sys_get_temp_dir(), 'pest-mutate-child-');

    try {
        useInitialTestSuiteDuration(10.0);
        $test = mutationTestOfThisFile($startLine, $endLine, 'mutated-source.php');

        $started = $test->start([(string) realpath(__FILE__) => $coveredLines], runConfiguration(), [...capturingChildCommand($capture), ...$arguments], $processId);
        $timeout = processOf($test)->getTimeout();

        waitUntilFinished($test);

        return ['started' => $started, 'timeout' => $timeout, ...capturedByChild($capture)];
    } finally {
        if (file_exists($capture)) {
            unlink($capture);
        }
    }
}

/**
 * The CHILD_ENVIRONMENT a child started with no environment of its own inherits from this process.
 *
 * @return array<string, string|false>
 */
function inheritedEnvironment(): array
{
    $capture = (string) tempnam(sys_get_temp_dir(), 'pest-mutate-child-');

    try {
        (new Process(capturingChildCommand($capture)))->run();

        return capturedByChild($capture)['environment'];
    } finally {
        unlink($capture);
    }
}

/**
 * Waits until $test reports its child finished. A child that had exited before a look must be found
 * finished by that look, so a MutationTest that keeps reporting it running fails here at once instead
 * of looping until the mutation run's time limit.
 */
function waitUntilFinished(MutationTest $test): void
{
    while (true) {
        $exited = ! processOf($test)->isRunning();

        if ($test->hasFinished()) {
            return;
        }

        if ($exited) {
            throw new RuntimeException('The child had exited, but hasFinished() still reports it running.');
        }

        usleep(10_000);
    }
}

function processOf(MutationTest $test): Process
{
    return (fn (): Process => $this->process)->call($test);
}

function reportPath(MutationTest $test): string
{
    return (fn (): string => $this->reportPath)->call($test);
}

/**
 * The message of the exception $callback throws, or null when it throws none.
 */
function thrownMessage(Closure $callback): ?string
{
    try {
        $callback();
    } catch (Throwable $exception) {
        return $exception->getMessage();
    }

    return null;
}

/**
 * Runs $callback with a new mutation journal, and returns what it returned and the entries it
 * journaled, one decoded JSON object per line.
 *
 * @return array{0: mixed, 1: list<array<string, mixed>>}
 */
function journaled(Closure $callback): array
{
    $path = newJournalPath();

    try {
        $value = withMutationJournal($path, $callback);
        $lines = file_exists($path) ? (array) file($path, FILE_IGNORE_NEW_LINES) : [];

        return [$value, array_map(static fn (string $line): array => (array) json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines)];
    } finally {
        if (file_exists($path)) {
            unlink($path);
        }
    }
}

/**
 * A filter of one test of the class `Cls` whose `--filter=` argument, after the command `--bail`, makes
 * a command line of $length characters as MutationTest::childFilter() counts it: each argument plus 3.
 */
function filterOfCommandLength(int $length): string
{
    return 'Cls::(.*)'.str_repeat('x', $length - strlen('--bail') - 3 - strlen('--filter=Cls::(.*)') - 3);
}

it('names no file after the executable of a mutant child', function (): void {
    expect(array_filter(array_slice(childCommand('exit(0);'), 1), file_exists(...)))->toBe([]);
});

it('keeps the filter of a Windows child whose command line fits cmd.exe', function (): void {
    $filter = filterOfCommandLength(7167);

    expect(MutationTest::childFilter([$filter], ['--bail'], true))->toBe($filter);
});

it('widens to its class the filter of a Windows child whose command line is one character too long', function (): void {
    expect(MutationTest::childFilter([filterOfCommandLength(7168)], ['--bail'], true))->toBe('Cls::');
});

it('keeps the filter of a child on another system however long its command line', function (): void {
    $filter = filterOfCommandLength(10_000);

    expect(MutationTest::childFilter([$filter], ['--bail'], false))->toBe($filter);
});

it('widens to their classes the filter of tests whose names do not compile', function (): void {
    expect(MutationTest::childFilter(['FirstTest::(.*)it keeps (', 'FirstTest::(.*)test_two', 'SecondTest::(.*)test_three'], ['--bail'], false))
        ->toBe('FirstTest::|SecondTest::');
});

it('checks whether a filter compiles without a warning', function (): void {
    error_clear_last();

    MutationTest::childFilter(['FirstTest::(.*)it keeps ('], [], false);

    expect(error_get_last())->toBeNull();
});

it('keeps a filter that compiles, even if matching some text would exhaust the backtracking limit', function (): void {
    $filter = 'Cls::(.*)x|(?:\w*\s*)*\d';

    expect(MutationTest::childFilter([$filter], [], false))->toBe($filter);
});

it('refuses a Windows child whose covering classes alone make too long a command line', function (?string $mutant, string $named): void {
    $filters = array_map(static fn (int $class): string => sprintf('Class%05dTest::(.*)test_it', $class), range(1, 1000));

    $message = thrownMessage(fn (): string => $mutant === null
        ? MutationTest::childFilter($filters, [], true)
        : MutationTest::childFilter($filters, [], true, $mutant));

    expect($message)->toBe('Cannot test the mutant at '.$named.' on Windows: its 1000 covering tests, even named by class, '
        .'make a command line of about 17011 characters, and cmd.exe accepts at most 8191. Scoring it would report a '
        .'kill without running a test. See uams-statamic#2578.');
})->with([
    'a named mutant' => ['src/Example.php:3', 'src/Example.php:3'],
    'an unnamed mutant' => [null, ''],
]);

it('refuses a child whose covering classes alone make a filter that PCRE cannot compile', function (): void {
    $filters = array_map(static fn (int $class): string => sprintf('Class%05dTest::(.*)test_it', $class), range(1, 5000));

    $message = thrownMessage(fn (): string => MutationTest::childFilter($filters, [], false, 'src/Example.php:3'));

    expect($message)->toBe('Cannot test the mutant at src/Example.php:3: its 5000 covering tests, even named by class, make a '
        .'filter of 84999 characters that PCRE cannot compile. Scoring it would report a kill without running a test. '
        .'See uams-statamic#3114.');
});

it('gives a mutant child the initial run plus a fifth of it, at least 5 seconds more', function (float $initialDuration, bool $widened, int $limit): void {
    expect(MutationTest::childTimeout($initialDuration, $widened))->toBe($limit);
})->with([
    'a short run' => [10.0, false, 15],
    'a long run' => [100.0, false, 120],
    'a run of a fraction of a second' => [12.5, false, 17],
    'a short widened run' => [1.0, true, 6],
    'a long widened run' => [100.0, true, 300],
]);

it('restates the initial run as the serial work of its processes', function (float $initialDuration, int $processes, float $serial): void {
    expect(MutationTest::serialBasis($initialDuration, $processes))->toBe($serial);
})->with([
    'a serial run' => [10.0, 1, 10.0],
    'a run on 4 processes' => [10.0, 4, 40.0],
    'a run that names no process' => [10.0, 0, 10.0],
]);

it('lasts from the clock\'s reading when its child starts to its reading when the child is found finished', function (float $started, float $finished): void {
    // Placed before the other tests of a child, so a mutant of duration() is killed in a fraction
    // of its child's time limit.
    $GLOBALS['mutationClock'] = [$started];

    try {
        $test = startedMutationTest('exit(1);', ONE_TEST_REPORT);
        processOf($test)->wait();
        $GLOBALS['mutationClock'] = [$finished];
        waitUntilFinished($test);
    } finally {
        unset($GLOBALS['mutationClock']);
    }

    expect($test->duration())->toBe(5.0);
})->with([
    'started at the clock\'s origin' => [0.0, 5.0],
    'found finished at the clock\'s origin' => [-5.0, 0.0],
]);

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

it('parses a report that holds only "0" as XML', function (): void {
    libxml_clear_errors();

    try {
        finishedMutationTest('exit(1);', '0');
        $parsed = libxml_get_last_error() !== false;
    } finally {
        libxml_clear_errors();
    }

    expect($parsed)->toBeTrue();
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
    [$test, $entries] = journaled(function () use (&$events, &$warnings): MutationTest {
        // The time limit of a child is tested on its own; a short one here keeps this test, which
        // covers most of hasFinished(), from taking most of a mutant child's own time limit. The
        // child colours its Tests line, as Pest does, so the summary has to drop the colours.
        return finishedMutationTest('echo "  \e[90mTests:\e[39m    1 pending\n"; sleep(6);', events: $events, warnings: $warnings, timeLimit: 2.0);
    });

    expect($test->result())->toBe(MutationTestResult::Timeout)
        ->and($test->duration())->toBeGreaterThan(0.0)
        ->and(file_exists(reportPath($test)))->toBeFalse()
        ->and($events)->toBe(['timeout'])
        ->and($warnings)->toBe([])
        ->and($entries[1] ?? null)->toBe([
            'event' => 'result',
            'id' => 'id',
            'status' => 'timeout',
            'exit_code' => null,
            'patterns' => 1,
            'filter' => 'tests',
            'duration' => round($test->duration(), 3),
            'failed_tests' => null,
            'summary' => '1 pending',
        ]);
});

it('reports a child that has exited as finished at the first look', function (): void {
    $test = startedMutationTest('exit(1);', ONE_TEST_REPORT);
    processOf($test)->wait();

    expect($test->hasFinished())->toBeTrue()
        ->and($test->result())->toBe(MutationTestResult::Tested);
});

it('scores a mutant that no test covers as uncovered, without starting a child', function (): void {
    recordOutcomeEvents();
    $test = mutationTestOfThisFile(2, 3);

    $started = $test->start(
        [(string) realpath(__FILE__) => [1 => ['\Tests\ExampleTest::test_it'], 2 => ['not a test id'], 4 => ['\Tests\ExampleTest::test_it']]],
        runConfiguration(),
        childCommand('exit(1);'),
    );

    expect($started)->toBeFalse()
        ->and($test->result())->toBe(MutationTestResult::Uncovered)
        ->and($GLOBALS['mutation_test_events'])->toBe(['uncovered']);
});

it('starts the child of a covered mutant under the time limit of its covering tests', function (): void {
    $received = childReceives([1 => ['\Tests\ExampleTest::test_it']]);

    expect($received['started'])->toBeTrue()
        ->and($received['timeout'])->toBe(15.0);
});

it('names each test that covers a line of the mutant once in the filter of its child', function (): void {
    $received = childReceives([
        1 => ['not a test id', '\Tests\Unit\FirstTest::__pest_evaluable_it_reads__a_file', 'P\Tests\SecondTest::test_two'],
        2 => ['\Tests\Unit\FirstTest::__pest_evaluable_it_reads__a_file', '\Tests\ThirdTest::test_three with data set #1'],
        3 => ['\Tests\FourthTest::test_four'],
    ], startLine: 1, endLine: 2);

    expect($received['arguments'][1])->toBe('--filter=FirstTest::(.*)it.reads.{1,2}a.file|SecondTest::(.*)test_two|ThirdTest::(.*)test_three with data set ');
});

it('passes the run\'s own arguments to the mutant child, without coverage, filter and parallel runner options', function (): void {
    $received = childReceives([1 => ['\Tests\ExampleTest::test_it']], [
        '--coverage-clover=coverage.xml', 'kept-1',
        '--filter', 'RunFilter', 'kept-2', '--filter=RunFilter', 'kept-3',
        '--max-batch-size', '5', 'kept-4', '--max-batch-size=5',
        '--max-processes', '2', '--max-processes=2',
        '--passthru-php', 'php', '--passthru-php=php',
        '--processes', '2', '--processes=2',
        '--runner', 'WrapperRunner', '--runner=WrapperRunner',
        '--shard-test-distribution', 'round-robin', '--shard-test-distribution=round-robin',
        '--shard-test-distribution-seed', '1', '--shard-test-distribution-seed=1',
        '--tmp-dir', 'tmp', '--tmp-dir=tmp', 'kept-5',
        '--functional', 'kept-6', '--no-test-tokens', 'kept-7', '--verbose', 'kept-8',
        '-m', '2', 'kept-9', '-m2', 'kept-10', '--tmp-directory=kept',
    ]);

    expect(array_slice($received['arguments'], 0, -1))->toBe([
        'kept-1', 'kept-2', 'kept-3', 'kept-4', 'kept-5', 'kept-6', 'kept-7', 'kept-8', 'kept-9', 'kept-10', '--tmp-directory=kept',
        '--bail', '--filter=ExampleTest::(.*)test_it',
    ])->and($received['arguments'][array_key_last($received['arguments'])])->toStartWith('--log-junit=');
});

it('refuses a run argument that is not a string', function (): void {
    useInitialTestSuiteDuration(10.0);
    $test = mutationTestOfThisFile();

    expect(fn (): bool => $test->start([(string) realpath(__FILE__) => [1 => ['\Tests\ExampleTest::test_it']]], runConfiguration(), [...childCommand('exit(1);'), true]))
        ->toThrow(TypeError::class);
});

it('tells the mutant child which file the mutation replaces and where its mutated source is', function (): void {
    $environment = childReceives([1 => ['\Tests\ExampleTest::test_it']])['environment'];

    expect($environment['PEST_MUTATION_TESTING'])->toBe(realpath(__FILE__))
        ->and($environment['PEST_MUTATION_FILE'])->toBe('mutated-source.php');
});

it('starts the mutant child of a parallel run as a worker of that run', function (int $processId): void {
    $environment = childReceives([1 => ['\Tests\ExampleTest::test_it']], processId: $processId)['environment'];

    expect($environment['PARATEST'])->toBe('1')
        ->and($environment['TEST_TOKEN'])->toBe((string) $processId)
        ->and($environment['UNIQUE_TEST_TOKEN'])->toMatch('/^'.$processId.'_[0-9a-f]{13}$/')
        ->and($environment['LARAVEL_PARALLEL_TESTING'])->toBe('1');
})->with([
    'worker 3' => 3,
    'worker 0' => 0,
]);

it('hands the process of a worker\'s child every variable it sets as a string', function (): void {
    useInitialTestSuiteDuration(10.0);
    $test = mutationTestOfThisFile();
    $test->start([(string) realpath(__FILE__) => [1 => ['\Tests\ExampleTest::test_it']]], runConfiguration(), childCommand('exit(1);'), 3);

    try {
        expect(array_filter(processOf($test)->getEnv(), static fn (mixed $value): bool => ! is_string($value)))->toBe([]);
    } finally {
        waitUntilFinished($test);
    }
});

it('starts the mutant child of a serial run with the parallel variables it inherits', function (): void {
    $parallel = array_flip(['PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN', 'LARAVEL_PARALLEL_TESTING']);

    expect(array_intersect_key(childReceives([1 => ['\Tests\ExampleTest::test_it']])['environment'], $parallel))
        ->toBe(array_intersect_key(inheritedEnvironment(), $parallel));
});

it('widens to its class the filter of a test whose name does not compile, under the longer time limit', function (): void {
    $received = childReceives([1 => ['\Tests\ExampleTest::it keeps (']]);

    expect($received['arguments'][1])->toBe('--filter=ExampleTest::')
        ->and($received['timeout'])->toBe(30.0);
});

it('counts the whole command line of a Windows child against the limit of cmd.exe', function (): void {
    $capture = (string) tempnam(sys_get_temp_dir(), 'pest-mutate-child-');
    $beforeName = array_sum(array_map(
        static fn (string $argument): int => strlen($argument) + 3,
        [...capturingChildCommand($capture), '--bail'],
    )) + strlen('--filter=ExampleTest::(.*)') + 3;
    $name = str_repeat('x', 7168 - $beforeName);

    $received = childReceives([1 => ['\Tests\ExampleTest::'.$name]], capture: $capture);

    expect($received['arguments'][1])->toBe(DIRECTORY_SEPARATOR === '\\' ? '--filter=ExampleTest::' : '--filter=ExampleTest::(.*)'.$name);
});

it('names the mutant it cannot test by its file and first line', function (): void {
    useInitialTestSuiteDuration(10.0);
    $test = mutationTestOfThisFile(7, 7);
    $tests = array_map(static fn (int $class): string => sprintf('\Tests\Class%05dTest::test_it', $class), range(1, 5000));

    $message = thrownMessage(fn (): bool => $test->start([(string) realpath(__FILE__) => [7 => $tests]], runConfiguration(), childCommand('exit(1);')));

    expect($message)->toStartWith('Cannot test the mutant at '.realpath(__FILE__).':7'.(DIRECTORY_SEPARATOR === '\\' ? ' on Windows: ' : ': '));
});

it('refuses to start a mutant child when it cannot create the child\'s report', function (): void {
    // Here, with a temporary directory, the child starts. This also runs the report's creation in this
    // process, so a mutation run, which picks the tests that cover a mutant, picks this test for it.
    $started = childReceives([1 => ['\Tests\ExampleTest::test_it']])['started'];

    // In a PHP whose temporary directory does not exist, tempnam() fails. src/Autoload.php starts the
    // stream wrapper, as in a consumer, so a mutation run of this file tests its mutant there too.
    $code = 'require "vendor/autoload.php"; require "src/Autoload.php"; '
        .'$test = new Pest\Mutate\MutationTest(new Pest\Mutate\Mutation('
        .'file: new Symfony\Component\Finder\SplFileInfo('.var_export(__FILE__, true).', "", "MutationTestTest.php"), '
        .'id: "id", mutator: Pest\Mutate\Mutators\Equality\EqualToIdentical::class, startLine: 1, endLine: 1, diff: "", '
        .'modifiedSourcePath: '.var_export(__FILE__, true).')); '
        .'try { '
        .'$test->start('.var_export([(string) realpath(__FILE__) => [1 => ['\Tests\ExampleTest::test_it']]], true).', '
        .'new Pest\Mutate\Support\Configuration\Configuration(false, [], [], [], [], false, 1, false, null, false, false, false, null, false, false), []); '
        .'echo "started"; '
        .'} catch (Throwable $exception) { echo $exception::class, ": ", $exception->getMessage(); }';
    $process = new Process(
        [PHP_BINARY, '-d', 'sys_temp_dir='.__DIR__.DIRECTORY_SEPARATOR.'no-such-directory', '-d', 'display_errors=stderr', ...array_slice(childCommand($code), 1)],
        dirname(__DIR__, 2),
    );

    $process->run();

    expect($started)->toBeTrue()
        ->and($process->getOutput())->toBe('RuntimeException: Cannot create mutation test report');
});

it('lasts no time before its child starts', function (): void {
    expect(mutationTestOfThisFile()->duration())->toBe(0.0);
});

it('lasts no time while its child runs', function (): void {
    expect(startedMutationTest('sleep(20);')->duration())->toBe(0.0);
});

it('lasts from the start of its child until it is found finished', function (): void {
    expect(finishedMutationTest('usleep(200_000); exit(1);', ONE_TEST_REPORT)->duration())
        ->toBeGreaterThanOrEqual(0.2)
        ->toBeLessThan(60.0);
});

it('reads its result in the last run by its id', function (): void {
    $test = mutationTestOfThisFile();

    expect($test->lastRunResult(['other' => 'tested', 'id' => 'untested']))->toBe(MutationTestResult::Untested)
        ->and($test->lastRunResult(['other' => 'tested']))->toBe(MutationTestResult::None);
});

it('stops its running child and removes the child\'s report when it is dropped', function (): void {
    $test = startedMutationTest('sleep(20);');
    $process = processOf($test);
    $report = reportPath($test);

    unset($test);

    expect($process->isRunning())->toBeFalse()
        ->and(file_exists($report))->toBeFalse();
});

it('kills at once a running child that ignores the request to stop when it is dropped', function (): void {
    $ready = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('pest-mutate-ready-', true);

    try {
        $test = startedMutationTest('pcntl_signal(SIGTERM, SIG_IGN); touch('.var_export($ready, true).'); sleep(20);');
        $process = processOf($test);
        $deadline = microtime(true) + 10;
        while (! file_exists($ready) && microtime(true) < $deadline) {
            usleep(10_000);
        }
        $ignoring = file_exists($ready);

        $dropped = microtime(true);
        unset($test);
        $stopped = microtime(true) - $dropped;

        expect($ignoring)->toBeTrue()
            ->and($process->isRunning())->toBeFalse()
            ->and($stopped)->toBeLessThan(0.5);
    } finally {
        if (file_exists($ready)) {
            unlink($ready);
        }
    }
})->skip(DIRECTORY_SEPARATOR === '\\' || ! function_exists('pcntl_signal'), 'Only a POSIX child can ignore a request to stop.');

it('journals each mutation it is made for', function (): void {
    [, $entries] = journaled(fn (): MutationTest => mutationTestOfThisFile(2, 3));

    expect($entries)->toBe([[
        'event' => 'generated',
        'id' => 'id',
        'file' => realpath(__FILE__),
        'mutator' => EqualToIdentical::class,
        'start_line' => 2,
        'end_line' => 3,
    ]]);
});

it('journals a mutation of a file it cannot resolve with an empty path', function (): void {
    [, $entries] = journaled(fn (): MutationTest => new MutationTest(new Mutation(
        file: new SplFileInfo(__DIR__.DIRECTORY_SEPARATOR.'no-such-file.php', '', 'no-such-file.php'),
        id: 'id',
        mutator: EqualToIdentical::class,
        startLine: 1,
        endLine: 1,
        diff: '',
        modifiedSourcePath: __FILE__,
    )));

    expect($entries[0]['file'] ?? null)->toBe('');
});

it('stops the run when it cannot journal a mutation', function (): void {
    expect(fn (): mixed => withMutationJournal(sys_get_temp_dir(), fn (): MutationTest => mutationTestOfThisFile()))
        ->toThrow(RuntimeException::class, 'Cannot append to the mutation journal');
});

it('journals a mutant that no test covers as uncovered, without a child', function (): void {
    [, $entries] = journaled(function (): void {
        mutationTestOfThisFile()->start([(string) realpath(__FILE__) => [1 => ['not a test id']]], runConfiguration(), childCommand('exit(1);'));
    });

    expect($entries)->toHaveCount(2)
        ->and($entries[1])->toBe([
            'event' => 'result',
            'id' => 'id',
            'status' => 'uncovered',
            'exit_code' => null,
            'patterns' => 0,
            'filter' => 'none',
            'duration' => 0,
            'failed_tests' => null,
            'summary' => null,
        ]);
});

it('journals a child that failed tests with its exit code, the failed tests its report lists and the summary Pest printed', function (): void {
    // A failed assertion's diff prints an earlier Tests line, and the child's error output a later one.
    [$test, $entries] = journaled(fn (): MutationTest => finishedMutationTest('echo "       Tests:    3 passed\n  Tests:    2 failed, 1 passed (3 assertions)\n"; fwrite(STDERR, "  Tests:    9 passed\n"); exit(1);', FAILED_TESTS_REPORT));

    expect($entries)->toHaveCount(2)
        ->and($entries[1])->toBe([
            'event' => 'result',
            'id' => 'id',
            'status' => 'tested',
            'exit_code' => 1,
            'patterns' => 1,
            'filter' => 'tests',
            'duration' => round($test->duration(), 3),
            'failed_tests' => 2,
            'summary' => '2 failed, 1 passed (3 assertions)',
        ]);
});

it('journals no failed test for a child whose report lists none, whatever it prints after Pest\'s summary', function (): void {
    // Pest prints what a hook echoed after its own summary.
    [, $entries] = journaled(fn (): MutationTest => finishedMutationTest('echo "  Tests:    1 passed (1 assertions)\n\n  INFO  note\n  Tests:    1 failed\n"; exit(1);', ONE_TEST_REPORT));

    expect($entries[1]['status'] ?? null)->toBe('tested')
        ->and($entries[1]['failed_tests'] ?? 'missing')->toBe(0)
        ->and($entries[1]['summary'] ?? null)->toBe('1 failed');
});

it('journals no count of failed tests for a child that failed without a report', function (): void {
    [, $entries] = journaled(fn (): MutationTest => finishedMutationTest('echo "  Tests:    1 failed\n"; exit(255);'));

    expect($entries[1]['status'] ?? null)->toBe('tested')
        ->and(array_key_exists('failed_tests', $entries[1]))->toBeTrue()
        ->and($entries[1]['failed_tests'])->toBeNull();
});

it('journals a child that ran a test and passed with its exit code', function (): void {
    [$test, $entries] = journaled(fn (): MutationTest => finishedMutationTest('exit(0);', ONE_TEST_REPORT));

    expect($entries)->toHaveCount(2)
        ->and($entries[1])->toBe([
            'event' => 'result',
            'id' => 'id',
            'status' => 'untested',
            'exit_code' => 0,
            'patterns' => 1,
            'filter' => 'tests',
            'duration' => round($test->duration(), 3),
            'failed_tests' => 0,
            'summary' => null,
        ]);
});

it('journals how many tests a widened filter stands for', function (): void {
    [, $entries] = journaled(fn (): array => childReceives([
        1 => ['\Tests\ExampleTest::it keeps (', '\Tests\OtherTest::test_two'],
        2 => ['\Tests\OtherTest::test_two'],
    ], endLine: 2));

    expect($entries)->toHaveCount(2)
        ->and(array_diff_key($entries[1], ['duration' => true]))->toBe([
            'event' => 'result',
            'id' => 'id',
            'status' => 'tested',
            'exit_code' => 1,
            'patterns' => 2,
            'filter' => 'classes',
            'failed_tests' => null,
            'summary' => null,
        ]);
});

it('journals no result for a child it refuses', function (): void {
    [, $entries] = journaled(function (): void {
        try {
            finishedMutationTest('exit(0);');
        } catch (RuntimeException) {
        }
    });

    expect(array_column($entries, 'event'))->toBe(['generated']);
});
