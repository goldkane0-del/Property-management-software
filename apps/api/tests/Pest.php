<?php

use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature', 'Database');

// Most tests are about something else; SessionAndMfaTest turns the requirement back on.
pest()->beforeEach(fn () => config(['security.mfa_roles' => []]))->in('Database');
