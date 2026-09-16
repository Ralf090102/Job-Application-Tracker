<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\AutoApplyCandidateController;
use App\Http\Controllers\AutoApplyIngestController;
use App\Http\Controllers\JobApplicationController;
use App\Http\Controllers\JobPostingExtractionController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Phase 1 (Roadmap.md): smallest possible slice proving Laravel -> React works
// across origins. Nothing behind auth yet, no real data — just a fixed
// response the frontend can prove it actually fetched over HTTP.
Route::get('/ping', function () {
    return response()->json(['message' => 'pong']);
});

// Also doubles as the frontend's "am I logged in?" check on page load.
Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

// Phase 6: session/cookie login — deliberately public (you can't log in
// while already required to be logged in). The frontend must hit
// GET /sanctum/csrf-cookie (Sanctum's own route) before either of these.
Route::post('/login', [AuthController::class, 'login']);
Route::post('/logout', [AuthController::class, 'logout']);

// Phase 5: raw posting text in, structured (unsaved) fields out. Declared
// before the apiResource below on principle — a static path shouldn't rely
// on not colliding with the resource's wildcard route, even though POST
// here doesn't actually overlap any apiResource-registered method.
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/job-applications/extract', [JobPostingExtractionController::class, 'store']);

    // Phase 3: index/store/show/update/destroy, all under /api/job-applications.
    Route::apiResource('job-applications', JobApplicationController::class);
});

// v2 Phase 2: machine-to-machine — n8n calls JSearch itself then POSTs raw
// results here (Architecture, JAT-Roadmap-AutoApply.md). Guarded by a
// shared-secret header, not Sanctum — this isn't the browser SPA.
Route::middleware('auto-apply.token')->post('/auto-apply/ingest', [AutoApplyIngestController::class, 'store']);

// v2 Phase 5: the jat-review-queue Claude Code skill's API surface
// (.claude/skills/jat-review-queue/SKILL.md) — list candidates waiting on
// human review, reject one, submit one. Same shared-secret guard as ingest
// above, deliberately: this is a local Claude Code session calling its own
// backend, not the browser SPA or a second machine-to-machine caller, so
// there's no reason to mint a second secret for it.
Route::middleware('auto-apply.token')->prefix('auto-apply')->group(function () {
    // v2 Phase 6: checked by the skill before ever driving a real Indeed
    // submission, not just discovered via a 429 after the fact.
    Route::get('/candidates/cap-status', [AutoApplyCandidateController::class, 'capStatus']);
    Route::get('/candidates', [AutoApplyCandidateController::class, 'index']);
    Route::post('/candidates/{candidate}/reject', [AutoApplyCandidateController::class, 'reject']);
    Route::post('/candidates/{candidate}/submit', [AutoApplyCandidateController::class, 'submit']);
    Route::post('/candidates/{candidate}/skip-external-ats', [AutoApplyCandidateController::class, 'skipExternalAts']);
});
