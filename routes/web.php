<?php

use App\Domains\Chat\Controllers\ChatController;
use App\Domains\Comment\Controllers\CommentController;
use App\Domains\Comment\Controllers\PinCommentController;
use App\Domains\Drawing\Controllers\BookletController;
use App\Domains\Drawing\Controllers\DrawingElementController;
use App\Domains\Drawing\Controllers\DrawingSheetController;
use App\Domains\Project\Controllers\CameraPresetController;
use App\Domains\Project\Controllers\ProjectCaptureController;
use App\Domains\Project\Models\Project;
use App\Domains\Rab\Controllers\RabDocumentController;
use App\Domains\Rab\Controllers\RabItemController;
use App\Domains\Rab\Controllers\RabMappingController;
use App\Domains\Rab\Controllers\RabPriceItemComponentController;
use App\Domains\Rab\Controllers\RabPriceItemController;
use App\Domains\Rab\Controllers\RabTemplateController;
use App\Domains\Rab\Models\RabDocument;
use App\Http\Controllers\Auth\GoogleAuthController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\IndonesiaRegionController;
use App\Http\Controllers\PlansController;
use App\Http\Controllers\Project\ProjectController;
use App\Http\Controllers\Project\ViewerController;
use App\Http\Controllers\ProjectsPageController;
use App\Http\Controllers\TeamsPageController;
use App\Http\Controllers\UserSearchController;
use App\Http\Controllers\VisionStudioController;
use App\Http\Controllers\WelcomeController;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', WelcomeController::class)->name('home');
Route::inertia('/showcase', 'ShowcaseDemo')->name('showcase');

// ── Wilayah Indonesia (publik, cached 24h) ────────────────────────────────────
Route::get('/region/provinces', [IndonesiaRegionController::class, 'provinces']);
Route::get('/region/cities', [IndonesiaRegionController::class, 'cities']);
Route::get('/region/districts', [IndonesiaRegionController::class, 'districts']);
Route::get('/region/villages', [IndonesiaRegionController::class, 'villages']);

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // User email search (for invite suggestions)
    Route::get('/users/search', UserSearchController::class)->name('users.search');

    // Proyek 3D page
    Route::get('/projects', [ProjectsPageController::class, 'index'])->name('projects.index');

    // AI Vision Studio (Image-to-Prompt & Video AI Generator) - Non-free only (Pro & Enterprise)
    Route::middleware(['vision.access'])->group(function () {
        Route::get('/vision-studio', [VisionStudioController::class, 'index'])->name('vision-studio.index');
        Route::post('/vision-studio/generate-prompt', [VisionStudioController::class, 'generatePrompt'])->name('vision-studio.generate-prompt');
        Route::post('/vision-studio/creations', [VisionStudioController::class, 'store'])->name('vision-studio.creations.store');
        Route::patch('/vision-studio/creations/{id}', [VisionStudioController::class, 'update'])->name('vision-studio.creations.update');
        Route::delete('/vision-studio/creations/{id}', [VisionStudioController::class, 'destroy'])->name('vision-studio.creations.destroy');
    });

    // Tim & Klien page
    Route::get('/teams', [TeamsPageController::class, 'index'])->name('teams.index');

    // Riwayat pembelian paket
    Route::get('/billing', [BillingController::class, 'index'])->name('billing.index');
    Route::get('/plans', PlansController::class)->name('plans.index');

    // Project management
    Route::post('/projects', [ProjectController::class, 'store'])->name('projects.store');
    Route::match(['put', 'patch'], '/projects/{project}', [ProjectController::class, 'update'])->name('projects.update');
    Route::delete('/projects/{project}', [ProjectController::class, 'destroy'])->name('projects.destroy');
    Route::post('/projects/{project}/thumbnail', [ProjectController::class, 'updateThumbnail'])->name('projects.thumbnail.update');
    Route::post('/projects/{project}/invite', [ProjectController::class, 'inviteClient'])->name('projects.invite');
    Route::delete('/projects/{project}/clients/{client}', [ProjectController::class, 'revokeClient'])->name('projects.clients.revoke');
    Route::post('/projects/{project}/accept-invitation', [ProjectController::class, 'acceptInvitation'])->name('projects.accept-invitation');
});

require __DIR__.'/settings.php';
require __DIR__.'/admin.php';

Route::middleware(['auth', 'project.access', 'project.revision_limit'])->post('/projects/{project}/comments', [PinCommentController::class, 'store'])->name('projects.comments.store');
Route::middleware(['auth', 'project.access'])->patch('/projects/{project}/comments/{comment}', [PinCommentController::class, 'update'])->name('projects.comments.update');
Route::middleware(['auth', 'project.access'])->patch('/projects/{project}/comments/{comment}/resolve', [PinCommentController::class, 'toggleResolved'])->name('projects.comments.resolve');
Route::middleware(['auth', 'project.access'])->delete('/projects/{project}/comments/{comment}', [PinCommentController::class, 'destroy'])->name('projects.comments.destroy');

