<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests\Fixtures;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use PDOException;
use RuntimeException;

/**
 * A provider of an app that logs a line or fails in register(). The variable
 * EARLY has the case.
 */
final class EarlyProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->make('config')->set('logging.default', 'stack');
        $this->app->make('config')->set('logging.channels.stack', ['driver' => 'stack', 'channels' => ['single', 'mothtrap']]);
        $this->app->make('config')->set('logging.channels.single', ['driver' => 'single', 'path' => 'php://stdout']);
        $this->app->make('config')->set('logging.channels.mothtrap', ['driver' => 'mothtrap', 'level' => 'warning']);
        $case = $_SERVER['EARLY'];
        if ($case === 'log') {
            Log::info('below the level');
            Log::error('early line');
        }
        if ($case === 'log and report') {
            $error = new RuntimeException('early exception');
            Log::error('early exception', ['exception' => $error]);
            throw $error;
        }
        if ($case === 'throw') {
            throw new QueryException('mysql', 'select * from users where email = ?', ['secret' . '-value'], new PDOException('early exception'));
        }
        if ($case === 'fatal') {
            // PHP cannot declare a function two times.
            eval('function twice() {} function twice() {}');
        }
        // The app sets the release after the first log line.
        $this->app->make('config')->set('mothtrap.release', 'late@1.0.0');
    }
}
