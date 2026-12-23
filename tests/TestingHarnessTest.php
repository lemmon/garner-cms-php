<?php

declare(strict_types=1);

namespace Garner\Tests;

use ErrorException;
use Garner\Testing\AppFactory;
use Garner\Testing\BrowserSession;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Filesystem\Filesystem;
use WeakReference;

/**
 * The harness sites test themselves with (Garner\Testing), run against a small
 * project on disk.
 */
final class TestingHarnessTest extends TestCase
{
    private const array ENV_NAMES = [
        'APP_ENV',
        'MAILER_DSN',
        'HARNESS_VALUE',
        'SYMFONY_DOTENV_VARS',
        'SYMFONY_DOTENV_PATH',
    ];

    private string $root;

    /**
     * @var array<string, array{string|false, mixed, mixed}>
     */
    private array $env = [];

    protected function setUp(): void
    {
        foreach (self::ENV_NAMES as $name) {
            $this->env[$name] = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
        }

        $this->root = sys_get_temp_dir() . '/garner-harness-test-' . bin2hex(random_bytes(6));
        $page = '{"template": "default", "created": "2026-12-21", "title": "Home"}';
        $this->write('routes/+page.json', $page);
        $this->write('routes/form/+page.json', $page);
        $this->write(
            'routes/form/+template.twig',
            'notice={{ notice }} name={{ name }} error={{ form.error ?? "" }}',
        );
        $this->write('routes/form/+controller.php', <<<'PHP'
            <?php

            return static fn($page, $site, $app): array => [
                'notice' => $app->session()->consumeFlash('notice', 'none'),
                'name' => $app->session()->get('name', 'nobody'),
            ];
            PHP);
        $this->write('routes/form/+action.php', <<<'PHP'
            <?php

            use Garner\Render\ActionResult;

            return static function ($request, $page, $site, $app): ActionResult {
                $form = $request->form();

                if (isset($form['leave'])) {
                    $app->session()->destroy();

                    return ActionResult::redirect('/form');
                }

                if (($form['name'] ?? '') === '') {
                    return ActionResult::failure(['error' => 'Name?']);
                }

                $request->file('cv')?->moveTo($app->projectPath('storage'), 'cv.txt');
                $app->session()->set('name', $form['name']);
                $app->session()->flash('notice', 'Saved');
                $app->store()->set('name', $form['name']);

                return ActionResult::redirect('/form');
            };
            PHP);
        $this->write('app/templates/default.twig', '{{ page.title }}');
        $this->write('app/routes.php', <<<'PHP'
            <?php

            use Garner\Render\RenderedResponse;

            return [
                '/echo' => static fn($app): RenderedResponse => RenderedResponse::json([
                    'method' => $app->request()->method(),
                    'json' => $app->request()->json(),
                    'query' => $app->request()->queryParams(),
                ]),
                '/form-values' => static fn($app): RenderedResponse => RenderedResponse::json(
                    $app->request()->form(),
                ),
                '/remember' => static fn(): RenderedResponse => RenderedResponse::text('')
                    ->withCookie('prefs', '{"theme": "dark mode"}'),
                '/prefs' => static fn($app): RenderedResponse => RenderedResponse::text(
                    $app->request()->cookie('prefs', ''),
                ),
                '/warn' => static fn(): RenderedResponse => RenderedResponse::text([]['missing']),
                '/body' => static fn($app): RenderedResponse => RenderedResponse::text(
                    $app->request()->body(),
                ),
                '/deprecated' => static function (): RenderedResponse {
                    ob_start();
                    trigger_error('old api', E_USER_DEPRECATED);

                    return RenderedResponse::text('page' . ob_get_clean());
                },
                '/upload' => static fn($app): RenderedResponse => RenderedResponse::text(
                    (string) $app->request()->file('cv')?->size(),
                ),
                '/quiet' => static function (): RenderedResponse {
                    @trigger_error('silenced', E_USER_WARNING);

                    return RenderedResponse::text('fine');
                },
                '/fail' => static fn(): never => throw new RuntimeException('broken'),
            ];
            PHP);
        $this->write('config/mail.php', <<<'PHP'
            <?php

            return ['dsn' => $_ENV['MAILER_DSN'] ?? null, 'from' => 'site@example.test'];
            PHP);
    }