// Viewer — akses dikontrol langsung di ViewerController (owner + client + super_admin)
Route::middleware(['auth'])->get('/projects/{project}/viewer', [ViewerController::class, 'show'])->name('projects.viewer');

Route::middleware(['auth', 'project.access'])->get('/projects/{project}/comments', [CommentController::class, 'index'])->name('projects.comments.index');

// ── Camera Presets ──
Route::middleware(['auth', 'project.access'])->group(function () {
    Route::get('/projects/{project}/camera-presets', [CameraPresetController::class, 'index'])->name('projects.camera-presets.index');
    Route::post('/projects/{project}/camera-presets', [CameraPresetController::class, 'store'])->name('projects.camera-presets.store');
    Route::delete('/projects/{project}/camera-presets/{preset}', [CameraPresetController::class, 'destroy'])->name('projects.camera-presets.destroy');

    // ── Captures & Sun Simulation ──
    Route::get('/projects/{project}/captures', [ProjectCaptureController::class, 'index'])->name('projects.captures.index');
    Route::post('/projects/{project}/captures', [ProjectCaptureController::class, 'store'])->name('projects.captures.store');
    Route::get('/projects/{project}/captures/{capture}/download', [ProjectCaptureController::class, 'download'])->name('projects.captures.download');
    Route::delete('/projects/{project}/captures/{capture}', [ProjectCaptureController::class, 'destroy'])->name('projects.captures.destroy');
    Route::patch('/projects/{project}/captures/{capture}', [ProjectCaptureController::class, 'update'])->name('projects.captures.update');
    Route::patch('/projects/{project}/captures/{capture}/toggle-visibility', [ProjectCaptureController::class, 'toggleVisibility'])->name('projects.captures.toggle-visibility');
    Route::patch('/projects/{project}/captures/{capture}/prompt', [ProjectCaptureController::class, 'updatePrompt'])->name('projects.captures.prompt.update');
    Route::post('/projects/{project}/captures/generate-prompt', [ProjectCaptureController::class, 'generatePrompt'])->name('projects.captures.generate-prompt');
    Route::post('/projects/{project}/captures/{capture}/ai-render', [ProjectCaptureController::class, 'uploadAiRender'])->name('projects.captures.ai-render.upload');
    Route::post('/projects/{project}/captures/{capture}/generate-ai', [ProjectCaptureController::class, 'generateAiRender'])->name('projects.captures.ai-render.generate');
    Route::get('/projects/{project}/captures/render-status', [ProjectCaptureController::class, 'renderStatus'])->name('projects.captures.render-status');
    Route::post('/projects/{project}/captures/cancel-ai-render', [ProjectCaptureController::class, 'cancelAiRender'])->name('projects.captures.cancel-ai-render');
    Route::delete('/projects/{project}/captures/{capture}/ai-render', [ProjectCaptureController::class, 'deleteAiRender'])->name('projects.captures.ai-render.delete');
    Route::post('/projects/{project}/captures/{capture}/image', [ProjectCaptureController::class, 'replaceImage'])->name('projects.captures.image.replace');
    Route::post('/projects/{project}/captures/{capture}/key-plan-image', [ProjectCaptureController::class, 'uploadKeyPlanImage'])->name('projects.captures.key-plan-image.upload');
    Route::delete('/projects/{project}/captures/{capture}/key-plan-image', [ProjectCaptureController::class, 'deleteKeyPlanImage'])->name('projects.captures.key-plan-image.delete');
    Route::patch('/projects/{project}/sun-settings', [ProjectCaptureController::class, 'updateSunSettings'])->name('projects.sun-settings.update');
});

