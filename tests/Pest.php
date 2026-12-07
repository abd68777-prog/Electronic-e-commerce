<?php

use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| Feature tests boot the Laravel app through Tests\TestCase and run against a fresh
| MySQL database (smartlife_test, see phpunit.xml) via RefreshDatabase.
*/

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');

/*
| FULLTEXT tests (MATCH ... AGAINST) need committed rows: InnoDB does not index inside a
| transaction, so RefreshDatabase cannot be used. They truncate the tables instead, before
| and after each test, so the transactional Feature tests still start from empty tables.
*/
pest()->extend(TestCase::class)
    ->use(DatabaseTruncation::class)
    ->afterEach(fn () => $this->truncateDatabaseTables())
    ->in('FullText');
