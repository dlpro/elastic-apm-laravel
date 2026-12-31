<?php

use AG\ElasticApmLaravel\Facades\ApmCollector;
use AG\ElasticApmLaravel\Jobs\Middleware\RecordTransaction;
use Codeception\Test\Unit;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;

class JobRecordTransactionTest extends Unit
{
    private $previousContainer;
    private $previousFacadeApp;
    private $collector;
    private Repository $config;

    protected function _before(): void
    {
        $this->previousContainer = Container::getInstance();
        $this->previousFacadeApp = ApmCollector::getFacadeApplication();
        $app = new Container();
        Container::setInstance($app);
        ApmCollector::setFacadeApplication($app);
        ApmCollector::clearResolvedInstance('apm-collector');

        $this->config = new Repository();
        $this->config->set('elastic-apm-laravel.active', true);
        $this->config->set('elastic-apm-laravel.cli.active', true);
        $app->instance('config', $this->config);
        $this->collector = Mockery::mock();
        $app->instance('apm-collector', $this->collector);
    }

    protected function _after(): void
    {
        ApmCollector::clearResolvedInstance('apm-collector');
        ApmCollector::setFacadeApplication($this->previousFacadeApp);
        Container::setInstance($this->previousContainer);
    }

    private function expectMeasurement(): void
    {
        $this->collector->shouldReceive('startMeasure')->once()->ordered()
            ->with('job_processing', 'job', 'processing', 'stdClass processing');
        $this->collector->shouldReceive('processing')->once()->ordered();
        $this->collector->shouldReceive('stopMeasure')->once()->ordered()->with('job_processing');
    }

    public function testReturnsJobResult(): void
    {
        $this->expectMeasurement();
        $result = new stdClass();
        $actual = (new RecordTransaction())->handle(new stdClass(), function () use ($result) {
            $this->collector->processing();

            return $result;
        });

        self::assertSame($result, $actual);
    }

    public function testStopsMeasurementBeforeExceptionEscapes(): void
    {
        $this->expectMeasurement();
        $failure = new RuntimeException('Job failed');
        try {
            (new RecordTransaction())->handle(new stdClass(), function () use ($failure) {
                $this->collector->processing();

                throw $failure;
            });
            self::fail('Expected job failure');
        } catch (RuntimeException $caught) {
            self::assertSame($failure, $caught);
            $this->collector->shouldHaveReceived('stopMeasure')->once()->with('job_processing');
        }
    }

    public function testDisabledCliSkipsMeasurement(): void
    {
        $this->config->set('elastic-apm-laravel.cli.active', false);
        $this->collector->shouldNotReceive('startMeasure', 'stopMeasure');
        $job = new stdClass();

        self::assertSame($job, (new RecordTransaction())->handle($job, static fn ($value) => $value));
    }
}
