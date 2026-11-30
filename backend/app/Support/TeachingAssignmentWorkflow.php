<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;

final class TeachingAssignmentWorkflow
{
    public const PERMISSION_VIEW = 'teaching_assignments.view';

    public const PERMISSION_MANAGE = 'teaching_assignments.manage';

    public const PERMISSION_REVIEW_SCIENTIFIC = 'teaching_assignments.review_scientific';

    public const PERMISSION_REVIEW_ADMINISTRATIVE = 'teaching_assignments.review_administrative';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_RETURNED = 'returned';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_SUPERSEDED = 'superseded';

    public const AUTHORITY_SCIENTIFIC = 'scientific';

    public const AUTHORITY_ADMINISTRATIVE = 'administrative';

    public const REVIEW_PENDING = 'pending';

    public const REVIEW_APPROVED = 'approved';

    public const REVIEW_RETURNED = 'returned';

    public const EVENT_SUBMITTED = 'submitted';

    public const EVENT_RESUBMITTED = 'resubmitted';

    public const EVENT_SCIENTIFIC_APPROVED = 'scientific_approved';

    public const EVENT_SCIENTIFIC_RETURNED = 'scientific_returned';

    public const EVENT_ADMINISTRATIVE_APPROVED = 'administrative_approved';

    public const EVENT_ADMINISTRATIVE_RETURNED = 'administrative_returned';

    public const EVENT_SUPERSEDED = 'superseded';

    /** A legacy request re-evaluated after the administrative approval was retired. */
    public const EVENT_ADMINISTRATIVE_REVIEW_RETIRED = 'administrative_review_retired';

    public const EVENT_EFFECTIVE_CREATED = 'effective_assignment_created';

    public const EVENT_EFFECTIVE_CHANGED = 'effective_assignment_changed';

    public const ACTION_ASSIGN = 'assign';

    public const ACTION_REMOVE = 'remove';

    public const EVENT_EFFECTIVE_REMOVED = 'effective_assignment_removed';

    public const EVENT_REMOVAL_WITHDRAWN = 'removal_withdrawn';

    public const EVENT_REMOVAL_STALE = 'removal_stale';

    public static function schemaReady(): bool
    {
        return Schema::hasTable('teaching_assignment_requests')
            && Schema::hasColumn('teaching_assignment_requests', 'action_type')
            && Schema::hasColumn('teaching_assignment_requests', 'action_reason')
            && Schema::hasColumn('teaching_assignment_requests', 'target_course_offering_instructor_id');
    }
}
