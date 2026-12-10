<?php

namespace App\Services\CatalogCompletion;

use App\Exceptions\AcademicPlanException;
use App\Models\AcademicPlanVersion;
use App\Models\User;
use App\Services\AcademicPlanWorkflow;
use App\Services\ScientificPlanChangeService;
use App\Services\StudentCompletion\CompletionData;
use App\Support\ScientificProgramAccess;

/** New academic approval; never changes the original 141-hour manifest or its receipts. */
final class ApprovedSharedSportsPlan
{
    public const SHA256 = '181ebf771a5bc66c6eed689b0ca4a7a51f987a25ecc8498f2a28555ee4409726';

    public readonly array $data;

    public function __construct()
    {
        $file = resource_path('academic-catalog/shared-sports-plan-2026-12-10.json');
        if (! is_file($file) || ! hash_equals(self::SHA256, hash_file('sha256', $file))) {
            throw AcademicPlanException::conflict('shared_sports_manifest_invalid', 'The approved source-plan manifest is missing or changed.');
        }
        $this->data = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    }

    public static function acceptsCompletion(string $hash, int $programId): bool
    {
        if ($programId !== 40 || ! hash_equals(self::SHA256, $hash)) {
            return false;
        }
        new self; // Verify the installed immutable academic artifact, not only its name.

        return true;
    }

    public function assertPublishedTarget(User $actor, int $versionId, array $proof): void
    {
        $program = app(ScientificProgramAccess::class)->programs($actor)->findOrFail(40);
        $version = AcademicPlanVersion::where('academic_program_id', 40)->findOrFail($versionId);
        $actual = app(ScientificPlanChangeService::class)->values(app(AcademicPlanWorkflow::class)
            ->versionProjection($actor, $program, $version));
        $groups = $this->data['requirements']['groups'];
        usort($groups, fn ($a, $b) => [$a['requirement_scope'], $a['requirement_type']] <=> [$b['requirement_scope'], $b['requirement_type']]);
        $expected = ['total_credit_hours' => 140, 'groups' => $groups, 'courses' => $this->data['courses']];
        if ((int) $version->source_version_id !== 15 || (int) ($proof['source_version_id'] ?? 0) !== 15
            || ($proof['source_workbook_sha256'] ?? null) !== $this->data['source']['workbook_sha256']
            || ! hash_equals(CompletionData::hash($expected), CompletionData::hash($actual))) {
            throw AcademicPlanException::conflict('shared_sports_published_target_changed', 'The published target does not match the newly approved source plan.');
        }
    }
}
