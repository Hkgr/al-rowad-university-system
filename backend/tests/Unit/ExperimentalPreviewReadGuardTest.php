<?php

namespace Tests\Unit;

use AlRowad\Operator\ExperimentalRegistrationPreview\ReadOnlySqlGuard;
use App\Support\HistoricalExamSchema;
use App\Support\IncompleteSchemaContract;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2).'/tools/experimental-registration-preview/ReadOnlySqlGuard.php';

final class ExperimentalPreviewReadGuardTest extends TestCase
{
    public function test_old_launcher_rejects_real_read_only_schema_queries_and_new_guard_preserves_them(): void
    {
        foreach ([HistoricalExamSchema::class, IncompleteSchemaContract::class] as $contract) {
            $sql = $contract::issuesSql(true).' LIMIT 1';
            $oldClean = preg_replace("/'(?:''|[^'])*'/s", "''", $sql);
            $this->assertSame(1, preg_match('/\bREPLACE\b/i', $oldClean));
            $guard = new ReadOnlySqlGuard;
            $guard->assertRead($sql);
            $this->assertSame([], $guard->rejections());
        }
    }

    public static function permittedReads(): array
    {
        return array_map(fn ($sql) => [$sql], [
            "SELECT REPLACE(course_code, '-', '') FROM courses",
            "WITH x AS (SELECT REPLACE('UPDATE; --', 'UP', '')) SELECT * FROM x",
            "SELECT REPLACE(REPLACE('a''b', 'a', 'c'), 'b', 'd')",
            'SELECT `update`, `delete` FROM `replace`',
            'SHOW CREATE TABLE `student_course_registrations`',
            'SHOW CREATE TRIGGER `hx_history_0_u`',
            'SELECT * FROM information_schema.COLUMNS WHERE TABLE_NAME = ?',
        ]);
    }

    #[DataProvider('permittedReads')]
    public function test_allows_only_supported_read_forms(string $sql): void
    {
        $guard = new ReadOnlySqlGuard;
        $guard->assertRead($sql);
        $this->assertSame([], $guard->rejections());
    }

    public static function rejectedStatements(): array
    {
        return array_map(fn ($sql) => [$sql], [
            'UPDATE students SET student_number=?',
            'REPLACE INTO students(student_id) VALUES (?)',
            'REPLACE students SET student_id=1',
            'WITH x AS (SELECT 1) REPLACE INTO students(student_id) SELECT * FROM x',
            'WITH x AS (SELECT 1) UPDATE students SET student_id=1',
            'SELECT * FROM students FOR UPDATE',
            'SELECT * FROM students FOR SHARE',
            'SELECT * FROM students LOCK IN SHARE MODE',
            'SELECT 1; UPDATE students SET student_id=1',
            'SELECT 1 /* hidden */',
            'SELECT 1 /*!50000 INTO OUTFILE "/tmp/private" */',
            "SELECT * INTO OUTFILE '/tmp/file' FROM students",
            'SELECT * INTO DUMPFILE ? FROM students',
            'SELECT student_id INTO @x FROM students',
            "SELECT GET_LOCK('academic', 1)",
            "SELECT RELEASE_LOCK('academic')",
            'SELECT NEXTVAL(sequence_name)',
            'SET SESSION time_zone="+00:00"',
            "SELECT 'unterminated",
            "SELECT 'ambiguous\\' quote'",
            'CALL repair()',
            'CREATE TABLE x(id INT)',
            'SHOW CREATE TABLE students; DELETE FROM students',
        ]);
    }

    #[DataProvider('rejectedStatements')]
    public function test_rejects_mutation_locks_and_ambiguous_sql_without_logging_bindings(string $sql): void
    {
        $guard = new ReadOnlySqlGuard;
        try {
            $guard->assertRead($sql);
            $this->fail('Unsupported query accepted');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Read-only guard rejected SQL:', $e->getMessage());
            $this->assertSame(hash('sha256', $sql), $guard->rejections()[0]['sql_sha256']);
            $this->assertArrayNotHasKey('sql', $guard->rejections()[0]);
        }
    }
}
