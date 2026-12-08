<?php

use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Phones and handhelds running the Android app. The app makes up its own id once
 * (`X-Device-Id`) and registers on sign-in. Blocking a device signs it out and keeps it
 * out; a device can be locked to one branch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('devices', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 64)->unique();
            $table->string('name', 100);
            $table->string('platform', 20)->default('android');
            $table->string('model', 100)->nullable();
            $table->string('os_version', 50)->nullable();
            $table->string('app_version', 20)->nullable();
            $table->foreignId('branch_id')->nullable()->constrained()->restrictOnDelete(); // locked to this branch
            $table->foreignId('last_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_seen_at')->nullable();
            $table->string('last_ip', 45)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('refresh_tokens', function (Blueprint $table) {
            $table->foreignId('device_id')->nullable()->after('client')->constrained()->nullOnDelete();
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::findOrCreate('devices:manage', 'api');
        Role::where('name', 'admin')->where('guard_name', 'api')->first()?->givePermissionTo('devices:manage');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('name', 'devices:manage')->where('guard_name', 'api')->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Schema::table('refresh_tokens', function (Blueprint $table) {
            $table->dropConstrainedForeignId('device_id');
        });
        Schema::dropIfExists('devices');
    }
};