// ── RAB & Lembar Kerja ──
Route::middleware(['auth', 'verified', 'rab.access'])->group(function () {
    // Master harga satuan (milik user, tidak terikat project)
    Route::get('/rab/price-items', [RabPriceItemController::class, 'index'])->name('rab.price-items.index');
    Route::post('/rab/price-items', [RabPriceItemController::class, 'store'])->name('rab.price-items.store');
    Route::put('/rab/price-items/{priceItem}', [RabPriceItemController::class, 'update'])->name('rab.price-items.update');
    Route::delete('/rab/price-items/{priceItem}', [RabPriceItemController::class, 'destroy'])->name('rab.price-items.destroy');

    // AHSP — Komponen analisa per harga satuan
    Route::get('/rab/price-items/{priceItem}/components', [RabPriceItemComponentController::class, 'show'])->name('rab.price-items.components');
    Route::post('/rab/price-items/{priceItem}/components', [RabPriceItemComponentController::class, 'store'])->name('rab.price-items.components.store');
    Route::put('/rab/price-items/{priceItem}/components/{component}', [RabPriceItemComponentController::class, 'update'])->name('rab.price-items.components.update');
    Route::delete('/rab/price-items/{priceItem}/components/{component}', [RabPriceItemComponentController::class, 'destroy'])->name('rab.price-items.components.destroy');
    Route::patch('/rab/price-items/{priceItem}/overhead', [RabPriceItemComponentController::class, 'updateOverhead'])->name('rab.price-items.overhead');

    // Mapping rules (nama objek → harga satuan) — dipakai Fase B & C
    Route::get('/rab/mappings', [RabMappingController::class, 'index'])->name('rab.mappings.index');
    Route::post('/rab/mappings', [RabMappingController::class, 'store'])->name('rab.mappings.store');
    Route::put('/rab/mappings/{mapping}', [RabMappingController::class, 'update'])->name('rab.mappings.update');
    Route::delete('/rab/mappings/{mapping}', [RabMappingController::class, 'destroy'])->name('rab.mappings.destroy');

    // Template RAB (milik user, tidak terikat project)
    Route::get('/rab/templates', [RabTemplateController::class, 'index'])->name('rab.templates.index');
    Route::post('/rab/templates', [RabTemplateController::class, 'store'])->name('rab.templates.store');
    Route::get('/rab/templates/{template}', [RabTemplateController::class, 'show'])->name('rab.templates.show');
    Route::put('/rab/templates/{template}', [RabTemplateController::class, 'update'])->name('rab.templates.update');
    Route::delete('/rab/templates/{template}', [RabTemplateController::class, 'destroy'])->name('rab.templates.destroy');
    // Item template
    Route::post('/rab/templates/{template}/items', [RabTemplateController::class, 'addItem'])->name('rab.templates.items.store');
    Route::delete('/rab/templates/{template}/items/{item}', [RabTemplateController::class, 'removeItem'])->name('rab.templates.items.destroy');
    Route::patch('/rab/templates/{template}/items/reorder', [RabTemplateController::class, 'reorderItems'])->name('rab.templates.items.reorder');

    // Dokumen RAB (terikat project)
    Route::get('/projects/{project}/rab', [RabDocumentController::class, 'index'])->name('rab.index');
    Route::post('/projects/{project}/rab', [RabDocumentController::class, 'store'])->name('rab.store');
    Route::post('/projects/{project}/rab/from-worksheet', [RabDocumentController::class, 'generateFromWorksheet'])->name('rab.generate-from-worksheet');
    Route::get('/projects/{project}/rab/{rab}', [RabDocumentController::class, 'show'])->name('rab.show');
    Route::put('/projects/{project}/rab/{rab}', [RabDocumentController::class, 'update'])->name('rab.update');
    Route::delete('/projects/{project}/rab/{rab}', [RabDocumentController::class, 'destroy'])->name('rab.destroy');
    Route::post('/projects/{project}/rab/{rab}/finalize', [RabDocumentController::class, 'finalize'])->name('rab.finalize');
    Route::post('/projects/{project}/rab/{rab}/reopen', [RabDocumentController::class, 'reopen'])->name('rab.reopen');
    Route::patch('/projects/{project}/rab/{rab}/visibility', [RabDocumentController::class, 'toggleVisibility'])->name('rab.visibility');

    // Import Quantity Take-off (Fase B) — 3 step
    Route::post('/projects/{project}/rab/{rab}/import/preview', [RabDocumentController::class, 'previewImport'])->name('rab.import.preview');
    Route::post('/projects/{project}/rab/{rab}/import/dry-run', [RabDocumentController::class, 'dryRunImport'])->name('rab.import.dry-run');
    Route::post('/projects/{project}/rab/{rab}/import', [RabDocumentController::class, 'import'])->name('rab.import');
    Route::get('/projects/{project}/rab/{rab}/import', fn (Request $req, $project, $rab) => Inertia::render('Rab/Import', [
        'project' => Project::findOrFail($project)->only('id', 'title', 'slug'),
        'document' => RabDocument::findOrFail($rab),
    ])
    )->name('rab.import.page');

    // Estimasi dari .glb (Fase C)
    Route::get('/projects/{project}/rab/{rab}/glb-estimator', [RabDocumentController::class, 'glbEstimatorPage'])->name('rab.glb-estimator');
    Route::post('/projects/{project}/rab/{rab}/from-glb', [RabDocumentController::class, 'fromGlb'])->name('rab.from-glb');

    // Export RAB ke Excel
    Route::get('/projects/{project}/rab/{rab}/export', [RabDocumentController::class, 'export'])->name('rab.export');

    // Item RAB (terikat dokumen RAB)
    Route::post('/projects/{project}/rab/{rab}/items', [RabItemController::class, 'store'])->name('rab.items.store');
    Route::put('/projects/{project}/rab/{rab}/items/{item}', [RabItemController::class, 'update'])->name('rab.items.update');
    Route::delete('/projects/{project}/rab/{rab}/items/{item}', [RabItemController::class, 'destroy'])->name('rab.items.destroy');
});

