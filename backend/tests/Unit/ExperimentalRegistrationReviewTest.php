<?php

namespace Tests\Unit;

use App\Exceptions\AcademicCatalogException;
use App\Services\TranscriptReplacement\ExperimentalRegistrationReview;
use PHPUnit\Framework\TestCase;

final class ExperimentalRegistrationReviewTest extends TestCase
{
    public function test_timestamp_comparison_uses_instants_and_preserves_every_other_field(): void
    {
        $before = ['student_course_registration_id' => '17', 'student_id' => '5', 'registration_status_id' => '4', 'result_status_id' => null,
            'created_at' => '2026-07-28 11:01:31', 'updated_at' => '2026-12-10 17:40:32'];
        $after = array_replace($before, ['student_course_registration_id' => 17, 'created_at' => '2026-07-28 14:01:31', 'updated_at' => '2026-12-10 20:40:32']);
        $epochs = ['created_at' => ExperimentalRegistrationReview::utcEpoch($before['created_at']), 'updated_at' => ExperimentalRegistrationReview::utcEpoch($before['updated_at'])];
        $this->assertTrue(ExperimentalRegistrationReview::matchesRegistration($before, $after, $epochs));
        $this->assertFalse(ExperimentalRegistrationReview::matchesRegistration($before, array_replace($after, ['student_id' => 6]), $epochs));
        $this->assertFalse(ExperimentalRegistrationReview::matchesRegistration($before, array_replace($after, ['result_status_id' => 0]), $epochs));
        $this->assertFalse(ExperimentalRegistrationReview::matchesRegistration($before, $after, array_replace($epochs, ['updated_at' => (string) ((int) $epochs['updated_at'] + 1)])));
        $this->assertFalse(ExperimentalRegistrationReview::matchesRegistration($before, $after + ['new_unknown_field' => null], $epochs));
    }

    public function test_invalid_utc_baseline_is_rejected_without_calendar_rollover(): void
    {
        $this->expectException(AcademicCatalogException::class);
        ExperimentalRegistrationReview::utcEpoch('2026-02-30 00:00:00');
    }
}
