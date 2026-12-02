<?php

namespace App\Services\Students;

use App\Models\Student;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StudentNumberGenerator
{
    public function next(): string
    {
        $year = (int) now()->format('Y');

        return DB::transaction(function () use ($year): string {
            $sequenceQuery = DB::table('student_number_sequences')->where('year', $year);
            $sequence = $sequenceQuery->first();

            if ($sequence === null) {
                $lastNumber = Student::query()
                    ->where('student_number', 'like', "STU-{$year}-%")
                    ->pluck('student_number')
                    ->map(fn (string $studentNumber): int => (int) Str::afterLast($studentNumber, '-'))
                    ->max() ?? 0;

                DB::table('student_number_sequences')->insertOrIgnore([
                    'year' => $year,
                    'last_number' => $lastNumber,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $sequence = DB::table('student_number_sequences')
                ->where('year', $year)
                ->lockForUpdate()
                ->first();

            $nextNumber = $sequence->last_number + 1;

            DB::table('student_number_sequences')
                ->where('year', $year)
                ->update([
                    'last_number' => $nextNumber,
                    'updated_at' => now(),
                ]);

            return 'STU-'.$year.'-'.str_pad((string) $nextNumber, 4, '0', STR_PAD_LEFT);
        });
    }
}
