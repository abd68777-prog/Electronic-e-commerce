<?php

use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| Feature tests boot the Laravel app through Tests\TestCase. Add
| ->use(Illuminate\Foundation\Testing\RefreshDatabase::class) once tables exist (T02).
*/

pest()->extend(TestCase::class)->in('Feature');
