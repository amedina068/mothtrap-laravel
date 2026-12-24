<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Mothtrap\Laravel\Integrations\BladeFrames;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * The frames of the event: the files that start the app, and compiled views.
 */
final class FramesTest extends TestCase
{
    private const VIEWS = __DIR__ . '/Fixtures/views';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('view.paths', [self::VIEWS]);
    }

    /**
     * @return list<array<mixed>>
     */
    private function framesOf(RuntimeException $error): array
    {
        $this->client()->captureException($error);

        return $this->onlyEvent()['exceptions'][0]['frames'];
    }

    private static function errorAt(string $file, int $line): RuntimeException
    {
        $error = new RuntimeException('x');
        (new \ReflectionProperty(\Exception::class, 'file'))->setValue($error, $file);
        (new \ReflectionProperty(\Exception::class, 'line'))->setValue($error, $line);

        return $error;
    }

    public function test_an_error_in_a_view_has_the_blade_file_and_its_line(): void
    {
        Route::get('/orders', static fn() => view('order', ['orders' => [], 'missing' => []]));
        $this->get('/orders')->assertStatus(500);

        $event = $this->onlyEvent();
        $path = realpath(self::VIEWS) . '/order.blade.php';
        // The ViewException of Laravel, and the PHP warning as its cause.
        self::assertCount(2, $event['exceptions']);
        foreach ($event['exceptions'] as $exception) {
            $frame = $exception['frames'][0];
            self::assertSame($path, $frame['abs_path']);
            self::assertSame(29, $frame['line']);
            self::assertStringContainsString("{{ \$missing['total'] }}", $frame['context']['line']);
            self::assertArrayNotHasKey('function', $frame);
        }
        self::assertStringNotContainsString('storage/framework/views', (string) json_encode(array_column($event['exceptions'][1]['frames'], 'file')));
    }

    public function test_an_error_in_a_part_has_the_frame_of_each_view(): void
    {
        Route::get('/orders', static fn() => view('order', ['orders' => [], 'part' => new class {
            public function __toString(): string
            {
                throw new RuntimeException('no text');
            }
        }]));
        $this->get('/orders')->assertStatus(500);

        $exceptions = $this->onlyEvent()['exceptions'];
        $places = [];
        foreach ($exceptions[count($exceptions) - 1]['frames'] as $frame) {
            if (str_ends_with($frame['file'], '.blade.php')) {
                $places[] = basename($frame['file']) . ':' . ($frame['line'] ?? '?');
            }
        }
        self::assertSame(['part.blade.php:1', 'order.blade.php:25'], $places);
    }

    public function test_a_line_of_a_compiled_view_gives_its_blade_line_or_no_line(): void
    {
        $blade = (string) file_get_contents(self::VIEWS . '/order.blade.php');
        $compiled = Blade::compileString($blade);
        $lines = explode("\n", $compiled);
        // Each text is on one line of the compiled view and on one Blade line.
        foreach ([
            '$heading' => 8,
            '$intro' => 9,
            '$total = 0;' => 11,
            '$limit = 10;' => 12,
            'foreach($__currentLoopData' => 15,
            '$order->id' => 16,
            '$order->customer->name' => 17,
            '$order->paid' => 18,
            '$order->note' => 19,
            '$part' => 25,
            '$slotText' => 27,
            "\$missing['total']" => 29,
        ] as $text => $expected) {
            $found = array_keys(array_filter($lines, static fn(string $line): bool => str_contains($line, $text)));
            self::assertNotSame([], $found, $text);
            self::assertSame($expected, BladeFrames::line($compiled, $found[0] + 1, $blade), $text);
        }
        // The same line two times: the package does not know which one ran.
        $footers = array_keys(array_filter($lines, static fn(string $line): bool => str_contains($line, '$footer')));
        self::assertSame([null, null], array_map(static fn(int $index): ?int => BladeFrames::line($compiled, $index + 1, $blade), $footers));

        // No variable of a compiled line is on another Blade line.
        $bladeLines = explode("\n", $blade);
        foreach ($lines as $index => $line) {
            $number = BladeFrames::line($compiled, $index + 1, $blade);
            if ($number !== null && preg_match_all('~\$(?!__|component|attributes|loop)\w+~', $line, $match) > 0) {
                foreach ($match[0] as $variable) {
                    self::assertStringContainsString($variable, $bladeLines[$number - 1]);
                }
            }
        }
    }

    public function test_a_source_line_of_a_view_in_the_stack_of_a_log_line_is_scrubbed(): void
    {
        // The Blade line has the word password and a value.
        $view = $this->app->make('blade.compiler');
        $path = (string) realpath(self::VIEWS . '/secret.blade.php');
        $view->compile($path);
        Log::error('In a view', ['e' => self::errorAt($view->getCompiledPath($path), 1)]);

        $frame = $this->onlyEvent()['stacktrace']['frames'][0];
        self::assertSame([$path, 1], [$frame['abs_path'], $frame['line']]);
        self::assertStringContainsString('connect', $frame['context']['line']);
        self::assertStringNotContainsString('hunter2', (string) json_encode($frame));
    }

    /**
     * @return iterable<string, array{string, string, int|null}>
     */
    public static function hardLines(): iterable
    {
        yield 'a tag on several lines' => ["<div>\n<x-card\n    :title=\"\$r->bad()\"\n    :label=\"\$r->ok() . ' items of ' . \$order->name\"\n/>\n</div>", '$r->bad()', null];
        yield 'the same tag on one line and on two lines' => ["<x-card\n :title=\"\$r->bad()\" />\n<x-card :title=\"\$r->bad()\" />", '$r->bad()', null];
        yield 'a tag with more words on another line' => ["<x-card\n :title=\"\$r->bad()\" />\n<x-card :title=\"\$r->bad()\" label=\"x\" />", '$r->bad()', null];
        yield 'two tags' => ["<x-card :title=\"\$r->ok()\" />\n<x-card :title=\"\$r->bad()\" />", '$r->bad()', 2];
        yield 'a directive of the app and the same call' => ["@money(\$total)\n{{ number_format(\$total, 2) }}", 'number_format', null];
        yield 'a directive of the app and a similar line' => ["@money(\$total)\n<b>{{ number_format(\$total, 2) }}</b>", 'number_format', null];
        yield 'a directive of the app with the name of its property' => ["@owner(\$order)\n<p>{{ \$order }}</p>\n{{ \$order }}", '->owner', 1];
        yield 'the same expression two times' => ["@if (false)\n{{ \$r->bad() }}\n@endif\n{{ \$r->bad() }}", '$r->bad()', null];
        yield 'an expression on two lines' => ["@if (! \$r->ok() ||\n    \$r->bad())\nx\n@endif", '$r->bad()', 2];
        yield 'an include' => ["<p>\n@include('part', ['value' => \$r->bad()])\n</p>", '$r->bad()', 2];
        yield 'a directive with an added if' => ["<p>\n@unless(\$r->bad())\n@endunless", '$r->bad()', 2];
    }

    #[DataProvider('hardLines')]
    public function test_no_line_is_better_than_a_wrong_line(string $blade, string $text, ?int $expected): void
    {
        Blade::directive('money', static fn(string $value): string => "<?php echo number_format({$value}, 2); ?>");
        Blade::directive('owner', static fn(string $value): string => "<?php echo e({$value}->owner); ?>");
        $compiled = Blade::compileString($blade);
        $found = array_keys(array_filter(explode("\n", $compiled), static fn(string $line): bool => str_contains($line, $text)));

        self::assertNotSame([], $found);
        self::assertSame($expected, BladeFrames::line($compiled, $found[0] + 1, $blade));
    }

    public function test_a_frame_with_no_line_tells_it_and_shows_the_compiled_line(): void
    {
        $view = $this->app->make('blade.compiler');
        $path = (string) realpath(self::VIEWS . '/order.blade.php');
        $view->compile($path);
        $compiled = $view->getCompiledPath($path);
        $line = (int) array_key_first(array_filter((array) file($compiled), static fn(mixed $text): bool => str_contains((string) $text, '$footer'))) + 1;

        $frame = $this->framesOf(self::errorAt($compiled, $line))[0];

        self::assertSame($path, $frame['abs_path']);
        self::assertArrayNotHasKey('line', $frame);
        self::assertStringContainsString('does not know the line', $frame['context']['pre'][0]);
        self::assertStringContainsString('$footer', $frame['context']['line']);
    }

    public function test_a_view_cannot_name_another_file(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'mothtrap');
        file_put_contents($path, "<?php /**PATH /etc/passwd ENDPATH**/ ?>\n{{ \$value }}\n");
        $view = $this->app->make('blade.compiler');
        $view->compile($path);
        $compiled = $view->getCompiledPath($path);
        try {
            self::assertSame($path, $this->framesOf(self::errorAt($compiled, 2))[0]['abs_path']);
        } finally {
            unlink($path);
            unlink($compiled);
        }
    }

    public function test_a_file_with_a_hash_name_that_is_no_view_stays(): void
    {
        $file = sys_get_temp_dir() . '/' . md5('mothtrap') . '.php';
        file_put_contents($file, "<?php\n// no view\n");
        try {
            $frame = $this->framesOf(self::errorAt($file, 2))[0];
        } finally {
            unlink($file);
        }

        self::assertSame($file, $frame['abs_path']);
        self::assertSame(2, $frame['line']);
    }

    public function test_the_sdk_sends_in_app_only_for_a_rule_of_the_app(): void
    {
        // The server knows the files that start an app (protocol, sections 10 and 14).
        foreach (['artisan', 'public/index.php', 'public/frankenphp-worker.php', 'app/Order.php'] as $file) {
            self::assertArrayNotHasKey('in_app', $this->framesOf(self::errorAt(base_path($file), 7))[0]);
            $this->transport->batches = [];
        }
    }
}