// ── Drawing 2D — Lembar Kerja CAD (Enterprise Gating) ──
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/drawings', [DrawingSheetController::class, 'index'])->name('drawings.index');
    Route::post('/drawings', [DrawingSheetController::class, 'store'])->name('drawings.store');
    Route::get('/drawings/{sheet}', [DrawingSheetController::class, 'editor'])->name('drawings.editor');
    Route::patch('/drawings/{sheet}', [DrawingSheetController::class, 'update'])->name('drawings.update');
    Route::delete('/drawings/{sheet}', [DrawingSheetController::class, 'destroy'])->name('drawings.destroy');
    Route::post('/drawings/{sheet}/sync', [DrawingElementController::class, 'sync'])->name('drawings.sync');
    Route::post('/drawings/{sheet}/sync-captures', [DrawingSheetController::class, 'syncCaptures'])->name('drawings.sync-captures');
    Route::post('/drawings/{sheet}/image', [DrawingSheetController::class, 'uploadImage'])->name('drawings.image.upload');
    Route::delete('/drawings/{sheet}/image', [DrawingSheetController::class, 'deleteImage'])->name('drawings.image.delete');
    Route::get('/drawings/{sheet}/export-dxf', [DrawingSheetController::class, 'exportDxf'])->name('drawings.export-dxf');
    Route::match(['get', 'post'], '/drawings/{sheet}/export-svg', [DrawingSheetController::class, 'exportSvg'])->name('drawings.export-svg');
    Route::get('/projects/{project}/booklet', [BookletController::class, 'show'])->name('projects.booklet');

    // ── Gambar Kerja & Potong (Shop Drawing & Cutting List) ──
    Route::get('/shop-drawings', [DrawingSheetController::class, 'shopIndex'])->name('shop-drawings.index');
    Route::post('/shop-drawings', [DrawingSheetController::class, 'storeShopDrawing'])->name('shop-drawings.store');
    Route::get('/shop-drawings/{sheet}', [DrawingSheetController::class, 'shopEditor'])->name('shop-drawings.editor');
    Route::delete('/shop-drawings/{sheet}', [DrawingSheetController::class, 'destroy'])->name('shop-drawings.destroy');
    Route::post('/shop-drawings/{sheet}/image', [DrawingSheetController::class, 'uploadImage'])->name('shop-drawings.image.upload');
    Route::delete('/shop-drawings/{sheet}/image', [DrawingSheetController::class, 'deleteImage'])->name('shop-drawings.image.delete');
});

// ── Chat realtime routes ──
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/projects/{project}/chat', [ChatController::class, 'index'])->name('projects.chat.index');
    Route::post('/projects/{project}/chat', [ChatController::class, 'store'])->name('projects.chat.store');
    Route::patch('/projects/{project}/chat/read', [ChatController::class, 'markRead'])->name('projects.chat.read');
});

Route::middleware('guest')->group(function () {
    Route::get('/auth/google', [GoogleAuthController::class, 'redirect'])->name('google.redirect');
    Route::get('/auth/google/callback', [GoogleAuthController::class, 'callback'])->name('google.callback');
});

// ── Checkout routes — specific routes HARUS sebelum wildcard {plan} ──
// Midtrans webhook — tidak butuh auth/CSRF
Route::post('/checkout/midtrans/notification', [CheckoutController::class, 'notification'])
    ->name('checkout.notification')
    ->withoutMiddleware([VerifyCsrfToken::class]);
// Payment callback dari Snap onSuccess (client-side)
Route::middleware(['auth'])->post('/checkout/payment-callback', [CheckoutController::class, 'paymentCallback'])
    ->name('checkout.payment-callback');
// Halaman pending transfer
Route::get('/checkout/pending/{transaction}', [CheckoutController::class, 'pending'])->name('checkout.pending');
// Wildcard plan — harus paling terakhir
Route::get('/checkout/{plan}', [CheckoutController::class, 'show'])->name('checkout.show');
Route::middleware(['auth'])->post('/checkout/{plan}/order', [CheckoutController::class, 'order'])->name('checkout.order');
