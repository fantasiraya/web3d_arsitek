<?php

use App\Domains\Auth\Models\User;
use App\Domains\Project\Jobs\GenerateAiRenderJob;
use App\Domains\Project\Models\Project;
use App\Domains\Project\Models\ProjectCapture;
use App\Domains\Project\Models\ProjectClient;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
});

function aiRenderCapture(Project $project, User $owner, array $attributes = []): ProjectCapture
{
    return ProjectCapture::create(array_merge([
        'project_id' => $project->id,
        'user_id' => $owner->id,
        'room_name' => 'Ruang Tamu',
        'captured_hour' => '12:00',
        'file_path' => "projects/{$project->id}/captures/test.png",
    ], $attributes));
}

test('owner enqueues an AI render job and marks capture as queued', function () {
    Queue::fake();

    $owner = User::factory()->create(['email_verified_at' => now()]);
    $project = Project::factory()->create(['user_id' => $owner->id]);
    $capture = aiRenderCapture($project, $owner);

    $response = $this->actingAs($owner)->post(route('projects.captures.ai-render.generate', [
        'project' => $project->id,
        'capture' => $capture->id,
    ]), [
        'image' => UploadedFile::fake()->image('ref.jpg', 800, 600),
        'depth_map' => UploadedFile::fake()->image('depth.png', 800, 600),
        'prompt' => 'Ruang tamu modern',
        'mood' => 'natural bright daylight',
        'aspect_ratio' => '16:9',
    ], ['Accept' => 'application/json']);

    $response->assertStatus(202);
    $response->assertJsonPath('data.render_status', ProjectCapture::RENDER_QUEUED);

    $capture->refresh();
    expect($capture->render_status)->toBe(ProjectCapture::RENDER_QUEUED)
        ->and($capture->render_progress)->toBe(0)
        ->and($capture->render_inputs_path)->not->toBeNull();

    Storage::disk('local')->assertExists($capture->render_inputs_path.'/ref.jpg');
    Storage::disk('local')->assertExists($capture->render_inputs_path.'/depth.png');

    Queue::assertPushed(GenerateAiRenderJob::class, function (GenerateAiRenderJob $job) use ($capture) {
        return $job->captureId === $capture->id
            && $job->options['prompt'] === 'Ruang tamu modern';
    });
});

test('duplicate generate request is rejected while render is in flight', function () {
    Queue::fake();

    $owner = User::factory()->create(['email_verified_at' => now()]);
    $project = Project::factory()->create(['user_id' => $owner->id]);
    $capture = aiRenderCapture($project, $owner, [
        'render_status' => ProjectCapture::RENDER_PROCESSING,
        'render_progress' => 60,
    ]);

    $response = $this->actingAs($owner)->post(route('projects.captures.ai-render.generate', [
        'project' => $project->id,
        'capture' => $capture->id,
    ]), [], ['Accept' => 'application/json']);

    $response->assertStatus(409);
    Queue::assertNotPushed(GenerateAiRenderJob::class);
});

test('non-owner cannot enqueue an AI render', function () {
    Queue::fake();

    $owner = User::factory()->create(['email_verified_at' => now()]);
    $other = User::factory()->create(['email_verified_at' => now()]);
    $project = Project::factory()->create(['user_id' => $owner->id]);
    $capture = aiRenderCapture($project, $owner);

    ProjectClient::factory()->create([
        'project_id' => $project->id,
        'user_id' => $other->id,
        'email' => $other->email,
        'status' => 'accepted',
    ]);

    $response = $this->actingAs($other)->post(route('projects.captures.ai-render.generate', [
        'project' => $project->id,
        'capture' => $capture->id,
    ]), [], ['Accept' => 'application/json']);

    $response->assertStatus(403);
    Queue::assertNotPushed(GenerateAiRenderJob::class);
});

test('render status endpoint returns requested captures and marks abandoned renders as failed', function () {
    $owner = User::factory()->create(['email_verified_at' => now()]);
    $project = Project::factory()->create(['user_id' => $owner->id]);
    $active = aiRenderCapture($project, $owner, [
        'room_name' => 'Dapur',
        'render_status' => ProjectCapture::RENDER_PROCESSING,
        'render_progress' => 60,
    ]);
    $stale = aiRenderCapture($project, $owner, [
        'room_name' => 'Kamar',
        'render_status' => ProjectCapture::RENDER_QUEUED,
        'render_progress' => 0,
    ]);

    ProjectCapture::whereKey($stale->id)->update(['updated_at' => now()->subMinutes(20)]);

    $response = $this->actingAs($owner)->get(route('projects.captures.render-status', [
        'project' => $project->id,
        'ids' => [$active->id, $stale->id],
    ]), ['Accept' => 'application/json']);

    $response->assertStatus(200);
    $response->assertJsonCount(2, 'data');
    $response->assertJsonFragment([
        'id' => $active->id,
        'render_status' => ProjectCapture::RENDER_PROCESSING,
        'render_progress' => 60,
        'in_flight' => true,
    ]);
    $response->assertJsonFragment([
        'id' => $stale->id,
        'render_status' => ProjectCapture::RENDER_FAILED,
        'in_flight' => false,
    ]);

    expect($stale->fresh()->render_error)->toContain('Worker queue tidak merespons');
});

test('render status endpoint is owner only', function () {
    $owner = User::factory()->create(['email_verified_at' => now()]);
    $client = User::factory()->create(['email_verified_at' => now()]);
    $project = Project::factory()->create(['user_id' => $owner->id]);

    ProjectClient::factory()->create([
        'project_id' => $project->id,
        'user_id' => $client->id,
        'email' => $client->email,
        'status' => 'accepted',
    ]);

    $this->actingAs($client)
        ->get(route('projects.captures.render-status', $project->id), ['Accept' => 'application/json'])
        ->assertStatus(403);
});

test('cancel only stops queued renders and removes their temporary inputs', function () {
    $owner = User::factory()->create(['email_verified_at' => now()]);
    $project = Project::factory()->create(['user_id' => $owner->id]);

    $queued = aiRenderCapture($project, $owner, [
        'render_status' => ProjectCapture::RENDER_QUEUED,
        'render_inputs_path' => "ai-render-inputs/{$project->id}/queued",
    ]);
    $processing = aiRenderCapture($project, $owner, [
        'render_status' => ProjectCapture::RENDER_PROCESSING,
        'render_progress' => 60,
    ]);

    Storage::disk('local')->put("ai-render-inputs/{$project->id}/queued/ref.jpg", 'ref');

    $response = $this->actingAs($owner)->post(route('projects.captures.cancel-ai-render', [
        'project' => $project->id,
    ]), [
        'capture_ids' => [$queued->id, $processing->id],
    ], ['Accept' => 'application/json']);

    $response->assertStatus(200);
    $response->assertJsonPath('cancelled', [$queued->id]);

    expect($queued->fresh()->render_status)->toBe(ProjectCapture::RENDER_CANCELLED)
        ->and($processing->fresh()->render_status)->toBe(ProjectCapture::RENDER_PROCESSING);

    Storage::disk('local')->assertMissing("ai-render-inputs/{$project->id}/queued/ref.jpg");
});
