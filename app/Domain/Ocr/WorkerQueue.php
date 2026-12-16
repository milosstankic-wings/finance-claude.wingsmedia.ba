<?php

namespace App\Domain\Ocr;

use App\Models\OcrJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Red OCR poslova za privatnog radnika: zakup (lease) sa tokenom i rokom, rezultat ili greška.
 * Radnik sam preuzima poslove preko HTTPS-a; aplikacija nikad ne zove radnika.
 */
class WorkerQueue
{
    /** Zakupi do $limit poslova; istekli zakupi se vraćaju u red. @return list<OcrJob> */
    public function lease(int $limit = 5, string $adapter = 'worker'): array
    {
        $minutes = (int) config('documents.ocr_lease_minutes', 10);

        return DB::transaction(function () use ($limit, $minutes, $adapter) {
            $jobs = OcrJob::query()
                ->where(fn ($q) => $q->where('status', OcrJob::STATUS_QUEUED)
                    ->orWhere(fn ($q2) => $q2->where('status', OcrJob::STATUS_LEASED)->where('lease_until', '<', now())))
                ->orderBy('id')
                ->limit($limit)
                ->lockForUpdate()
                ->get();
            foreach ($jobs as $job) {
                $job->update([
                    'status' => OcrJob::STATUS_LEASED,
                    'adapter' => $adapter,
                    'lease_token' => Str::random(48),
                    'lease_until' => now()->addMinutes($minutes),
                    'attempts' => $job->attempts + 1,
                ]);
            }

            return $jobs->all();
        });
    }

    public function complete(OcrJob $job, string $leaseToken, OcrResult $result, ?string $toolVersion = null): bool
    {
        if ($job->status !== OcrJob::STATUS_LEASED || ! hash_equals((string) $job->lease_token, $leaseToken)) {
            return false;
        }
        $job->update([
            'status' => OcrJob::STATUS_DONE,
            'tool_version' => $toolVersion,
            'result' => $result->toArray(),
            'lease_token' => null,
            'lease_until' => null,
            'error' => null,
        ]);

        return true;
    }

    public function fail(OcrJob $job, string $error, ?string $leaseToken = null): void
    {
        if ($leaseToken !== null && ! hash_equals((string) $job->lease_token, $leaseToken)) {
            return;
        }
        $max = (int) config('documents.ocr_max_attempts', 3);
        $job->update([
            'status' => $job->attempts >= $max ? OcrJob::STATUS_PERMANENT_FAILURE : OcrJob::STATUS_QUEUED,
            'error' => Str::limit($error, 500),
            'lease_token' => null,
            'lease_until' => null,
        ]);
    }
}
