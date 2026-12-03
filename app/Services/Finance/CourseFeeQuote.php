<?php

namespace App\Services\Finance;

use App\Models\Course;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CourseFeeQuote
{
    /**
     * @return array{fee_version_id: int|null, currency: string, total_amount: string, total_cents: int, lines: list<array{name: string, amount: string}>}|null
     */
    public function forCourse(Course $course, ?int $intakeId): ?array
    {
        return $this->forCourses([$course], $intakeId)->get($course->id);
    }

    /**
     * @param  iterable<Course>  $courses
     * @return Collection<int, array{fee_version_id: int|null, currency: string, total_amount: string, total_cents: int, lines: list<array{name: string, amount: string}>}|null>
     */
    public function forCourses(iterable $courses, ?int $intakeId = null): Collection
    {
        $courses = collect($courses);
        $courseIds = $courses->pluck('id')->all();
        if ($courseIds === []) {
            return collect();
        }

        $feeVersions = DB::table('course_fee_versions')
            ->whereIn('course_id', $courseIds)
            ->where(function ($query) use ($intakeId): void {
                if ($intakeId === null) {
                    $query->whereNull('intake_id');

                    return;
                }

                $query->whereNull('intake_id')->orWhere('intake_id', $intakeId);
            })
            ->where(function ($query): void {
                $query->whereNull('effective_on')->orWhereDate('effective_on', '<=', today());
            })
            ->orderBy('course_id');

        if ($intakeId !== null) {
            $feeVersions->orderByRaw('CASE WHEN intake_id = ? THEN 0 ELSE 1 END', [$intakeId]);
        }

        $versionsByCourse = $feeVersions
            ->orderByRaw('CASE WHEN effective_on IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('effective_on')
            ->orderByDesc('version')
            ->get()
            ->groupBy('course_id')
            ->map(fn (Collection $versions): object => $versions->first());

        $versionIds = $versionsByCourse->pluck('id')->all();
        $componentsByVersion = $versionIds === []
            ? collect()
            : DB::table('course_fee_components')
                ->whereIn('fee_version_id', $versionIds)
                ->where('is_mandatory', true)
                ->orderBy('id')
                ->get(['fee_version_id', 'name', 'amount'])
                ->groupBy('fee_version_id');

        $quotes = [];
        foreach ($courses as $course) {
            $feeVersion = $versionsByCourse->get($course->id);
            if ($feeVersion === null) {
                $legacyFeeCents = $this->amountInCents($course->fee_amount);
                if ($legacyFeeCents <= 0) {
                    $quotes[$course->id] = null;

                    continue;
                }

                $lines = [['name' => 'Tuition', 'amount' => $this->centsToAmount($legacyFeeCents)]];
                $currency = (string) $course->currency;
            } else {
                $lines = $componentsByVersion->get($feeVersion->id, collect())
                    ->map(fn (object $line): array => [
                        'name' => (string) $line->name,
                        'amount' => number_format((float) $line->amount, 2, '.', ''),
                    ])
                    ->all();
                $currency = (string) $feeVersion->currency;
            }

            $totalCents = array_sum(array_map(
                fn (array $line): int => $this->amountInCents($line['amount']),
                $lines,
            ));

            $quotes[$course->id] = $totalCents <= 0
                ? null
                : [
                    'fee_version_id' => $feeVersion === null ? null : (int) $feeVersion->id,
                    'currency' => $currency,
                    'total_amount' => $this->centsToAmount($totalCents),
                    'total_cents' => $totalCents,
                    'lines' => $lines,
                ];
        }

        return collect($quotes);
    }

    private function amountInCents(string|int|float|null $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    private function centsToAmount(int $amount): string
    {
        return number_format($amount / 100, 2, '.', '');
    }
}
