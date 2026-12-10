<?php

namespace App\Domains\Project\Controllers;

use App\Domains\Billing\Services\SubscriptionLimitService;
use App\Domains\Project\Actions\DeleteCaptureAction;
use App\Domains\Project\Actions\GenerateVisionPromptAction;
use App\Domains\Project\Actions\SaveCaptureAction;
use App\Domains\Project\Actions\ToggleCaptureVisibilityAction;
use App\Domains\Project\Actions\UpdateCapturePromptAction;
use App\Domains\Project\Actions\UpdateProjectSunSettingsAction;
use App\Domains\Project\Actions\UploadAiRenderedCaptureAction;
use App\Domains\Project\Jobs\GenerateAiRenderJob;
use App\Domains\Project\Models\Project;
use App\Domains\Project\Models\ProjectCapture;
use App\Domains\Project\Requests\StoreCaptureRequest;
use App\Domains\Project\Requests\UpdateCapturePromptRequest;
use App\Domains\Project\Requests\UpdateProjectSunSettingsRequest;
use App\Domains\Project\Requests\UploadAiRenderedCaptureRequest;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ProjectCaptureController extends Controller
{
    public function index(Request $request, string $projectId, SubscriptionLimitService $limitService): JsonResponse
    {
        $project = Project::findOrFail($projectId);
        $user = $request->user();
        $isOwner = $user && $project->user_id === $user->id;

        $query = ProjectCapture::where('project_id', $project->id)
            ->with(['user:id,name,avatar'])
            ->latest();

        // Klien hanya dapat melihat capture yang diizinkan tampil
        if (! $isOwner) {
            $query->where('is_visible_to_clients', true);
        }

        $captures = $query->get();

        $quotaInfo = null;
        if ($isOwner && $user) {
            $maxCaptures = $limitService->getMaxCapturesAllowed($user);
            $totalUserCaptures = ProjectCapture::where('user_id', $user->id)->count();

            $quotaInfo = [
                'max_captures' => $maxCaptures,
                'current_count' => $totalUserCaptures,
                'can_capture' => $maxCaptures === null || $totalUserCaptures < $maxCaptures,
            ];
        }

        return response()->json([
            'data' => $captures,
            'quota' => $quotaInfo,
            'is_owner' => $isOwner,
        ]);
    }

    public function store(StoreCaptureRequest $request, string $projectId, SaveCaptureAction $action): JsonResponse
    {
        $project = Project::findOrFail($projectId);
        $capture = $action->execute($request->user(), $project, $request->validated());

        return response()->json([
            'message' => 'Gambar capture berhasil disimpan.',
            'data' => $capture,
        ], 201);
    }

    public function destroy(Request $request, string $projectId, string $captureId, DeleteCaptureAction $action): JsonResponse
    {
        $project = Project::findOrFail($projectId);
        $capture = ProjectCapture::where('project_id', $project->id)->findOrFail($captureId);

        $action->execute($request->user(), $project, $capture);

        return response()->json([
            'message' => 'Gambar berhasil dihapus.',
        ]);
    }

    public function toggleVisibility(Request $request, string $projectId, string $captureId, ToggleCaptureVisibilityAction $action): JsonResponse
    {
        $project = Project::findOrFail($projectId);
        $capture = ProjectCapture::where('project_id', $project->id)->findOrFail($captureId);

        $isVisible = $request->has('is_visible_to_clients') ? $request->boolean('is_visible_to_clients') : null;
        $updated = $action->execute($request->user(), $project, $capture, $isVisible);

        return response()->json([
            'message' => 'Visibilitas capture berhasil diperbarui.',
            'data' => $updated,
        ]);
    }

    public function update(Request $request, string $projectId, string $captureId): JsonResponse
    {
        $project = Project::findOrFail($projectId);
        $user = $request->user();

        if (! $user || $project->user_id !== $user->id) {
            abort(403, 'Hanya arsitek pemilik proyek yang dapat mengedit gambar.');
        }

        $capture = ProjectCapture::where('project_id', $project->id)->findOrFail($captureId);

        $validated = $request->validate([
            'code' => ['nullable', 'string', 'max:50'],
            'room_name' => ['nullable', 'string', 'max:255'],
            'title' => ['nullable', 'string', 'max:255'],
            'prompt' => ['nullable', 'string'],
            'description' => ['nullable', 'string'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'drawing_sheet_id' => ['nullable', 'uuid', 'exists:drawing_sheets,id'],
            'room_element_id' => ['nullable', 'uuid'],
            'is_visible_to_clients' => ['nullable', 'boolean'],
        ]);

        $capture->update($validated);

        return response()->json([
            'message' => 'Detail gambar berhasil diperbarui.',
            'data' => $capture->fresh(),
        ]);
    }

    public function uploadAiRender(
        UploadAiRenderedCaptureRequest $request,
        string $projectId,
        string $captureId,
        UploadAiRenderedCaptureAction $action
    ): JsonResponse {
        $project = Project::findOrFail($projectId);
        $capture = ProjectCapture::where('project_id', $project->id)->findOrFail($captureId);

        $updated = $action->execute($request->user(), $project, $capture, $request->file('image'));

        return response()->json([
            'message' => 'Gambar render AI berhasil diunggah.',
            'data' => $updated,
        ]);
    }

    public function deleteAiRender(Request $request, string $projectId, string $captureId): JsonResponse
    {
        $project = Project::findOrFail($projectId);
        $user = $request->user();

        if (! $user || $project->user_id !== $user->id) {
            abort(403, 'Hanya arsitek pemilik proyek yang dapat menghapus render AI.');
        }

        $capture = ProjectCapture::where('project_id', $project->id)->findOrFail($captureId);

        if ($capture->ai_rendered_path && Storage::disk('public')->exists($capture->ai_rendered_path)) {
            Storage::disk('public')->delete($capture->ai_rendered_path);
        }

        $capture->update(['ai_rendered_path' => null]);

        return response()->json([
            'message' => 'Gambar render AI berhasil dihapus.',
            'data' => $capture->fresh(),
        ]);
    }

    public function replaceImage(Request $request, string $projectId, string $captureId): JsonResponse
    {
        $project = Project::findOrFail($projectId);
        $user = $request->user();

        if (! $user || $project->user_id !== $user->id) {
            abort(403, 'Hanya arsitek pemilik proyek yang dapat memperbarui gambar.');
        }

        $capture = ProjectCapture::where('project_id', $project->id)->findOrFail($captureId);

        $request->validate([
            'image' => ['required', 'file', 'image', 'max:20480'],
        ]);

        $file = $request->file('image');

        if ($capture->file_path && Storage::disk('public')->exists($capture->file_path)) {
            Storage::disk('public')->delete($capture->file_path);
        }

        $extension = $file->getClientOriginalExtension() ?: 'png';
        $filename = 'capture_'.Str::uuid().'.'.$extension;
        $path = $file->storeAs("projects/{$project->id}/captures", $filename, 'public');

        // Jika ada render AI lama, hapus juga agar visual langsung ter-update ke gambar terbaru
        if ($capture->ai_rendered_path && Storage::disk('public')->exists($capture->ai_rendered_path)) {
            Storage::disk('public')->delete($capture->ai_rendered_path);
        }

        $capture->update([
            'file_path' => $path,
            'file_size_bytes' => $file->getSize(),
            'ai_rendered_path' => null,
        ]);

        return response()->json([
            'message' => 'Gambar berhasil diperbarui.',
            'data' => $capture->fresh(),
        ]);
    }

    public function uploadKeyPlanImage(Request $request, string $projectId, string $captureId): JsonResponse
    {
        $project = Project::findOrFail($projectId);
        $user = $request->user();

        if (! $user || $project->user_id !== $user->id) {
            abort(403, 'Hanya arsitek pemilik proyek yang dapat memperbarui denah 2D ruangan.');
        }

        $capture = ProjectCapture::where('project_id', $project->id)->findOrFail($captureId);

        $request->validate([
            'image' => ['required', 'file', 'image', 'max:20480'],
        ]);

        $file = $request->file('image');

        if ($capture->key_plan_image_path && Storage::disk('public')->exists($capture->key_plan_image_path)) {
            Storage::disk('public')->delete($capture->key_plan_image_path);
        }

        $extension = $file->getClientOriginalExtension() ?: 'png';
        $filename = 'keyplan_'.Str::uuid().'.'.$extension;
        $path = $file->storeAs("projects/{$project->id}/captures/keyplans", $filename, 'public');

        $capture->update([
            'key_plan_image_path' => $path,
        ]);

        return response()->json([
            'message' => 'Denah 2D ruangan berhasil diperbarui.',
            'data' => $capture->fresh(),
        ]);
    }

    public function deleteKeyPlanImage(Request $request, string $projectId, string $captureId): JsonResponse
    {
        $project = Project::findOrFail($projectId);
        $user = $request->user();

        if (! $user || $project->user_id !== $user->id) {
            abort(403, 'Hanya arsitek pemilik proyek yang dapat menghapus denah 2D ruangan.');
        }

        $capture = ProjectCapture::where('project_id', $project->id)->findOrFail($captureId);

        if ($capture->key_plan_image_path && Storage::disk('public')->exists($capture->key_plan_image_path)) {
            Storage::disk('public')->delete($capture->key_plan_image_path);
        }

        $capture->update([
            'key_plan_image_path' => null,
        ]);

        return response()->json([
            'message' => 'Denah 2D ruangan berhasil dihapus, kembali ke denah otomatis.',
            'data' => $capture->fresh(),
        ]);
    }

    public function generateAiRender(
        Request $request,
        string $projectId,
        string $captureId
    ): JsonResponse {
        $project = Project::findOrFail($projectId);

        if (! $request->user() || $project->user_id !== $request->user()->id) {
            abort(403, 'Hanya arsitek pemilik proyek yang dapat melakukan generate render AI.');
        }

        $capture = ProjectCapture::where('project_id', $project->id)->findOrFail($captureId);
        $capture->markRenderStaleIfAbandoned();

        if ($capture->isRenderInFlight()) {
            return response()->json([
                'message' => 'Render AI untuk gambar ini sedang diproses atau dalam antrean.',
            ], 409);
        }

        $validated = $request->validate([
            'image' => ['nullable', 'file', 'image', 'max:20480'],
            'depth_map' => ['nullable', 'file', 'image', 'max:20480'],
            'prompt' => ['nullable', 'string', 'max:5000'],
            'mood' => ['nullable', 'string', 'max:255'],
            'aspect_ratio' => ['nullable', 'string', 'in:16:9,4:3,1:1'],
        ]);

        if ($capture->render_inputs_path) {
            Storage::disk('local')->deleteDirectory($capture->render_inputs_path);
        }

        $inputDir = "ai-render-inputs/{$capture->id}/".Str::uuid();

        if ($request->file('image')) {
            $stored = $request->file('image')->storeAs($inputDir, 'ref.jpg', 'local');
            if (! $stored) {
                Storage::disk('local')->deleteDirectory($inputDir);

                return response()->json(['message' => 'Gagal menyimpan gambar referensi untuk render AI.'], 422);
            }
        }

        if ($request->file('depth_map')) {
            $stored = $request->file('depth_map')->storeAs($inputDir, 'depth.png', 'local');
            if (! $stored) {
                Storage::disk('local')->deleteDirectory($inputDir);

                return response()->json(['message' => 'Gagal menyimpan depth map untuk render AI.'], 422);
            }
        }

        $capture->update([
            'render_status' => ProjectCapture::RENDER_QUEUED,
            'render_progress' => 0,
            'render_error' => null,
            'render_attempts' => 0,
            'render_started_at' => null,
            'render_finished_at' => null,
            'render_inputs_path' => $inputDir,
        ]);

        GenerateAiRenderJob::dispatch(
            $capture->id,
            $request->user()->id,
            Arr::only($validated, ['prompt', 'mood', 'aspect_ratio'])
        );

        return response()->json([
            'message' => 'Render AI dimasukkan ke antrean.',
            'data' => $capture->fresh(),
        ], 202);
    }

    public function renderStatus(Request $request, string $projectId): JsonResponse
    {
        $project = Project::findOrFail($projectId);

        if (! $request->user() || $project->user_id !== $request->user()->id) {
            abort(403, 'Hanya arsitek pemilik proyek yang dapat memantau render AI.');
        }

        $query = ProjectCapture::where('project_id', $project->id)
            ->select([
                'id',
                'room_name',
                'render_status',
                'render_progress',
                'render_error',
                'render_attempts',
                'ai_rendered_path',
                'updated_at',
            ]);

        $ids = $request->input('ids');
        if (is_array($ids) && count($ids) > 0) {
            $query->whereIn('id', $ids);
        }

        if ($request->filled('sheet_id')) {
            $query->where('drawing_sheet_id', $request->query('sheet_id'));
        }

        $rows = $query->get()->map(function (ProjectCapture $capture) {
            $capture->markRenderStaleIfAbandoned();

            return [
                'id' => $capture->id,
                'room_name' => $capture->room_name,
                'render_status' => $capture->render_status,
                'render_progress' => (int) $capture->render_progress,
                'render_error' => $capture->render_error,
                'render_attempts' => (int) $capture->render_attempts,
                'ai_rendered_path' => $capture->ai_rendered_path,
                'ai_rendered_url' => $capture->ai_rendered_url,
                'updated_at' => $capture->updated_at?->toIso8601String(),
                'in_flight' => $capture->isRenderInFlight(),
            ];
        })->values();

        return response()->json(['data' => $rows]);
    }

    public function cancelAiRender(Request $request, string $projectId): JsonResponse
    {
        $project = Project::findOrFail($projectId);

        if (! $request->user() || $project->user_id !== $request->user()->id) {
            abort(403, 'Hanya arsitek pemilik proyek yang dapat menghentikan render AI.');
        }

        $validated = $request->validate([
            'capture_ids' => ['required', 'array', 'min:1'],
            'capture_ids.*' => ['string'],
        ]);

        $captures = ProjectCapture::where('project_id', $project->id)
            ->whereIn('id', $validated['capture_ids'])
            ->where('render_status', ProjectCapture::RENDER_QUEUED)
            ->get();

        $cancelled = [];

        foreach ($captures as $capture) {
            if ($capture->render_inputs_path) {
                Storage::disk('local')->deleteDirectory($capture->render_inputs_path);
            }

            $capture->forceFill([
                'render_status' => ProjectCapture::RENDER_CANCELLED,
                'render_progress' => 0,
                'render_finished_at' => now(),
                'render_inputs_path' => null,
            ])->save();

            $cancelled[] = $capture->id;
        }

        return response()->json([
            'message' => 'Antrean render AI dihentikan.',
            'cancelled' => $cancelled,
            'skipped' => array_values(array_diff($validated['capture_ids'], $cancelled)),
        ]);
    }

    public function updatePrompt(
        UpdateCapturePromptRequest $request,
        string $projectId,
        string $captureId,
        UpdateCapturePromptAction $action
    ): JsonResponse {
        $project = Project::findOrFail($projectId);
        $capture = ProjectCapture::where('project_id', $project->id)->findOrFail($captureId);

        $updated = $action->execute($request->user(), $project, $capture, $request->input('prompt'));

        return response()->json([
            'message' => 'Prompt berhasil diperbarui.',
            'data' => $updated,
        ]);
    }

    public function updateSunSettings(UpdateProjectSunSettingsRequest $request, string $projectId, UpdateProjectSunSettingsAction $action): JsonResponse
    {
        $project = Project::findOrFail($projectId);
        $updated = $action->execute($request->user(), $project, $request->validated());

        return response()->json([
            'message' => 'Pengaturan posisi matahari dan arah utara berhasil disimpan.',
            'data' => [
                'latitude' => $updated->latitude,
                'longitude' => $updated->longitude,
                'north_angle' => $updated->north_angle,
                'solar_date' => $updated->solar_date?->format('Y-m-d'),
            ],
        ]);
    }

    public function generatePrompt(
        Request $request,
        string $projectId,
        GenerateVisionPromptAction $action
    ): JsonResponse {
        $project = Project::findOrFail($projectId);
        $user = $request->user();

        if (! $user || $project->user_id !== $user->id) {
            abort(403, 'Hanya arsitek pemilik proyek yang dapat menggunakan fitur AI Prompt.');
        }

        $validated = $request->validate([
            'image' => ['nullable', 'string'],
            'end_image' => ['nullable', 'string'],
            'prompt_type' => ['nullable', 'string', 'in:image,video'],
            'camera_motion' => ['nullable', 'string'],
            'camera_motions' => ['nullable', 'array'],
            'camera_motions.*' => ['string'],
            'video_target' => ['nullable', 'string'],
            'duration' => ['nullable', 'string'],
            'camera_pace' => ['nullable', 'string'],
            'ambient_mood' => ['nullable', 'string'],
            'lens_style' => ['nullable', 'string'],
            'strict_geometry' => ['nullable', 'boolean'],
            'scene_metadata' => ['nullable', 'array'],
        ]);

        $result = $action->execute($request->user(), $project, $validated);

        return response()->json($result);
    }

    public function download(Request $request, string $projectId, string $captureId)
    {
        $project = Project::findOrFail($projectId);
        $user = $request->user();
        $isOwner = $user && $project->user_id === $user->id;

        $capture = ProjectCapture::where('project_id', $project->id)
            ->where('id', $captureId)
            ->firstOrFail();

        if (! $isOwner && ! $capture->is_visible_to_clients) {
            abort(403, 'Akses gambar tidak diizinkan.');
        }

        if (! Storage::disk('public')->exists($capture->file_path)) {
            abort(404, 'File gambar tidak ditemukan.');
        }

        $roomSlug = Str::slug($capture->room_name ?: 'render');
        $timeSlug = str_replace(':', '-', $capture->captured_hour ?: '12-00');
        $filename = "pitcharch-{$roomSlug}-{$timeSlug}.png";

        return Storage::disk('public')->download($capture->file_path, $filename, [
            'Content-Type' => 'image/png',
        ]);
    }
}
