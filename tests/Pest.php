<?php

declare(strict_types=1);

use Core45\InPost\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Standalone runs only (vendor/bin/pest in this package). Inside the Coreshop host Pest loads the
| host's root tests/Pest.php instead, which binds these tests to the host's Tests\TestCase.
*/
pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');
