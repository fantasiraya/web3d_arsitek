<?php

namespace App\Domains\Project\Jobs;

use App\Domains\Auth\Models\User;
use App\Domains\Project\Actions\GenerateAiRenderFromCaptureAction;
use App\Domains\Project\Models\ProjectCapture;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class GenerateAiRenderJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 240;

    public bool $failOnTimeout = true;

    public array $backoff = [15, 60];

    public function __construct(
        public string $captureId,
        public string $userId,
        public array $options = []
    ) {}

    public function handle(GenerateAiRenderFromCaptureAction $action): void
    {
        $claimed = ProjectCapture::whereKey($this->captureId)
            ->where('render_status', ProjectCapture::RENDER_QUEUED)
            ->update([
                'render_status' => ProjectCapture::RENDER_PROCESSING,
                'render_progress' => 5,
                'render_error' => null,
                'render_attempts' => DB::raw('render_attempts + 1'),
                'render_started_at' => now(),
                'render_finished_at' => null,
                'updated_at' => now(),
            ]);

        if ($claimed === 0) {
            return;
        }

        $capture = ProjectCapture::with('project')->find($this->captureId);
        if (! $capture) {
            return;
        }

        $user = User::find($this->userId);
        $project = $capture->project;

        if (! $user || ! $project || $project->user_id !== $user->id) {
            $this->markFailed('Pengguna atau proyek untuk render ini tidak lagi valid.');
            $this->fail(new \RuntimeException('Pengguna atau proyek untuk render ini tidak lagi valid.'));

            return;
        }

        [$referenceBinary, $depthBinary] = $this->readInputs($capture);

        $onProgress = function (int $progress): void {
            ProjectCapture::whereKey($this->captureId)
                ->where('render_status', ProjectCapture::RENDER_PROCESSING)
                ->update([
                    'render_progress' => $progress,
                    'updated_at' => now(),
                ]);
        };

        try {
            $action->executeWithBinaries(
                $user,
                $project,
                $capture,
                $this->options,
                $referenceBinary,
                $depthBinary,
                $onProgress
            );
        } catch (Throwable $e) {
            if (! $this->isRetryable($e) || $this->attempts() >= $this->tries) {
                $this->markFailed($e->getMessage());
                $this->deleteInputs();
                $this->fail($e);

                return;
            }

            // Kembalikan ke antrean agar percobaan berikutnya bisa claim ulang.
            ProjectCapture::whereKey($this->captureId)
                ->where('render_status', ProjectCapture::RENDER_PROCESSING)
                ->update([
                    'render_status' => ProjectCapture::RENDER_QUEUED,
                    'render_progress' => 0,
                    'render_error' => null,
                    'render_finished_at' => null,
                    'updated_at' => now(),
                ]);

            throw $e;
        }

        $inputsDir = $capture->render_inputs_path;
        if ($inputsDir) {
            Storage::disk('local')->deleteDirectory($inputsDir);
        }

        ProjectCapture::whereKey($this->captureId)
            ->where('render_status', ProjectCapture::RENDER_PROCESSING)
            ->update([
                'render_status' => ProjectCapture::RENDER_COMPLETED,
                'render_progress' => 100,
                'render_error' => null,
                'render_finished_at' => now(),
                'render_inputs_path' => null,
                'updated_at' => now(),
            ]);
    }

    public function failed(Throwable $exception): void
    {
        $this->markFailed($exception->getMessage());
        $this->deleteInputs();
    }

    protected function markFailed(string $message): void
    {
        ProjectCapture::whereKey($this->captureId)
            ->whereIn('render_status', [ProjectCapture::RENDER_QUEUED, ProjectCapture::RENDER_PROCESSING])
            ->update([
                'render_status' => ProjectCapture::RENDER_FAILED,
                'render_progress' => 0,
                'render_error' => Str::limit($message ?: 'Render AI gagal.', 900),
                'render_finished_at' => now(),
                'updated_at' => now(),
            ]);
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    protected function readInputs(ProjectCapture $capture): array
    {
        $dir = $capture->render_inputs_path;
        if (! $dir) {
            return [null, null];
        }

        $disk = Storage::disk('local');
        $reference = $disk->exists("{$dir}/ref.jpg") ? $disk->get("{$dir}/ref.jpg") : null;
        $depth = $disk->exists("{$dir}/depth.png") ? $disk->get("{$dir}/depth.png") : null;

        return [$reference, $depth];
    }

    protected function deleteInputs(): void
    {
        $dir = ProjectCapture::whereKey($this->captureId)->value('render_inputs_path');
        if (! $dir) {
            return;
        }

        Storage::disk('local')->deleteDirectory($dir);

        ProjectCapture::whereKey($this->captureId)->update(['render_inputs_path' => null]);
    }

    protected function isRetryable(Throwable $exception): bool
    {
        $current = $exception;

        while ($current) {
            if ($current instanceof ConnectionException) {
                return true;
            }

            if ($current instanceof RequestException) {
                $status = $current->response?->status();

                if ($status === 402 || $status === 408 || $status === 429 || $status >= 500) {
                    return true;
                }

                if ($status >= 400 && $status < 500) {
                    return false;
                }
            }

            $current = $current->getPrevious();
        }

        $message = strtolower($exception->getMessage());

        foreach (['429', 'rate limit', 'timeout', 'timed out', 'connection', 'curl error', '502', '503', '504'] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        foreach (['belum disetel', 'tidak dikenali', 'tidak ditemukan', 'unauthorized', 'invalid api key', 'api key'] as $needle) {
            if (str_contains($message, $needle)) {
                return false;
            }
        }

        Log::warning('GenerateAiRenderJob: error tidak dikenal, dicoba ulang.', [
            'capture_id' => $this->captureId,
            'message' => $exception->getMessage(),
        ]);

        return true;
    }
}
