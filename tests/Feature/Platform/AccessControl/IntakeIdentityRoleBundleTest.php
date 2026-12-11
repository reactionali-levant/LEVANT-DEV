<?php

declare(strict_types=1);

namespace Tests\Feature\Platform\AccessControl;

use App\Models\User;
use App\Platform\Auth\Services\PlatformPermissionService as P;
use App\Platform\Auth\Support\PermissionCatalog;

/**
 * The Intake identity keys in the role editor.
 *
 * The role editor is where a holder of `platform.permissions.manage` decides
 * role bundles, so there is no list of role/permission combinations forbidden
 * beside it: giving a GLOBAL Intake key to the classification_supervisor role
 * is an explicit administrative decision, and the catalog is what makes sure
 * it is taken knowingly — the six Operator and Supervisor keys say "every
 * Classification" in their label and their description.
 */
final class IntakeIdentityRoleBundleTest extends AccessControlTestCase
{
    private const BASE = '/api/platform/admin/access';

    private const GLOBAL_KEYS = [
        P::INTAKE_OPERATORS_MANAGE,
        P::INTAKE_OPERATOR_CLASSIFICATIONS_MANAGE,
        P::INTAKE_OPERATORS_TELEGRAM_MANAGE,
        P::INTAKE_SUPERVISORS_MANAGE,
        P::INTAKE_SUPERVISOR_CLASSIFICATIONS_MANAGE,
        P::INTAKE_SUPERVISORS_TELEGRAM_MANAGE,
    ];

    /** K: a permission manager may deliberately bundle them into the supervisor role. */
    public function test_a_permission_manager_may_give_the_global_intake_keys_to_the_supervisor_role(): void
    {
        $supervisor = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR);
        foreach (self::GLOBAL_KEYS as $key) {
            $this->assertFalse($this->allows($supervisor, $key), "control: the role is not seeded {$key}");
        }

        $this->login($this->manager());
        $role = collect($this->getJson(self::BASE.'/roles')->assertOk()->json('roles'))
            ->firstWhere('key', User::ROLE_CLASSIFICATION_SUPERVISOR);

        $this->putJson(self::BASE.'/roles/'.User::ROLE_CLASSIFICATION_SUPERVISOR.'/permissions', [
            'version' => $role['version'],
            'permissions' => [...$role['permissions'], ...self::GLOBAL_KEYS],
        ])->assertOk();

        foreach (self::GLOBAL_KEYS as $key) {
            $this->assertTrue($this->allows($supervisor, $key), "the role editor's decision stands for {$key}");
        }
    }

    /** L: the catalog says, in the label and the description, that these keys are global. */
    public function test_the_catalog_names_the_operator_and_supervisor_keys_as_global(): void
    {
        foreach (self::GLOBAL_KEYS as $key) {
            [, $label, $description] = PermissionCatalog::ENTRIES[$key];
            $this->assertStringContainsString('كل التصنيفات', $label, "{$key}: the label must say it is global");
            $this->assertStringContainsString('صلاحية عامة على كل التصنيفات', $description, "{$key}: so must the description");
        }

        // The control: the Sender keys are bounded to the holder's scope and do not claim otherwise.
        foreach ([P::SENDERS_MANAGE, P::SENDERS_ENTITIES_MANAGE, P::SENDERS_TELEGRAM_MANAGE] as $key) {
            [, $label, $description] = PermissionCatalog::ENTRIES[$key];
            $this->assertStringNotContainsString('كل التصنيفات', $label.$description, $key);
            $this->assertStringContainsString('ضمن النطاق', $description, $key);
        }

        // And it is what the role editor is served.
        $this->login($this->manager());
        $served = collect($this->getJson(self::BASE.'/catalog')->assertOk()->json('groups'))
            ->flatMap(fn (array $group): array => $group['permissions'])->keyBy('key');
        foreach (self::GLOBAL_KEYS as $key) {
            $this->assertStringContainsString('كل التصنيفات', $served[$key]['label']);
        }
    }
}
