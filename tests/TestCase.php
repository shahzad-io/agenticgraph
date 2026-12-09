<?php

namespace Shahzad\AgenticGraph\Tests;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\File;
use Orchestra\Testbench\TestCase as Orchestra;
use Prism\Prism\PrismServiceProvider;
use Shahzad\AgenticGraph\AgenticGraphServiceProvider;
use Shahzad\AgenticGraph\Execution\RunEndMarker;
use Shahzad\AgenticGraph\Tracing\TraceContext;

class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();

        Factory::guessFactoryNamesUsing(
            fn (string $modelName) => 'Shahzad\\AgenticGraph\\Database\\Factories\\'.class_basename($modelName).'Factory'
        );
    }

    protected function tearDown(): void
    {
        RunEndMarker::reset(); // static, and each test has its own database
        // Clear any TraceContext instance from container to prevent state leakage between tests
        app()->forgetInstance(TraceContext::class);

        parent::tearDown();
    }

    protected function getPackageProviders($app)
    {
        $providers = [AgenticGraphServiceProvider::class];
        if (class_exists(PrismServiceProvider::class)) {
            $providers[] = PrismServiceProvider::class;
        }

        return $providers;
    }

    public function getEnvironmentSetUp($app)
    {
        config()->set('database.default', 'testing');
        config()->set('agenticgraph.storage', 'database');
        config()->set('agenticgraph.tracing.enabled', false); // Disable tracing in tests by default
        config()->set('agenticgraph.prism.model', 'openai:gpt-4o-mini'); // the package has no default model
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32))); // the stream token key derives from it
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        // Use array cache driver for tests (supports object storage without serialization)
        $app['config']->set('cache.default', 'array');
        $app['config']->set('cache.stores.array', [
            'driver' => 'array',
            'serialize' => false,
        ]);
        $this->useTestServerDatabase($app);
        // The executions table first: MySQL and PostgreSQL refuse a foreign key to a table that does not exist yet.
        $migrations = collect(File::allFiles(__DIR__.'/../database/migrations'))
            ->sortBy(fn ($file) => $file->getFilename() === 'create_agenticgraph_executions_table.php.stub' ? 0 : 1);
        foreach ($migrations as $migration) {
            (include $migration->getRealPath())->up();
        }
    }

    /**
     * Runs the suite's database tests on MySQL or PostgreSQL: AGENTICGRAPH_TEST_DB=mysql|pgsql and
     * AGENTICGRAPH_TEST_DB_PORT of a disposable server on 127.0.0.1 that has an `agenticgraph` database and no password
     * (MYSQL_ALLOW_EMPTY_PASSWORD, POSTGRES_HOST_AUTH_METHOD=trust). Every table in it is dropped before each test.
     */
    private function useTestServerDatabase($app): void
    {
        $driver = getenv('AGENTICGRAPH_TEST_DB');
        if ($driver === false) {
            return;
        }
        $app['config']->set('database.connections.testing', [
            'driver' => $driver,
            'host' => '127.0.0.1',
            'port' => (int) getenv('AGENTICGRAPH_TEST_DB_PORT'),
            'database' => 'agenticgraph',
            'username' => $driver === 'mysql' ? 'root' : 'postgres',
            'password' => '',
            'prefix' => '',
        ]);
        $app['db']->purge('testing');
        $app['db']->connection('testing')->getSchemaBuilder()->dropAllTables();
        // A test app that ends keeps its connections open until garbage collection, and the suite then runs out of
        // server connections (PostgreSQL allows 100 by default).
        $this->beforeApplicationDestroyed(fn () => $app['db']->disconnect('testing'));
    }
}
