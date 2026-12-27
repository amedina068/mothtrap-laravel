<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Illuminate\Support\Facades\Artisan;
use Mothtrap\Laravel\Tests\Support\ReferenceServer;
use Mothtrap\Laravel\Tests\Support\Schema;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProviderExternal;

final class DeployCommandTest extends TestCase
{
    private const SHA = 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678';

    private ?string $dir = null;

    protected function setUp(): void
    {
        putenv('MOTHTRAP_COMMIT');
        putenv('MOTHTRAP_REPOSITORY');
        parent::setUp();
    }

    protected function tearDown(): void
    {
        putenv('MOTHTRAP_COMMIT');
        putenv('MOTHTRAP_REPOSITORY');
        if ($this->dir !== null) {
            self::removeTree($this->dir);
        }
        parent::tearDown();
    }

    private static function removeTree(string $path): void
    {
        if (is_file($path)) {
            unlink($path);

            return;
        }
        if (! is_dir($path)) {
            return;
        }
        foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
            self::removeTree($path . '/' . $entry);
        }
        rmdir($path);
    }

    /**
     * Makes a fixture checkout and uses it as the base path of the app.
     *
     * @param  array<string, string>  $files  Paths under .git and their contents.
     */
    private function checkout(array $files): void
    {
        $this->dir = sys_get_temp_dir() . '/mothtrap-deploy-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/.git/refs/heads', 0777, true);
        foreach ($files as $path => $content) {
            file_put_contents($this->dir . '/.git/' . $path, $content);
        }
        $this->app->setBasePath($this->dir);
    }

    /**
     * Makes a folder with no .git folder and uses it as the base path.
     */
    private function noCheckout(): void
    {
        $this->dir = sys_get_temp_dir() . '/mothtrap-deploy-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->app->setBasePath($this->dir);
    }

    /**
     * @return array<string, mixed>
     */
    private function sentDeploy(): array
    {
        self::assertCount(1, $this->transport->batches);
        $batch = $this->transport->batches[0];
        Schema::assertValidDeployBatch($batch);
        self::assertCount(1, $batch['items']);
        self::assertSame('deploy', $batch['items'][0]['type']);
        self::assertSame('mothtrap.php.laravel', $batch['sdk']['name']);

        return $batch['items'][0]['data'];
    }

    public function test_a_loose_ref_and_an_ssh_origin_give_the_commit(): void
    {
        $this->checkout([
            'HEAD' => "ref: refs/heads/main\n",
            'refs/heads/main' => self::SHA . "\n",
            'config' => "[remote \"origin\"]\n\turl = git@github.com:acme/shop.git\n",
        ]);

        $this->artisan('mothtrap:deploy')
            ->expectsOutput('Mothtrap accepted the deploy of shop@1.0.0 to testing, commit a1b2c3d of acme/shop.')
            ->assertExitCode(0);

        self::assertSame([
            'release' => 'shop@1.0.0',
            'environment' => 'testing',
            'commit' => ['sha' => self::SHA, 'repository' => 'acme/shop'],
        ], $this->sentDeploy());
    }

    public function test_a_packed_ref_and_an_https_origin_give_the_commit(): void
    {
        $this->checkout([
            'HEAD' => "ref: refs/heads/main\n",
            'packed-refs' => "# pack-refs with: peeled fully-peeled sorted\n" . self::SHA . " refs/heads/main\n",
            'config' => "[remote \"origin\"]\n\turl = https://github.com/acme/shop.git\n",
        ]);

        $this->artisan('mothtrap:deploy')->assertExitCode(0);

        self::assertSame(['sha' => self::SHA, 'repository' => 'acme/shop'], $this->sentDeploy()['commit']);
    }

    public function test_a_detached_head_gives_its_commit(): void
    {
        $this->checkout(['HEAD' => self::SHA . "\n"]);

        $this->artisan('mothtrap:deploy')
            ->expectsOutput('Mothtrap accepted the deploy of shop@1.0.0 to testing, commit a1b2c3d.')
            ->assertExitCode(0);

        self::assertSame(['sha' => self::SHA], $this->sentDeploy()['commit']);
    }

    public function test_no_git_folder_and_no_variable_sends_no_commit_and_succeeds(): void
    {
        $this->noCheckout();

        $this->artisan('mothtrap:deploy')
            ->expectsOutput('Mothtrap accepted the deploy of shop@1.0.0 to testing, with no commit.')
            ->assertExitCode(0);

        self::assertSame(['release' => 'shop@1.0.0', 'environment' => 'testing'], $this->sentDeploy());
    }

    public function test_the_environment_variables_win_over_git(): void
    {
        $this->checkout([
            'HEAD' => self::SHA . "\n",
            'config' => "[remote \"origin\"]\n\turl = git@github.com:acme/shop.git\n",
        ]);
        putenv('MOTHTRAP_COMMIT=ffffffffffffffffffffffffffffffffffffffff');
        putenv('MOTHTRAP_REPOSITORY=acme/env');

        $this->artisan('mothtrap:deploy')->assertExitCode(0);

        self::assertSame(['sha' => 'ffffffffffffffffffffffffffffffffffffffff', 'repository' => 'acme/env'], $this->sentDeploy()['commit']);
    }

    public function test_the_options_win_over_the_environment_and_git(): void
    {
        $this->checkout([
            'HEAD' => self::SHA . "\n",
            'config' => "[remote \"origin\"]\n\turl = git@github.com:acme/shop.git\n",
        ]);
        putenv('MOTHTRAP_COMMIT=ffffffffffffffffffffffffffffffffffffffff');
        putenv('MOTHTRAP_REPOSITORY=acme/env');

        $this->artisan('mothtrap:deploy', [
            '--commit' => '0123456789abcdef0123456789abcdef01234567',
            '--repository' => 'acme/option',
            '--environment' => 'staging',
            '--release' => 'shop@2.0.0',
            '--name' => 'forge #123',
            '--url' => 'https://forge.example.com/deployments/123',
        ])
            ->expectsOutput('Mothtrap accepted the deploy of shop@2.0.0 to staging, commit 0123456 of acme/option.')
            ->assertExitCode(0);

        self::assertSame([
            'release' => 'shop@2.0.0',
            'environment' => 'staging',
            'commit' => ['sha' => '0123456789abcdef0123456789abcdef01234567', 'repository' => 'acme/option'],
            'name' => 'forge #123',
            'url' => 'https://forge.example.com/deployments/123',
        ], $this->sentDeploy());
    }

    public function test_a_repository_with_no_commit_is_left_out(): void
    {
        $this->noCheckout();

        $this->artisan('mothtrap:deploy', ['--repository' => 'acme/shop'])
            ->expectsOutput('Mothtrap accepted the deploy of shop@1.0.0 to testing, with no commit.')
            ->assertExitCode(0);

        self::assertArrayNotHasKey('commit', $this->sentDeploy());
    }

    public function test_a_bad_sha_is_refused_locally(): void
    {
        $this->noCheckout();

        $this->artisan('mothtrap:deploy', ['--commit' => 'HEAD'])
            ->expectsOutputToContain('The deploy is not valid. The commit SHA "head" is not valid.')
            ->assertExitCode(1);

        self::assertSame([], $this->transport->batches);
    }

    public function test_a_repository_url_is_refused_locally(): void
    {
        $this->noCheckout();

        $this->artisan('mothtrap:deploy', ['--commit' => self::SHA, '--repository' => 'https://github.com/acme/shop'])
            ->expectsOutputToContain('Write it as owner/name')
            ->assertExitCode(1);

        self::assertSame([], $this->transport->batches);
    }

    protected function browserKey($app): void
    {
        $this->override($app, ['mothtrap.key' => 'mtp_fedcba9876543210fedcba9876543210']);
    }

    #[DefineEnvironment('browserKey')]
    public function test_a_browser_key_is_refused_locally(): void
    {
        $this->noCheckout();

        $this->artisan('mothtrap:deploy')
            ->expectsOutputToContain('The key is a browser key (mtp_ or rbp_).')
            ->assertExitCode(1);

        self::assertSame([], $this->transport->batches);
    }

    protected function noKey($app): void
    {
        $this->override($app, ['mothtrap.key' => null]);
    }

    #[DefineEnvironment('noKey')]
    public function test_no_server_key_does_not_stop_the_deploy_script(): void
    {
        $this->artisan('mothtrap:deploy')
            ->expectsOutput('MOTHTRAP_KEY is empty, so the command sent no deploy.')
            ->assertExitCode(0);

        self::assertSame([], $this->transport->batches);
    }

    protected function noUrl($app): void
    {
        $this->override($app, ['mothtrap.url' => null]);
    }

    #[DefineEnvironment('noUrl')]
    public function test_no_url_does_not_stop_the_deploy_script(): void
    {
        $this->artisan('mothtrap:deploy')
            ->expectsOutput('MOTHTRAP_URL is empty, so the command sent no deploy.')
            ->assertExitCode(0);

        self::assertSame([], $this->transport->batches);
    }

    protected function disabled($app): void
    {
        $this->override($app, ['mothtrap.enabled' => false]);
    }

    #[DefineEnvironment('disabled')]
    public function test_a_turned_off_sdk_sends_no_deploy(): void
    {
        foreach ([[], ['--strict' => true]] as $options) {
            $exitCode = Artisan::call('mothtrap:deploy', $options);
            self::assertSame([0, "MOTHTRAP_ENABLED is false, so the command sent no deploy.\n"], [$exitCode, str_replace(PHP_EOL, "\n", Artisan::output())]);
        }

        self::assertSame([], $this->transport->batches);
    }

    protected function noRelease($app): void
    {
        $this->override($app, ['mothtrap.release' => null]);
    }

    #[DefineEnvironment('noRelease')]
    public function test_no_release_fails_with_a_clear_message(): void
    {
        $this->noCheckout();

        $this->artisan('mothtrap:deploy')
            ->expectsOutput('The deploy has no release. Set MOTHTRAP_RELEASE, or give --release.')
            ->assertExitCode(1);
    }

    protected function appEnvOnly($app): void
    {
        $this->override($app, ['mothtrap.environment' => null, 'app.env' => 'qa']);
    }

    #[DefineEnvironment('appEnvOnly')]
    public function test_the_environment_falls_back_to_app_env(): void
    {
        $this->noCheckout();

        $this->artisan('mothtrap:deploy')->assertExitCode(0);

        self::assertSame('qa', $this->sentDeploy()['environment']);
    }

    protected function oldServer($app): void
    {
        ReferenceServer::url();
        ReferenceServer::reset();
        ReferenceServer::configure(['supportedTypes' => ['event'], 'protocolVersion' => '1.1']);
        $this->override($app, ['mothtrap.url' => ReferenceServer::url(), 'mothtrap.key' => ReferenceServer::SERVER_KEY], true);
    }

    #[DefineEnvironment('oldServer')]
    public function test_a_server_of_protocol_1_1_refuses_the_deploy_with_a_clear_message(): void
    {
        $this->noCheckout();

        $this->artisan('mothtrap:deploy')
            ->expectsOutput('Mothtrap did not record this deploy. The release of your app is not affected.')
            ->expectsOutput('Cause: The server does not accept deploy items. Deploys need Mothtrap server v0.6.0 or later (protocol 1.2). The server has protocol 1.1.')
            ->expectsOutput('The exit code is 0, so the deploy script continues. Use --strict to stop it.')
            ->assertExitCode(0);
        $this->artisan('mothtrap:deploy', ['--strict' => true])->assertExitCode(1);

        self::assertCount(2, ReferenceServer::requests());
    }

    protected function noServer($app): void
    {
        $this->override($app, ['mothtrap.url' => 'http://127.0.0.1:1'], true);
    }

    #[DefineEnvironment('noServer')]
    public function test_a_server_that_does_not_answer_does_not_stop_the_deploy_script(): void
    {
        $this->noCheckout();

        $this->artisan('mothtrap:deploy')
            ->expectsOutput('Mothtrap did not record this deploy. The release of your app is not affected.')
            ->expectsOutputToContain('Cause: The deploy did not reach the server')
            ->expectsOutput('To send this deploy again, run the same command: php artisan mothtrap:deploy.')
            ->expectsOutputToContain('The server gave no answer in ')
            ->expectsOutput('The exit code is 0, so the deploy script continues. Use --strict to stop it.')
            ->assertExitCode(0);
        $this->artisan('mothtrap:deploy', ['--strict' => true])
            ->doesntExpectOutputToContain('The exit code is 0')
            ->assertExitCode(1);
    }

    #[DefineEnvironment('newServer')]
    public function test_a_server_with_an_error_does_not_stop_the_deploy_script_and_a_pause_does_not_stop_the_deploy(): void
    {
        ReferenceServer::faults([['status' => 503, 'code' => 'cannot_store', 'retryAfter' => 60]]);
        $this->noCheckout();
        $this->client()->state()->startPause();

        $this->artisan('mothtrap:deploy')
            ->expectsOutputToContain('The server answered 503 in ')
            ->assertExitCode(0);
        $this->artisan('mothtrap:deploy')
            ->expectsOutputToContain('Mothtrap accepted the deploy')
            ->assertExitCode(0);
        $this->client()->state()->endPause();
    }

    /**
     * @param  array<string, mixed>  $answer
     * @param  list<string>  $lines
     */
    #[DefineEnvironment('newServer')]
    #[DataProviderExternal(ReferenceServer::class, 'foreignAnswers')]
    public function test_an_answer_that_is_not_from_mothtrap_prints_its_cause_and_the_fix(array $answer, array $lines): void
    {
        $this->noCheckout();
        ReferenceServer::faults([$answer]);

        $command = $this->artisan('mothtrap:deploy')
            ->expectsOutput('Mothtrap did not record this deploy. The release of your app is not affected.')
            ->doesntExpectOutputToContain('[mothtrap]');
        foreach ($lines as $line) {
            $command->expectsOutputToContain($line);
        }
        $command->assertExitCode(0);
    }

    protected function keyWithSpace($app): void
    {
        $this->override($app, ['mothtrap.key' => 'mts_ 0123456789abcdef0123456789abcde'], true);
    }

    #[DefineEnvironment('keyWithSpace')]
    public function test_a_malformed_key_is_a_mistake_of_the_setup(): void
    {
        $this->noCheckout();

        $this->artisan('mothtrap:deploy')
            ->expectsOutputToContain('The key has a space or a control character')
            ->assertExitCode(1);
    }

    protected function newServer($app): void
    {
        ReferenceServer::url();
        ReferenceServer::reset();
        $this->override($app, ['mothtrap.url' => ReferenceServer::url(), 'mothtrap.key' => ReferenceServer::SERVER_KEY], true);
    }

    #[DefineEnvironment('newServer')]
    public function test_a_server_of_protocol_1_2_accepts_the_deploy(): void
    {
        if (! ReferenceServer::acceptsDeploys()) {
            self::markTestSkipped('The pinned mothtrap-protocol tag has no deploy item. Set MOTHTRAP_PROTOCOL_DIR to a checkout of protocol 1.2.');
        }
        $this->checkout([
            'HEAD' => self::SHA . "\n",
            'config' => "[remote \"origin\"]\n\turl = git@github.com:acme/shop.git\n",
        ]);

        $this->artisan('mothtrap:deploy')->assertExitCode(0);

        $deploys = ReferenceServer::deploys();
        self::assertCount(1, $deploys);
        self::assertSame(['sha' => self::SHA, 'repository' => 'acme/shop'], $deploys[0]['data']['commit']);
    }
}
