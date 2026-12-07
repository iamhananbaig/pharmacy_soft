<?php

use App\Http\Controllers\Api\ActivityLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BranchController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\SettingController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/*
 * Everything is under /api/v1. `permission:a|b` = any of; super-admins pass every check.
 * `branch` = works inside the branch sent in X-Branch-Id (see EnsureBranchAccess).
 */

Route::middleware('throttle:auth')->group(function () {
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/refresh', [AuthController::class, 'refresh']);
});

/** Docker healthcheck: app + database. @unauthenticated */
Route::get('/health', function () {
    DB::select('select 1');

    return ['status' => 'ok'];
});

Route::middleware('auth:api')->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::put('/auth/password', [AuthController::class, 'changePassword'])->middleware('throttle:auth');
    Route::get('/auth/sessions', [AuthController::class, 'sessions']);
    Route::delete('/auth/sessions/{id}', [AuthController::class, 'revokeSession']);

    // Staff
    Route::get('/users', [UserController::class, 'index'])->middleware('permission:users:view');
    Route::get('/users/{user}', [UserController::class, 'show'])->middleware('permission:users:view');
    Route::post('/users', [UserController::class, 'store'])->middleware('permission:users:create');
    Route::put('/users/{user}', [UserController::class, 'update'])->middleware('permission:users:edit');
    Route::put('/users/{user}/password', [UserController::class, 'resetPassword'])->middleware('permission:users:edit');
    Route::get('/users/{user}/sessions', [UserController::class, 'sessions'])->middleware('permission:sessions:manage');
    Route::delete('/users/{user}/sessions', [UserController::class, 'revokeSessions'])->middleware('permission:sessions:manage');

    // Roles & permissions
    Route::get('/roles', [RoleController::class, 'index'])->middleware('permission:roles:manage|users:create|users:edit');
    Route::get('/permissions', [RoleController::class, 'permissions'])->middleware('permission:roles:manage');
    Route::post('/roles', [RoleController::class, 'store'])->middleware('permission:roles:manage');
    Route::put('/roles/{role}', [RoleController::class, 'update'])->middleware('permission:roles:manage');
    Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->middleware('permission:roles:manage');

    // Branches
    Route::get('/branches', [BranchController::class, 'index']);
    Route::get('/branches/current', [BranchController::class, 'current'])->middleware('branch');
    Route::get('/branches/{branch}', [BranchController::class, 'show'])->middleware('permission:branches:manage');
    Route::post('/branches', [BranchController::class, 'store'])->middleware('permission:branches:manage');
    Route::put('/branches/{branch}', [BranchController::class, 'update'])->middleware('permission:branches:manage');

    // Settings
    Route::get('/settings', [SettingController::class, 'index'])->middleware('permission:settings:view|settings:edit');
    Route::put('/settings/{key}', [SettingController::class, 'update'])->middleware('permission:settings:edit');

    // Activity log
    Route::get('/activity', [ActivityLogController::class, 'index'])->middleware('permission:activity:view');
});
