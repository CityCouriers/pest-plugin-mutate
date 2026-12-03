<?php

declare(strict_types=1);

use Pest\Mutate\Support\MutationJournal;

it('appends each entry as one JSON line', function (): void {
    $path = newJournalPath();

    try {
        withMutationJournal($path, function (): void {
            MutationJournal::write(['event' => 'generated', 'id' => 'a1', 'file' => 'C:\src/Fóo.php', 'start_line' => 3]);
            MutationJournal::write(['event' => 'result', 'id' => 'a1', 'exit_code' => null, 'duration' => 0.25]);
        });

        expect(file_get_contents($path))->toBe(
            '{"event":"generated","id":"a1","file":"C:\\\\src/Fóo.php","start_line":3}'."\n"
            .'{"event":"result","id":"a1","exit_code":null,"duration":0.25}'."\n"
        );
    } finally {
        if (file_exists($path)) {
            unlink($path);
        }
    }
});

it('writes nothing when the journal is not named', function (?string $value): void {
    expect(withMutationJournal($value, fn () => MutationJournal::write(['event' => 'generated'])))->toBeNull();
})->with([
    'unset' => [null],
    'empty' => [''],
]);

it('refuses an entry that cannot be encoded, without writing it', function (): void {
    $path = newJournalPath();

    try {
        withMutationJournal($path, fn () => MutationJournal::write(['file' => "\xB1"]));
    } finally {
        expect(file_exists($path))->toBeFalse();
    }
})->throws(JsonException::class);

it('stops the run with the reason when an entry cannot be appended', function (string $path): void {
    try {
        withMutationJournal($path, fn () => MutationJournal::write(['event' => 'generated']));
        $message = null;
    } catch (RuntimeException $exception) {
        $message = $exception->getMessage();
    }

    expect($message)->toStartWith('Cannot append to the mutation journal '.$path.': file_put_contents(');
})->with([
    'a directory' => [sys_get_temp_dir()],
    'a missing parent' => [newJournalPath().DIRECTORY_SEPARATOR.'journal.jsonl'],
]);

it('keeps the warning of a failed append from the test runner and restores its handler', function (): void {
    $warnings = [];
    set_error_handler(function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    try {
        error_clear_last();

        try {
            withMutationJournal(sys_get_temp_dir(), fn () => MutationJournal::write(['event' => 'generated']));
        } catch (RuntimeException) {
        }

        trigger_error('after the journal', E_USER_WARNING);
    } finally {
        restore_error_handler();
    }

    // PHP's own handler did not see the warning either.
    expect($warnings)->toBe(['after the journal'])
        ->and(error_get_last())->toBeNull();
});

it('writes to a journal whose name is "0"', function (): void {
    $directory = newJournalPath();
    mkdir($directory);
    $previous = (string) getcwd();
    chdir($directory);

    try {
        withMutationJournal('0', fn () => MutationJournal::write(['event' => 'generated']));
        $written = file_exists('0') ? file_get_contents('0') : null;
    } finally {
        if (file_exists('0')) {
            unlink('0');
        }
        chdir($previous);
        rmdir($directory);
    }

    expect($written)->toBe('{"event":"generated"}'."\n");
});

it('reads the summary of a mutant child from its last Tests line', function (string $stdout, ?string $summary): void {
    expect(MutationJournal::summary($stdout))->toBe($summary);
})->with([
    'plain' => ["\n  Tests:    1 failed, 2 passed (3 assertions)\n  Duration: 0.10s\n", '1 failed, 2 passed (3 assertions)'],
    'coloured' => ["  \e[90mTests:\e[39m    \e[31;1m1 failed\e[39;22m, 122 pending  \n", '1 failed, 122 pending'],
    'after a diff that holds Tests lines' => ["  -     Tests:    3 failed\n       Tests:    376 passed (1309 assertions)\n\n  Tests:    1 failed, 12 passed (40 assertions)\n  Duration: 1.00s\n", '1 failed, 12 passed (40 assertions)'],
    'windows line ends' => ["  Tests:    1 failed\r\n  Duration: 0.10s\r\n", '1 failed'],
    'no test' => ["\n  DatasetMissing\n\n  The test expects 1 argument.\n", null],
    'an empty Tests line' => ["  Tests:   \n", null],
    'empty' => ['', null],
]);

it('reads no summary when the output cannot be cleaned', function (): void {
    $previous = (string) ini_set('pcre.backtrack_limit', '0');

    try {
        $summary = MutationJournal::summary("  \e[90mTests:\e[39m    1 failed\n");
    } finally {
        ini_set('pcre.backtrack_limit', $previous);
    }

    expect($summary)->toBeNull();
});
