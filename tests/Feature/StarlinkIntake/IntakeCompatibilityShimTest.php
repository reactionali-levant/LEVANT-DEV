<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The two model shims that fill `classification_id` from a party column.
 *
 * No production writer needs them any more — every one was switched to write
 * `classification_id` directly. They remain for the length of the rolling
 * deployment, where an old application instance may still be writing rows with
 * only the party column while the new readers are already live. Removing them
 * before every instance is on the new build would make those rows invisible to
 * routing and approval.
 *
 * The property that matters is the one tested here: a shim fills a gap, it never
 * overrules a decision.
 */
final class IntakeCompatibilityShimTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_sender_written_with_only_a_party_inherits_its_classification(): void
    {
        $classification = Classification::create(['name' => 'شركة الشام']);
        $party = IntakeParty::create(['name' => 'شركة الشام']);
        $party->forceFill(['classification_id' => $classification->id])->save();

        // Exactly what an old instance writes: the party column and nothing else.
        $sender = IntakeSender::create(['telegram_id' => '700100', 'label' => 'مرسل', 'party_id' => $party->id]);

        $this->assertSame($classification->id, (int) $sender->fresh()->classification_id);
    }

    public function test_the_sender_shim_never_overwrites_an_explicit_classification(): void
    {
        $chosen = Classification::create(['name' => 'شركة الشام']);
        $partys = Classification::create(['name' => 'شركة الفرات']);
        $party = IntakeParty::create(['name' => 'شركة الفرات']);
        $party->forceFill(['classification_id' => $partys->id])->save();

        // An administrator deliberately files this sender elsewhere. The party
        // column still says otherwise; the explicit choice must win.
        $sender = IntakeSender::create([
            'telegram_id' => '700100', 'label' => 'مرسل',
            'party_id' => $party->id, 'classification_id' => $chosen->id,
        ]);

        $this->assertSame($chosen->id, (int) $sender->fresh()->classification_id);

        // And it must still win on a later save that touches something else.
        $sender->forceFill(['label' => 'مرسل معدّل'])->save();
        $this->assertSame($chosen->id, (int) $sender->fresh()->classification_id);
    }

    public function test_a_supervisor_written_with_only_a_party_inherits_its_classification(): void
    {
        $classification = Classification::create(['name' => 'شركة الشام']);
        $party = IntakeParty::create(['name' => 'شركة الشام']);
        $party->forceFill(['classification_id' => $classification->id])->save();

        $supervisor = IntakePartySupervisor::create([
            'intake_party_id' => $party->id, 'name' => 'المشرف', 'telegram_id' => '700200',
        ]);

        $this->assertSame($classification->id, (int) $supervisor->fresh()->classification_id);
    }

    public function test_the_supervisor_shim_never_overwrites_an_explicit_classification(): void
    {
        $chosen = Classification::create(['name' => 'شركة الشام']);
        $other = Classification::create(['name' => 'شركة الفرات']);
        $party = IntakeParty::create(['name' => 'شركة الفرات']);
        $party->forceFill(['classification_id' => $other->id])->save();

        $supervisor = IntakePartySupervisor::create([
            'intake_party_id' => $party->id, 'classification_id' => $chosen->id,
            'name' => 'المشرف', 'telegram_id' => '700200',
        ]);

        $this->assertSame($chosen->id, (int) $supervisor->fresh()->classification_id);

        $supervisor->forceFill(['name' => 'المشرف الجديد'])->save();
        $this->assertSame($chosen->id, (int) $supervisor->fresh()->classification_id);
    }

    public function test_an_unmapped_party_leaves_the_classification_null_rather_than_guessing(): void
    {
        // Two active classifications exist and the party points at neither.
        Classification::create(['name' => 'شركة الشام']);
        Classification::create(['name' => 'شركة الفرات']);
        $party = IntakeParty::create(['name' => 'جهة غير مرتبطة']);

        $sender = IntakeSender::create(['telegram_id' => '700100', 'label' => 'مرسل', 'party_id' => $party->id]);

        // null is the absence of a decision, never a wildcard.
        $this->assertNull($sender->fresh()->classification_id);
    }
}
