<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\ServiceProvider;
use Shahzad\AgenticGraph\AgenticGraphServiceProvider;
use Shahzad\AgenticGraph\Threads\ThreadSchema;
use Shahzad\AgenticGraph\Threads\ThreadValidator;

/** Publish paths are static on ServiceProvider; boot the package again with the files as the test left them. */
function rebootForPublish(): void
{
    (function (): void {
        static::$publishes = [];
        static::$publishGroups = [];
    })->bindTo(null, ServiceProvider::class)();

    $provider = new AgenticGraphServiceProvider(app());
    $provider->register();
    $provider->boot();
}

beforeEach(function () {
    $this->published = [config_path('agenticgraph.php'), config_path('model_pricing.php'), config_path('model_pricing_overrides.php')];
    foreach ($this->published as $file) {
        @unlink($file);
    }
});

afterEach(function () {
    foreach ($this->published as $file) {
        @unlink($file);
    }
});

it('never overwrites config/model_pricing_overrides.php, even with --force', function () {
    file_put_contents(config_path('model_pricing_overrides.php'), "<?php return ['models' => ['mine/model' => ['input' => 1.0, 'output' => 2.0]]];\n");
    file_put_contents(config_path('model_pricing.php'), "<?php return [];\n");
    $mine = file_get_contents(config_path('model_pricing_overrides.php'));
    rebootForPublish();

    Artisan::call('vendor:publish', ['--tag' => 'agenticgraph-config', '--force' => true]);

    expect(file_get_contents(config_path('model_pricing_overrides.php')))->toBe($mine)
        ->and(file_get_contents(config_path('model_pricing.php')))->not->toBe("<?php return [];\n")
        ->and(is_file(config_path('agenticgraph.php')))->toBeTrue();
});

it('publishes config/model_pricing_overrides.php once, when it is missing', function () {
    rebootForPublish();

    Artisan::call('vendor:publish', ['--tag' => 'agenticgraph-config']);

    expect(file_get_contents(config_path('model_pricing_overrides.php')))
        ->toBe(file_get_contents(dirname(__DIR__, 2).'/config/model_pricing_overrides.php'));
});

it('keeps the package overrides in config without a published file', function () {
    expect(config('model_pricing_overrides.models'))->toHaveKey('openai/gpt-6-luna');
});

it('ships the threads keys with their defaults, and publishes them', function () {
    expect(config('agenticgraph.threads.max_bytes'))->toBe(65536)
        ->and(config('agenticgraph.threads.retention_days'))->toBeNull();
    rebootForPublish();

    Artisan::call('vendor:publish', ['--tag' => 'agenticgraph-config']);

    expect(file_get_contents(config_path('agenticgraph.php')))
        ->toContain("'threads' =>", 'AGENTICGRAPH_THREAD_MAX_BYTES', 'AGENTICGRAPH_THREAD_RETENTION_DAYS');
});

class PublishThread extends ThreadSchema
{
    public static function defaults(): array
    {
        return ['note' => null];
    }

    public static function rules(): array
    {
        return ['note' => ['nullable', 'string']];
    }
}

it('works with a published config that has no threads block', function () {
    $config = config('agenticgraph');
    unset($config['threads']);
    config()->set('agenticgraph', $config);

    expect(config('agenticgraph.threads'))->toBeNull()
        ->and(ThreadValidator::validate(PublishThread::class, 't1', ['note' => 'hi']))->toBe(['note' => 'hi'])
        ->and(Artisan::call('agenticgraph:threads:prune'))->toBe(0)
        ->and(Artisan::output())->toContain('Retention is off');
});
