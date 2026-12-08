<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Exceptions;

abstract class TestCase extends BaseTestCase
{
    /** Set to true in the rare test that deliberately triggers a reported (logged) exception. */
    protected bool $allowReportedExceptions = false;

    /**
     * Unexpected exceptions (the 500s that Laravel turns into a plain response) must fail the test.
     * Without this, a controller that crashes still passes assertions like assertSessionHasNoErrors().
     * Expected ones (validation, 403/404, auth) are not "reported" by Laravel, so they do not trip this.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Exceptions::fake();
    }

    protected function assertPostConditions(): void
    {
        parent::assertPostConditions();

        if (! $this->allowReportedExceptions) {
            Exceptions::assertNothingReported();
        }
    }
}
