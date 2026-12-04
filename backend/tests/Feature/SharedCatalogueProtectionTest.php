<?php

namespace Tests\Feature;

use App\Services\TranscriptReplacement\SharedCatalogueProtection;
use Tests\TestCase;

final class SharedCatalogueProtectionTest extends TestCase
{
    public function test_committed_manual_package_matches_runtime_definitions_and_remains_credit_only(): void
    {
        $protection = new SharedCatalogueProtection;
        foreach ($protection->scripts() as $name => $sql) {
            $this->assertSame($sql, file_get_contents(database_path('sql/shared-workbook-catalogue/'.$name)));
            $this->assertDoesNotMatchRegularExpression('/\b(?:DROP\s+TABLE|TRUNCATE|SET\s+FOREIGN_KEY_CHECKS|ALTER\s+TABLE)\b/i', $sql);
        }
        foreach ($protection->triggers() as $body) {
            foreach (['NEW.course_code<=>OLD.course_code', 'NEW.course_name<=>OLD.course_name',
                'NEW.theoretical_hours<=>OLD.theoretical_hours', 'NEW.practical_hours<=>OLD.practical_hours',
                'NEW.is_active<=>OLD.is_active', 'NEW.description<=>OLD.description',
                'sc_completion_code_allowed', 'sc_shared_credit_allowed'] as $term) {
                $this->assertStringContainsString($term, $body);
            }
        }
        foreach (['connection_id', 'bundle_hash', 'review_hash', 'operation_id', 'course_id', 'course_code',
            'before_credit', 'after_credit', 'credit_applied', 'shared_catalogue.result', '@@in_transaction'] as $term) {
            $this->assertStringContainsString($term, $protection->functionBody());
        }
    }
}
