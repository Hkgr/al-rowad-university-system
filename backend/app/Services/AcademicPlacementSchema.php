<?php

namespace App\Services;

use App\Exceptions\AcademicCatalogException;
use App\Exceptions\AcademicPlanException;
use App\Services\TranscriptReplacement\SharedCatalogueProtection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class AcademicPlacementSchema
{
    public static function inspect(): array
    {
        if (DB::getDriverName() === 'mysql') {
            try {
                $creditProfile = DB::table('information_schema.routines')->whereRaw('routine_schema=DATABASE()')
                    ->where('routine_name', 'sc_shared_credit_allowed')->exists();
                // This profile changes two protected trigger bodies. Verify the ENTIRE
                // known function/signature/code-correction/trigger contract before using
                // their new hashes; all other schema checks remain byte-for-byte intact.
                if ($creditProfile) {
                    (new SharedCatalogueProtection)->assertReady();
                }
                $row = (array) DB::selectOne(self::verificationSql($creditProfile));
            } catch (AcademicCatalogException|AcademicPlanException $e) {
                $row = ['result' => 'FAIL', 'detail' => 'shared_credit_guard_unverified:'.$e->errorCode];
            } catch (QueryException $e) {
                // Schema inspection only; never swallow or retry an academic mutation.
                if (! in_array((int) ($e->errorInfo[1] ?? 0), [1054, 1146], true)) {
                    throw $e;
                }
                $row = ['result' => 'FAIL', 'detail' => 'placement_schema_contract_unreadable'];
            }

            return ['ready' => ($row['result'] ?? null) === 'PASS', 'reason' => $row['detail'] ?? 'placement_contract_unavailable',
                'unplaced_elective_memberships' => isset($row['unplaced_elective_memberships']) ? (int) $row['unplaced_elective_memberships'] : null,
                'partial_placements' => isset($row['partial_placements']) ? (int) $row['partial_placements'] : null,
                'mandatory_without_placement' => isset($row['mandatory_without_placement']) ? (int) $row['mandatory_without_placement'] : null,
                'package' => 'elective-advisory-placement', 'verification' => 'mariadb_schema_contract'];
        }
        // SQLite is test/pure-logic evidence, not MariaDB upgrade or concurrency verification.
        $columns = collect(Schema::getColumns('program_courses'))->keyBy('name');

        return ['ready' => ($columns['academic_level_id']['nullable'] ?? false) && ($columns['recommended_semester_id']['nullable'] ?? false),
            'reason' => 'sqlite_nullable_columns_only', 'package' => 'elective-advisory-placement', 'verification' => 'sqlite_test_only'];
    }

    /** Pure query builder, also usable by an external strict read-only query allowlist. */
    public static function verificationSql(bool $creditProfile = false): string
    {
        $sql = file_get_contents(database_path('sql/elective-advisory-placement/02_verify.sql'));
        if (! $creditProfile) {
            return $sql;
        }
        $base = ['sc_cat_courses_u' => 'eda7b0351908d1f97e7084445e3a250074d4ae756e58a52429f7bcb1f2c565ad',
            'sc_plan_course_u' => '339eaddd7c35dfbcab560b7935598eed9b14a9524916e417b21f001e5ba0b2bb'];
        foreach ((new SharedCatalogueProtection)->triggers() as $name => $body) {
            $pattern = "/('TRIGGER','".preg_quote($name, '/')."','courses','BEFORE','UPDATE',')([a-f0-9]{64})(')/";
            $count = 0;
            $sql = preg_replace_callback($pattern, function ($m) use ($name, $body, $base) {
                if (! hash_equals($base[$name], $m[2])) {
                    throw AcademicPlanException::conflict('academic_placement_verifier_changed', 'The placement verifier definition changed; review its supported profiles.');
                }

                return $m[1].hash('sha256', SharedCatalogueProtection::normalize($body)).$m[3];
            }, $sql, -1, $count);
            if ($count !== 1) {
                throw AcademicPlanException::conflict('academic_placement_verifier_changed', 'The exact placement trigger reference is missing.');
            }
        }

        return $sql;
    }

    public static function assertReady(): void
    {
        $state = self::inspect();
        if (! $state['ready']) {
            throw new AcademicPlanException('يلزم تثبيت حزمة التوزيع الإرشادي للبدائل الاختيارية والتحقق منها قبل استكمال الخطط؛ لم تبدأ مرحلة جديدة.',
                'academic_placement_schema_not_ready', 503);
        }
    }
}
