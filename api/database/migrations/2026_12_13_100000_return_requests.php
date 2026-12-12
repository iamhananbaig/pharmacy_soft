<?php

use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Returns need a manager's approval, like voids: staff ask (`return_requests`), someone with
 * `sales:return-approve` approves — only then is the return made (stock back, refund). Every role
 * that approves voids gets it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('return_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->foreignId('sale_id')->constrained()->restrictOnDelete();
            $t->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $t->uuid('client_ref')->nullable(); // becomes the return's client_ref (safe to approve twice)
            $t->string('reason', 255);
            $t->string('refund_method', 20)->nullable(); // null = the default (on account if the sale was, else cash)
            $t->json('items'); // [{ sale_item_id, base_qty }]
            $t->bigInteger('amount'); // estimated refund when asked
            $t->enum('status', ['pending', 'approved', 'rejected', 'cancelled'])->default('pending');
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('review_note', 255)->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->foreignId('sale_return_id')->nullable()->constrained()->restrictOnDelete();
            $t->timestamps();
            $t->index(['branch_id', 'status']);
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::findOrCreate('sales:return-approve', 'api');
        foreach (Role::where('guard_name', 'api')->get() as $role) {
            if ($role->hasPermissionTo('sales:void-approve')) {
                $role->givePermissionTo('sales:return-approve');
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('return_requests');
        Permission::where('name', 'sales:return-approve')->where('guard_name', 'api')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
