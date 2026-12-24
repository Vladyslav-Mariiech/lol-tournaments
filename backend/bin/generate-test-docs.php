#!/usr/bin/env php
<?php

declare(strict_types=1);

$projectDir = dirname(__DIR__);
$tmpFile = sys_get_temp_dir() . '/phpunit-testdox.txt';
$outFile = $projectDir . '/docs/TESTS.md';

$cmd = sprintf(
    'php %s --testdox-text %s',
    escapeshellarg($projectDir . '/bin/phpunit'),
    escapeshellarg($tmpFile)
);

passthru($cmd, $exitCode);
if ($exitCode !== 0 || !is_file($tmpFile)) {
    exit($exitCode ?: 1);
}

$rawLines = file($tmpFile, FILE_IGNORE_NEW_LINES) ?: [];
@unlink($tmpFile);

$body = [];
$suitesCount = 0;
$passedCount = 0;
$failedCount = 0;

foreach ($rawLines as $line) {
    if (trim($line) === '') {
        continue;
    }

    if (str_starts_with($line, ' [x] ')) {
        $passedCount++;
        $body[] = '- ✅ ' . substr($line, 5);
    } elseif (str_starts_with($line, ' [ ] ')) {
        $failedCount++;
        $body[] = '- ❌ ' . substr($line, 5);
    } elseif (!str_starts_with($line, ' ')) {
        $suitesCount++;
        if ($body !== []) {
            $body[] = '';
        }
        $body[] = '## ' . trim($line);
        $body[] = '';
    }
}

$total = $passedCount + $failedCount;
$header = [
    '# Спецификация автотестов Backend (PHPUnit)',
    '',
    sprintf(
        '> Модулей: **%d** | Проверок: **%d** (успешно: **%d**, с ошибками: **%d**)',
        $suitesCount,
        $total,
        $passedCount,
        $failedCount
    ),
    '> Обновить документ: `make test-doc` | Запустить в консоли: `make test` | Покрытие кода: `make cov`',
    '',
    '---',
    '',
];

file_put_contents($outFile, implode("\n", [...$header, ...$body, '']));
echo "\nДокументация обновлена: backend/docs/TESTS.md\n";
