<?php

declare(strict_types=1);

use Pest\Mutate\Support\StreamWrapper;

it('gives a child started with a file descriptor a working stdin', function (): void {
    $warnings = [];
    set_error_handler(function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });
    StreamWrapper::start(__FILE__, __FILE__);

    try {
        $process = proc_open(
            [PHP_BINARY, '-r', 'echo strlen((string) stream_get_contents(STDIN));'],
            [0 => ['file', DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', 'r'], 1 => ['pipe', 'w']],
            $pipes,
        );
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exitCode = proc_close($process);
    } finally {
        StreamWrapper::disable();
        restore_error_handler();
    }

    expect($warnings)->toBe([])
        ->and($output)->toBe('0')
        ->and($exitCode)->toBe(0);
});
