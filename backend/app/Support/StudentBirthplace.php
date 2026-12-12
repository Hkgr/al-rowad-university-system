<?php

namespace App\Support;

use App\Exceptions\AcademicRecordException;
use App\Models\Student;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** An explicit demographic field; address and nationality are never substitutes. */
final class StudentBirthplace
{
    public static function value(Student $student): ?string
    {
        return $student->getAttributes()['place_of_birth'] ?? null;
    }

    public static function assertWritable(Student $student): void
    {
        if ($student->isDirty('place_of_birth')) {
            self::requireReady();
        }
    }

    public static function requireReady(): void
    {
        if (! TransactionSchemaProof::check('student-birthplace.v1', ['students'], fn () => self::ready())) {
            $message = 'يلزم تثبيت حقل مكان الولادة والتحقق منه قبل حفظه؛ لم تُغيّر بيانات الطالب.';
            throw new AcademicRecordException($message, ['place_of_birth' => [$message]], 503, 'student_birthplace_schema_not_ready');
        }
    }

    private static function ready(): bool
    {
        if (DB::getDriverName() === 'mysql') {
            $column = DB::selectOne('SELECT DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE, CHARACTER_SET_NAME, COLUMN_DEFAULT, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND COLUMN_NAME=?', [DB::getDatabaseName(), 'students', 'place_of_birth']);

            return $column && $column->DATA_TYPE === 'varchar' && (int) $column->CHARACTER_MAXIMUM_LENGTH >= 255
                && $column->IS_NULLABLE === 'YES' && $column->CHARACTER_SET_NAME === 'utf8mb4' && $column->EXTRA === ''
                && in_array($column->COLUMN_DEFAULT, [null, 'NULL'], true);
        }
        if (DB::getDriverName() !== 'sqlite') {
            return false;
        }
        foreach (Schema::getColumns('students') as $column) {
            if ($column['name'] === 'place_of_birth') {
                return $column['nullable'] && in_array($column['type_name'], ['varchar', 'text'], true);
            }
        }

        return false;
    }
}
