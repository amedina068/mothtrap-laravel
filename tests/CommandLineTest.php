<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Mothtrap\Laravel\Integrations\CommandLine;
use Mothtrap\Scrubber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class CommandLineTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function lines(): iterable
    {
        yield 'a value after "="' => ['artisan sync --password=hunter2 --force', 'artisan sync --password=[Filtered] --force'];
        yield 'a value after a space' => ['artisan sync --token hunter2 --force', 'artisan sync --token [Filtered] --force'];
        yield 'single quotes' => ["artisan sync --token='hunter2 two' --page=2", 'artisan sync --token=[Filtered] --page=2'];
        yield 'double quotes' => ['artisan sync --token "hunter2 \\" two" --page=2', 'artisan sync --token [Filtered] --page=2'];
        yield 'quotes around the option' => ["'php' 'artisan' '--api-key=hunter2 two' '--page=2'", "'php' 'artisan' '--api-key=[Filtered]' '--page=2'"];
        yield 'quotes around the option and around the value' => ["'php' '--password' 'hunter2 two' 'x'", "'php' '--password' [Filtered] 'x'"];
        yield 'a quote in a quoted value' => ["artisan sync --token='hunter2'\\''two' x", 'artisan sync --token=[Filtered] x'];
        yield 'a quote in a quoted option' => ["'--token=hunter2'\"'\"'two' x", "'--token=[Filtered]' x"];
        yield 'an escaped space' => ['artisan sync --token=hunter2\\ two x', 'artisan sync --token=[Filtered] x'];
        yield 'a quote with no end' => ["artisan sync --token='hunter2 two", 'artisan sync --token=[Filtered]'];
        yield 'a quote in the middle' => ['artisan sync --token=hunter2"two three" x', 'artisan sync --token=[Filtered] x'];
        yield 'a command in quotes' => ["The command \"mysql --password=hunter2\" failed.\nExit code: \"1\"", "The command \"mysql --password=[Filtered]\" failed.\nExit code: \"1\""];
        yield 'an option in the value of another option' => ['artisan run --command="x --password=hunter2 y"', 'artisan run --command="x --password=[Filtered] y"'];
        yield 'two values' => ['a --token=hunter2 --secret hunter2 --token hunter2', 'a --token=[Filtered] --secret [Filtered] --token [Filtered]'];
        yield 'the word of the app' => ['artisan sync --iban=hunter2', 'artisan sync --iban=[Filtered]'];
        yield 'an option with no value' => ['artisan sync --token --force', 'artisan sync --token --force'];
        yield 'an option at the end' => ['artisan sync --token', 'artisan sync --token'];
        yield 'no value after "="' => ['artisan sync --token= --force', 'artisan sync --token= --force'];
        yield 'other options' => ['artisan sync --page=2 --name "Ana B" -- x', 'artisan sync --page=2 --name "Ana B" -- x'];
    }

    #[DataProvider('lines')]
    public function test_it_filters_the_values_of_sensitive_options(string $line, string $expected): void
    {
        self::assertSame($expected, (new CommandLine(new Scrubber(['iban'])))->filter($line));
    }

    public function test_it_reads_the_command_line_of_a_process(): void
    {
        foreach (["it's hunter2", 'hunter2 "x" \\', "hunter2\nnext", '$hunter2 `x`'] as $secret) {
            foreach ([['--password=' . $secret], ['--password', $secret]] as $arguments) {
                $line = (new Process(['mysqldump', ...$arguments, 'shop']))->getCommandLine();
                $filtered = (new CommandLine(new Scrubber()))->filter($line);

                self::assertStringContainsString('hunter2', $line);
                self::assertStringNotContainsString('hunter2', $filtered);
                self::assertStringContainsString("'shop'", $filtered);
            }
        }
    }
}
