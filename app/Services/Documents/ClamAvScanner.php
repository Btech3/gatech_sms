<?php

namespace App\Services\Documents;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ClamAvScanner
{
    public function assertClean(UploadedFile $file): void
    {
        $binary = config('services.clamav.binary');
        $path = $file->getRealPath();

        if (! function_exists('proc_open')
            || ! is_string($binary)
            || trim($binary) === ''
            || ! is_string($path)) {
            throw new HttpException(503, 'Document malware scanning is not configured.');
        }

        $pipes = [];
        $process = proc_open(
            [$binary, '--no-summary', $path],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
        );

        if (! is_resource($process)) {
            throw new HttpException(503, 'Document malware scanning is unavailable.');
        }

        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        if ($exitCode === 1) {
            throw ValidationException::withMessages([
                'file' => ['The uploaded document failed malware scanning.'],
            ]);
        }

        if ($exitCode !== 0) {
            Log::error('ClamAV document scan failed.', [
                'exit_code' => $exitCode,
                'output' => trim((string) $output),
                'error' => trim((string) $error),
            ]);
            throw new HttpException(503, 'Document malware scanning could not complete.');
        }
    }
}
