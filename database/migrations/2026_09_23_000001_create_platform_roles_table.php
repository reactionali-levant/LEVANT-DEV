<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Roles become records.
 *
 * Until now a role existed only because rows in `platform_role_permissions`
 * mentioned its key, and the list of legal keys was a PHP constant. That is
 * why a new role meant a deployment. This table is the registry: a stable
 * `key` (what `users.role` already stores — nothing that reads that column
 * changes meaning), an Arabic `name`, and the two flags the admin page needs.
 *
 * ## Backfill, never reassignment
 *
 * The six shipped roles are inserted as SYSTEM roles with the labels the SPA
 * already shows. Any other key found in `users`, `user_invites` or
 * `platform_role_permissions` — there should be none — is inserted as an
 * active custom role named after its key, so nobody who holds it loses a
 * single permission on deploy. No user row is touched.
 *
 * ## `lock_version`
 *
 * Optimistic concurrency for ordinary admin CRUD: every write names the
 * version it read and the service refuses a stale one, so two administrators
 * editing one role cannot silently overwrite each other.
 */
return new class extends Migration
{
    private const SYSTEM_ROLES = [
        'admin' => ['مسؤول النظام', 'إدارة المنصة كاملة. الصلاحيات الفردية (فردي فقط) تُمنح لكل شخص على حدة.'],
        'employee' => ['موظّف', 'موظف داخلي يعمل على الحسابات والعمليات.'],
        'billing' => ['Billing', 'دور الفوترة والمورّد. مقيّد بقائمة سماح ثابتة لا يتجاوزها أي تعديل.'],
        'finance' => ['المالية', 'مساحة المالية: مراجعة فواتير المورد وتسويتها.'],
        'classification_supervisor' => ['مشرف تصنيف', 'هوية Intake: مشرف تصنيف واحد. نطاقه يحدده تعيينه.'],
        'sender' => ['مُرسِل', 'هوية Intake: مرسل طلبات. نطاقه يحدده تعيينه.'],
    ];

    public function up(): void
    {
        Schema::create('platform_roles', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 32)->unique();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('lock_version')->default(1);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('is_active');
        });

        $now = now();
        $rows = [];
        foreach (self::SYSTEM_ROLES as $key => [$name, $description]) {
            $rows[$key] = [
                'key' => $key,
                'name' => $name,
                'description' => $description,
                'is_system' => true,
                'is_active' => true,
                'lock_version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach ($this->keysInUse() as $key) {
            if (! isset($rows[$key])) {
                $rows[$key] = [
                    'key' => $key,
                    'name' => $key,
                    'description' => null,
                    'is_system' => false,
                    'is_active' => true,
                    'lock_version' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        DB::table('platform_roles')->insert(array_values($rows));
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_roles');
    }

    /** @return list<string> */
    private function keysInUse(): array
    {
        $keys = DB::table('users')->whereNotNull('role')->distinct()->pluck('role')
            ->merge(DB::table('platform_role_permissions')->distinct()->pluck('role'));
        if (Schema::hasTable('user_invites')) {
            $keys = $keys->merge(DB::table('user_invites')->whereNotNull('role')->distinct()->pluck('role'));
        }

        return $keys->map(fn ($key): string => trim((string) $key))
            ->filter(fn (string $key): bool => $key !== '')
            ->unique()->values()->all();
    }
};