    protected function tearDown(): void
    {
        foreach ($this->env as $name => [$real, $env, $server]) {
            putenv($real === false ? $name : $name . '=' . $real);
            unset($_ENV[$name], $_SERVER[$name]);

            if ($env !== null) {
                $_ENV[$name] = $env;
            }

            if ($server !== null) {
                $_SERVER[$name] = $server;
            }
        }

        new Filesystem()->remove($this->root);
    }

    public function testAFormSubmissionCarriesTheSessionToTheNextRequests(): void
    {
        $browser = new BrowserSession(AppFactory::forProject($this->root));

        $response = $browser->post('/form', ['name' => 'Ada']);

        self::assertSame(303, $response->status());
        self::assertSame('Ada', $browser->session()->get('name'));
        $target = (string) $response->location();
        self::assertStringContainsString('notice=Saved name=Ada', $browser->get($target)->body());
        self::assertStringContainsString('notice=none name=Ada', $browser->get($target)->body());
    }

    public function testAFailedActionRendersThePageAgain(): void
    {
        $browser = new BrowserSession(AppFactory::forProject($this->root));

        $response = $browser->post('/form');

        self::assertSame(422, $response->status());
        self::assertStringContainsString('error=Name?', $response->body());
    }

    public function testDestroyingTheSessionForgetsItsCookie(): void
    {
        $browser = new BrowserSession(AppFactory::forProject($this->root));
        $browser->post('/form', ['name' => 'Ada']);

        $browser->post('/form', ['leave' => '1']);

        self::assertStringContainsString('name=nobody', $browser->get('/form')->body());
    }

    public function testVisitorsHaveSeparateSessionsAndShareTheStore(): void
    {
        $apps = AppFactory::forProject($this->root);
        new BrowserSession($apps)->post('/form', ['name' => 'Ada']);

        $other = new BrowserSession($apps);

        self::assertStringContainsString('name=nobody', $other->get('/form')->body());
        self::assertSame('Ada', $apps->create()->store()->get('name'));
    }

    public function testWritesStayOutOfTheProjectAndOfOtherFactories(): void
    {
        $this->write('config/app.php', <<<'PHP'
            <?php

            return [
                'session' => ['path' => 'storage/own-sessions'],
                'store' => ['path' => 'storage/own.sqlite'],
                'cache' => ['path' => 'storage/own-cache.sqlite'],
                'twig' => ['cache' => 'runtime/own-twig'],
            ];
            PHP);
        $apps = AppFactory::forProject($this->root);
        self::assertDirectoryExists($apps->create()->projectPath('storage'));
        self::assertDirectoryExists($apps->create()->projectPath('runtime'));
        $apps->create()->cache()->set('key', 'value');

        $browser = new BrowserSession($apps);
        $browser->post('/form', ['name' => 'Ada']);
        $browser->get('/form');

        self::assertDirectoryDoesNotExist($this->root . '/storage');
        self::assertDirectoryDoesNotExist($this->root . '/runtime');
        self::assertNull(AppFactory::forProject($this->root)->create()->store()->get('name'));
    }

    public function testAnUploadIsACopyOfTheFixture(): void
    {
        $this->write('fixture.txt', 'my cv');
        $apps = AppFactory::forProject($this->root);

        new BrowserSession($apps)->post(
            '/form',
            ['name' => 'Ada'],
            ['cv' => $this->root . '/fixture.txt'],
        );

        self::assertStringEqualsFile($apps->create()->projectPath('storage') . '/cv.txt', 'my cv');
        self::assertFileExists($this->root . '/fixture.txt');
    }

    public function testAnUploadTheSiteLeavesIsRemoved(): void
    {
        $this->write('fixture.txt', 'my cv');
        $pattern = sys_get_temp_dir() . '/garner-upload-*';
        $before = glob($pattern);

        $response = new BrowserSession(AppFactory::forProject($this->root))->post('/upload', files: [
            'cv' => $this->root . '/fixture.txt',
        ]);

        self::assertSame('5', $response->body());
        self::assertSame($before, glob($pattern));
    }

