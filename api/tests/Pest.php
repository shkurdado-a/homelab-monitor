<?php

use Tests\TestCase;

// Feature tests boot the Laravel application; unit tests stay plain PHPUnit
// test cases and must not need the framework.
pest()->extend(TestCase::class)->in('Feature');
