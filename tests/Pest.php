<?php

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