    public function testEmptyingAConfigSectionKeepsWritesOutOfTheProject(): void
    {
        foreach ([['app' => ['paths' => []]], ['app' => []]] as $config) {
            $app = AppFactory::forProject($this->root, config: $config)->create();
            $app->store()->set('name', 'Ada');
            $app->cache()->set('name', 'Ada');
        }

        self::assertDirectoryDoesNotExist($this->root . '/storage');
        self::assertDirectoryDoesNotExist($this->root . '/runtime');
    }

    public function testATestCanNameItsOwnStorage(): void
    {
        $app = AppFactory::forProject($this->root, config: [
            'app' => ['paths' => ['storage' => 'fixtures/storage']],
        ])->create();

        self::assertSame($app->rootPath() . '/fixtures/storage', $app->projectPath('storage'));
    }

    public function testACrossSitePostIsRejected(): void
    {
        $browser = new BrowserSession(AppFactory::forProject($this->root));

        $response = $browser->post(
            '/form',
            ['name' => 'Ada'],
            headers: ['Origin' => 'https://elsewhere.test'],
        );

        self::assertSame(403, $response->status());
    }

    public function testCustomRoutesReceiveTheMethodQueryAndJsonBody(): void
    {
        $browser = new BrowserSession(AppFactory::forProject($this->root));

        $response = $browser->request(
            'PUT',
            '/echo?page=2',
            headers: ['Content-Type' => 'application/json'],
            body: '{"a": 1}',
        );

        self::assertSame(
            ['method' => 'PUT', 'json' => ['a' => 1], 'query' => ['page' => '2']],
            json_decode($response->body(), true),
        );
    }

    public function testAVersionedAssetIsServedWithItsHeaders(): void
    {
        $this->write('public/assets/main.css', 'body {}');
        $apps = AppFactory::forProject($this->root);

        $response = new BrowserSession($apps)->get(
            $apps->create()->staticAssets()->url('assets/main.css'),
        );

        self::assertSame(200, $response->status());
        self::assertSame('body {}', $response->body());
        self::assertStringStartsWith('text/css', $response->contentType());
        self::assertStringContainsString('immutable', (string) $response->header('Cache-Control'));
    }

    public function testAnUncaughtExceptionReachesTheTest(): void
    {
        $browser = new BrowserSession(AppFactory::forProject($this->root));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('broken');

        $browser->get('/fail');
    }

    public function testAPhpWarningReachesTheTest(): void
    {
        $browser = new BrowserSession(AppFactory::forProject($this->root));

        $this->expectException(ErrorException::class);
        $this->expectExceptionMessage('Undefined array key "missing"');

        $browser->get('/warn');
    }

    public function testASilencedWarningDoesNot(): void
    {
        $level = error_reporting();
        $browser = new BrowserSession(AppFactory::forProject($this->root));

        self::assertSame('fine', $browser->get('/quiet')->body());
        self::assertSame($level, error_reporting());
    }

    public function testCookieValuesComeBackDecoded(): void
    {
        $browser = new BrowserSession(AppFactory::forProject($this->root));
        $browser->get('/remember');

        self::assertSame('{"theme": "dark mode"}', $browser->get('/prefs')->body());
    }

    public function testFormValuesArriveAsABrowserSendsThem(): void
    {
        $browser = new BrowserSession(AppFactory::forProject($this->root));

        $response = $browser->post('/form-values', [
            'count' => 5,
            'on' => true,
            'none' => null,
            'tags' => [1, 'b'],
        ]);

        self::assertSame(
            ['count' => '5', 'on' => '1', 'tags' => ['1', 'b']],
            json_decode($response->body(), true),
        );
    }

    public function testAFormPostHasItsRawBody(): void
    {
        $browser = new BrowserSession(AppFactory::forProject($this->root));

        self::assertSame('a=b+c&n=5', $browser->post('/body', ['a' => 'b c', 'n' => 5])->body());
    }

    #[IgnoreDeprecations]
    public function testADeprecationIsNotPrintedIntoThePage(): void
    {
        $browser = new BrowserSession(AppFactory::forProject($this->root, config: ['app' => [
            'debug' => false,
        ]]));

        self::assertSame('page', $browser->get('/deprecated')->body());
    }

