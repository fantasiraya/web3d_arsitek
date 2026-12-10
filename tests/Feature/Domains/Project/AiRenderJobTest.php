<?php

use App\Domains\Auth\Models\User;
use App\Domains\Project\Actions\GenerateAiRenderFromCaptureAction;
use App\Domains\Project\Jobs\GenerateAiRenderJob;
use App\Domains\Project\Models\Project;
use App\Domains\Project\Models\ProjectCapture;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');

    config([
        'services.image_render.provider' => 'gemini',
        'services.image_render.model' => 'gemini-3.1-flash-image',
        'services.vision_ai.providers.gemini.api_key' => 'test-key',
    ]);
});

function queuedAiRenderCapture(array $attributes = []): array
{
    $owner = User::factory()->create(['email_verified_at' => now()]);
    $project = Project::factory()->create(['user_id' => $owner->id]);

    $capture = ProjectCapture::create(array_merge([
        'project_id' => $project->id,
        'user_id' => $owner->id,
        'room_name' => 'Ruang Makan',
        'captured_hour' => '12:00',
        'file_path' => "projects/{$project->id}/captures/test.png",
    ], $attributes));

    $dir = "ai-render-inputs/{$capture->id}/test";
    Storage::disk('local')->put("{$dir}/ref.jpg", 'reference-binary');
    Storage::disk('local')->put("{$dir}/depth.png", 'depth-binary');

    $capture->update([
        'render_status' => ProjectCapture::RENDER_QUEUED,
        'render_progress' => 0,
        'render_inputs_path' => $dir,
    ]);

    return [$capture, $owner, $project];
}

function runAiRenderJob(string $captureId, string $userId): GenerateAiRenderJob
{
    $job = new GenerateAiRenderJob($captureId, $userId, [
        'prompt' => 'Ruang makan modern',
        'mood' => 'natural bright daylight',
        'aspect_ratio' => '16:9',
    ]);

    $job->handle(app(GenerateAiRenderFromCaptureAction::class));

    return $job;
}

function fakeGeminiImageResponse(): void
{
    Http::fake([
        'generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [[
                'content' => [
                    'parts' => [[
                        'inlineData' => ['data' => base64_encode('generated-image-binary')],
                    ]],
                ],
            ]],
        ], 200),
        '*' => Http::response(['data' => ['url' => 'https://tmpfiles.org/fake']], 200),
    ]);
}

test('job renders successfully and marks capture completed', function () {
    fakeGeminiImageResponse();

    [$capture, $owner] = queuedAiRenderCapture();

    runAiRenderJob($capture->id, $owner->id);

    $capture->refresh();

    expect($capture->render_status)->toBe(ProjectCapture::RENDER_COMPLETED)
        ->and($capture->render_progress)->toBe(100)
        ->and($capture->render_attempts)->toBe(1)
        ->and($capture->render_finished_at)->not->toBeNull()
        ->and($capture->render_inputs_path)->toBeNull()
        ->and($capture->ai_rendered_path)->not->toBeNull();

    Storage::disk('public')->assertExists($capture->ai_rendered_path);
    Storage::disk('local')->assertMissing("ai-render-inputs/{$capture->id}/test/ref.jpg");
});

test('transient provider error resets capture to queued so the worker can retry', function () {
    Http::fake([
        '*' => Http::response(['error' => ['message' => 'Internal server error']], 500),
    ]);

    [$capture, $owner] = queuedAiRenderCapture();

    expect(fn () => runAiRenderJob($capture->id, $owner->id))
        ->toThrow(RuntimeException::class);

    $capture->refresh();

    expect($capture->render_status)->toBe(ProjectCapture::RENDER_QUEUED)
        ->and($capture->render_attempts)->toBe(1)
        ->and($capture->render_inputs_path)->not->toBeNull();

    Storage::disk('local')->assertExists($capture->render_inputs_path.'/ref.jpg');
});

test('non-retryable provider error marks capture as failed', function () {
    Http::fake([
        '*' => Http::response(['error' => ['message' => 'Invalid API key']], 401),
    ]);

    [$capture, $owner] = queuedAiRenderCapture();

    runAiRenderJob($capture->id, $owner->id);

    $capture->refresh();

    expect($capture->render_status)->toBe(ProjectCapture::RENDER_FAILED)
        ->and($capture->render_error)->toContain('Invalid API key')
        ->and($capture->render_inputs_path)->toBeNull();
});

test('cancelled capture is skipped without calling the provider', function () {
    Http::fake();

    [$capture, $owner] = queuedAiRenderCapture([
        'render_status' => ProjectCapture::RENDER_CANCELLED,
    ]);
    $capture->update(['render_status' => ProjectCapture::RENDER_CANCELLED]);

    runAiRenderJob($capture->id, $owner->id);

    expect($capture->fresh()->render_status)->toBe(ProjectCapture::RENDER_CANCELLED);
    Http::assertNothingSent();
});

test('failed handler records the terminal error and cleans temporary inputs', function () {
    [$capture, $owner] = queuedAiRenderCapture([
        'render_status' => ProjectCapture::RENDER_PROCESSING,
        'render_progress' => 60,
    ]);

    $job = new GenerateAiRenderJob($capture->id, $owner->id);
    $job->failed(new RuntimeException('Job timeout setelah 240 detik'));

    $capture->refresh();

    expect($capture->render_status)->toBe(ProjectCapture::RENDER_FAILED)
        ->and($capture->render_error)->toContain('Job timeout')
        ->and($capture->render_progress)->toBe(0)
        ->and($capture->render_inputs_path)->toBeNull();
});
