<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The one-shot 'offering-proposals' path opened course offerings directly on a
 * single approval, without teaching assignments, exceptional-opening review or
 * the dean's college scope. Semester offerings must only go through the
 * governed dean/registration-offerings workflow.
 */
class LegacyOfferingProposalRetiredTest extends TestCase
{
    public function test_legacy_offering_proposal_routes_are_not_registered(): void
    {
        $legacy = collect(Route::getRoutes())
            ->filter(fn ($route) => str_starts_with($route->uri(), 'api/v1/offering-proposals'))
            ->map(fn ($route) => implode('|', $route->methods()).' '.$route->uri())
            ->values()
            ->all();

        $this->assertSame([], $legacy);
    }

    public function test_governed_semester_offering_workflow_remains_registered(): void
    {
        $uris = collect(Route::getRoutes())->map(fn ($route) => $route->uri());

        $this->assertTrue($uris->contains(fn (string $uri) => str_starts_with($uri, 'api/v1/dean/registration-offerings')));
        $this->assertTrue($uris->contains(fn (string $uri) => str_contains($uri, 'semester-offerings')));
    }
}
