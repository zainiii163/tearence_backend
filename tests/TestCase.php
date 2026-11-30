<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function setUpTraits()
    {
        $this->guardDatabaseReset(array_flip(class_uses_recursive(static::class)));
        return parent::setUpTraits();
    }

    protected function guardDatabaseReset(array $traits): void
    {
        $destructive = [
            \Illuminate\Foundation\Testing\RefreshDatabase::class,
            \Illuminate\Foundation\Testing\DatabaseMigrations::class,
            'Illuminate\\Foundation\\Testing\\DatabaseTruncation',
        ];
        if (! array_intersect($destructive, array_keys($traits))) { return; }
        $connection = config('database.default');
        $database = (string) config('database.connections.'.$connection.'.database');
        if ($database === ':memory:' || preg_match('/(?:^|[_-])test(?:ing)?(?:[_-]|$)/i', basename($database))) { return; }
        throw new \RuntimeException('Database-reset tests require a dedicated *_test database. The shared development database must use transactional tests.');
    }
}