    public function testRequestsReleaseTheirApplication(): void
    {
        $this->write('app/twig.php', <<<'PHP'
            <?php

            return static fn($twig, $app) => $app->config('probe.apps')->attach($app);
            PHP);
        $seen = new class {
            /** @var list<WeakReference<object>> */
            public array $apps = [];

            public function attach(object $app): void
            {
                $this->apps[] = WeakReference::create($app);
            }
        };
        $apps = AppFactory::forProject($this->root, config: ['probe' => ['apps' => $seen]]);

        new BrowserSession($apps)->get('/form');

        self::assertCount(1, $seen->apps);
        self::assertNull($seen->apps[0]->get());
    }

    public function testAPostBehindAnHttpsProxyIsSameOrigin(): void
    {
        $browser = new BrowserSession(AppFactory::forProject($this->root));

        $response = $browser->post(
            '/form',
            ['name' => 'Ada'],
            headers: ['X-Forwarded-Proto' => 'https'],
        );

        self::assertSame(303, $response->status());
    }

    public function testLocalEnvValuesAreDroppedWhenAlreadyLoaded(): void
    {
        $this->write('.env', "HARNESS_VALUE=shared\n");
        $this->write('.env.local', "HARNESS_VALUE=secret\n");
        $this->write('config/api.php', "<?php return ['key' => \$_ENV['HARNESS_VALUE'] ?? null];");
        unset($_ENV['APP_ENV'], $_SERVER['APP_ENV']);
        new Dotenv()->loadEnv($this->root . '/.env');
        self::assertSame('secret', $_ENV['HARNESS_VALUE']);

        $app = AppFactory::forProject($this->root)->create();

        self::assertSame('shared', $app->config('api.key'));
    }

    public function testAValueTheBootstrapSetWithPutenvSurvives(): void
    {
        $this->write('.env', "HARNESS_VALUE=file\n");
        $this->write('config/api.php', <<<'PHP'
            <?php

            return ['key' => Garner\Support\Env::get('HARNESS_VALUE')];
            PHP);
        putenv('HARNESS_VALUE=bootstrap');

        AppFactory::forProject($this->root);
        $app = AppFactory::forProject($this->root)->create();

        self::assertSame('bootstrap', $app->config('api.key'));
    }

    public function testAConfigOverrideReplacesAListAndEmptiesASection(): void
    {
        $this->write('config/team.php', <<<'PHP'
            <?php

            return [
                'admins' => ['a@example.test', 'b@example.test'],
                'hooks' => ['crm' => 'https://crm.example.test'],
                'name' => 'T',
            ];
            PHP);

        $app = AppFactory::forProject($this->root, config: [
            'team' => ['admins' => ['test@example.test'], 'hooks' => []],
        ])->create();

        self::assertSame(
            ['admins' => ['test@example.test'], 'hooks' => [], 'name' => 'T'],
            $app->config('team'),
        );
    }

    public function testMailIsOffEvenWhenEnvFilesWereAlreadyLoaded(): void
    {
        $this->write('.env', "MAILER_DSN=smtp://real.example.test\n");
        new Dotenv()->loadEnv($this->root . '/.env');

        $app = AppFactory::forProject($this->root)->create();

        self::assertSame('null://null', $app->config('mail.dsn'));
        self::assertSame('test', $app->config('app.environment'));
    }

    public function testConfigAndEnvOverridesWin(): void
    {
        $app = AppFactory::forProject(
            $this->root,
            config: ['mail' => ['from' => 'test@example.test'], 'app' => ['name' => 'Tested']],
            env: ['MAILER_DSN' => 'smtp://localhost:1025'],
        )->create();

        self::assertSame('smtp://localhost:1025', $app->config('mail.dsn'));
        self::assertSame('test@example.test', $app->config('mail.from'));
        self::assertSame('Tested', $app->config('app.name'));
    }

    private function write(string $path, string $contents): void
    {
        new Filesystem()->dumpFile($this->root . '/' . $path, $contents);
    }
}
