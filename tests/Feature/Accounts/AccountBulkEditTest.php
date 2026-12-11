<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\AccountBulkApplication;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountCapabilities;
use App\Modules\Accounts\Services\BulkEdit\AccountBulkEditService;
use App\Modules\Accounts\Services\BulkEdit\AccountBulkNotesBasis;
use App\Modules\Accounts\Services\BulkEdit\AccountBulkOperation;
use App\Platform\Audit\AuditEvent;
use App\Platform\Auth\Services\PlatformPermissionService as P;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Feature\Platform\AccessControl\AccessControlTestCase;

/**
 * One change to several accounts: all of it, or none of it.
 *
 * Fixtures from AccessControlTestCase: north (n1, n2 on two entities) and
 * south (s1, s2). These pin what a bulk edit does for somebody allowed to do
 * it; who is allowed is AccountBulkEditAuthorizationTest.
 */
final class AccountBulkEditTest extends AccessControlTestCase
{
    private const PREVIEW = '/api/accounts/starlink-accounts/bulk/preview';

    private const APPLY = '/api/accounts/starlink-accounts/bulk/apply';

    private const SELECTION = '/api/accounts/starlink-accounts/bulk/selection';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->login($this->user(User::ROLE_ADMIN));
        $this->withHeaders(['Referer' => 'http://localhost/']);
    }

    // ---- the operations ---------------------------------------------------------

    public function test_one_row_changes_through_the_one_row_writer_and_is_audited_twice(): void
    {
        $this->postJson(self::APPLY, $this->body([$this->n1->id], 'service_status', 'إيقاف مؤقت'))
            ->assertOk()
            ->assertExactJson(['operation' => 'service_status', 'selected' => 1, 'changed' => 1, 'unchanged' => 0]);

        $this->assertSame('إيقاف مؤقت', $this->n1->fresh()->service_status);
        // The row's own audit, exactly as a one-row edit writes it…
        $row = AuditEvent::where('action', 'account.service_status_transitioned')->sole();
        $this->assertSame(['from' => 'فعال', 'to' => 'إيقاف مؤقت'], array_intersect_key($row->metadata, ['from' => 1, 'to' => 1]));
        // …and the bulk act once.
        $bulk = AuditEvent::where('action', AccountBulkEditService::AUDIT_APPLIED)->sole();
        $this->assertSame('success', $bulk->result);
        $this->assertSame($this->admin->id, (int) $bulk->actor_user_id);
        $this->assertSame(['service_status' => 'إيقاف مؤقت'], $bulk->metadata['target']);
        $this->assertSame([$this->n1->id], $bulk->metadata['account_ids']);
        $this->assertSame([1, 1, 0], [$bulk->metadata['selected'], $bulk->metadata['changed'], $bulk->metadata['unchanged']]);
    }

    public function test_many_rows_move_to_one_destination(): void
    {
        $ids = [$this->n1->id, $this->n2->id, $this->s1->id];

        $this->postJson(self::APPLY, $this->body($ids, 'location', $this->destination($this->northPlace)))
            ->assertOk()->assertJsonPath('changed', 2)->assertJsonPath('unchanged', 1);

        foreach ([$this->n1, $this->n2, $this->s1] as $account) {
            $this->assertSame(
                [$this->north->id, $this->northEntity->id, $this->northPlace->id],
                [(int) $account->fresh()->classification_id, (int) $account->fresh()->entity_id, (int) $account->fresh()->distribution_place_id],
            );
        }
        $this->assertSame(2, AuditEvent::where('action', 'account.location_changed')->count(), 'the row already there is left alone');
    }

    public function test_ownership_type_is_set_and_cleared(): void
    {
        $this->n2->forceFill(['ownership_type' => 'ملك'])->save();

        $this->postJson(self::APPLY, $this->body([$this->n1->id, $this->n2->id], 'ownership_type', '  ملك  '))
            ->assertOk()->assertJsonPath('changed', 1)->assertJsonPath('unchanged', 1);
        $this->assertSame('ملك', $this->n1->fresh()->ownership_type);

        $this->postJson(self::APPLY, $this->body([$this->n1->id, $this->n2->id], 'ownership_type', null))
            ->assertOk()->assertJsonPath('changed', 2);
        $this->assertNull($this->n1->fresh()->ownership_type);
        $this->assertNull($this->n2->fresh()->ownership_type);
        $this->assertSame(3, AuditEvent::where('action', 'account.updated')->count());
    }

    /**
     * «النوع» is the `type` column, a free-text label staff keep — never the
     * device type, which decides activation and allocation and is not a bulk
     * edit at all. Written by the general edit writer, one audit per row.
     */
    public function test_account_type_is_the_type_column_and_never_the_device_type(): void
    {
        $this->n2->forceFill(['type' => 'مؤسسة'])->save();
        $devices = [$this->n1->fresh()->device_type, $this->n2->fresh()->device_type];

        $this->postJson(self::APPLY, $this->body([$this->n1->id, $this->n2->id], 'account_type', ' مؤسسة '))
            ->assertOk()->assertJsonPath('changed', 1)->assertJsonPath('unchanged', 1);
        $this->assertSame('مؤسسة', $this->n1->fresh()->type);
        $this->assertSame($devices, [$this->n1->fresh()->device_type, $this->n2->fresh()->device_type]);

        $this->postJson(self::APPLY, $this->body([$this->n1->id, $this->n2->id], 'account_type', ''))
            ->assertOk()->assertJsonPath('changed', 2);
        $this->assertNull($this->n1->fresh()->type);
        $updated = AuditEvent::where('action', 'account.updated')->orderBy('id')->get();
        $this->assertCount(3, $updated);
        $this->assertSame(['type'], $updated->last()->metadata['changed']);
    }

    /**
     * A financial status goes through the one-row edit writer, and the
     * preview says what billing will do: «مجاني» is the one value the invoice
     * reads, so the preview counts the rows that become free and stop being
     * free — and a status that is neither changes no amount.
     */
    public function test_a_financial_status_preview_says_which_rows_become_or_stop_being_free(): void
    {
        $this->n1->forceFill(['financial_status' => 'مدفوع'])->save();
        $this->n2->forceFill(['financial_status' => " مجاني\u{00A0}"])->save(); // free by billing's own rule
        $this->s1->forceFill(['financial_status' => null])->save();
        $ids = [$this->n1->id, $this->n2->id, $this->s1->id];

        $free = $this->postJson(self::PREVIEW, $this->body($ids, 'financial_status', 'مجاني'))->assertOk();
        $free->assertJsonPath('target', ['financial_status' => 'مجاني', 'free' => true])
            ->assertJsonPath('billing', ['becomes_free' => 2, 'stops_free' => 0])
            ->assertJsonPath('changes', 3);

        $paid = $this->postJson(self::PREVIEW, $this->body($ids, 'financial_status', 'مدفوع'))->assertOk();
        $paid->assertJsonPath('target.free', false)
            ->assertJsonPath('billing', ['becomes_free' => 0, 'stops_free' => 1])
            ->assertJsonPath('changes', 2)->assertJsonPath('unchanged', 1);

        // Neither free nor free before: no amount moves.
        $this->postJson(self::PREVIEW, $this->body([$this->n1->id, $this->s1->id], 'financial_status', 'متأخر'))
            ->assertOk()->assertJsonPath('billing', ['becomes_free' => 0, 'stops_free' => 0]);
        $this->assertSame(0, AuditEvent::where('action', 'account.updated')->count(), 'a preview wrote');

        $this->postJson(self::APPLY, $this->body($ids, 'financial_status', 'مجاني'))->assertOk()->assertJsonPath('changed', 3);
        foreach ([$this->n1, $this->n2, $this->s1] as $account) {
            $this->assertSame('مجاني', $account->fresh()->financial_status);
        }
        $rows = AuditEvent::where('action', 'account.updated')->get();
        $this->assertCount(3, $rows);
        $this->assertSame(['financial_status'], $rows->first()->metadata['changed']);
    }

    /**
     * Notes: an appended line under what is there (or the whole note on an
     * empty row), a replace, a clear. Each row through the one-row notes
     * writer, with its before and after.
     */
    public function test_notes_append_on_a_line_of_their_own_replace_and_clear(): void
    {
        // Leading space is the operator's own and stays; only the blank
        // tail goes, so the new line does not float below a gap.
        $this->n1->forceFill(['notes' => "  سطر قديم\n\n  "])->save();
        $ids = [$this->n1->id, $this->n2->id];

        $this->postJson(self::APPLY, $this->previewedAppend($ids, '  أُعيد الجهاز  '))
            ->assertOk()->assertJsonPath('changed', 2);
        $this->assertSame("  سطر قديم\nأُعيد الجهاز", $this->n1->fresh()->notes);
        $this->assertSame('أُعيد الجهاز', $this->n2->fresh()->notes);
        $audit = AuditEvent::where('action', 'account.notes_changed')->orderBy('id')->first();
        $this->assertSame("  سطر قديم\n\n  ", $audit->metadata['before']['notes']);

        $this->n2->forceFill(['notes' => 'نص واحد'])->save();
        $this->postJson(self::APPLY, $this->body($ids, 'notes', ['mode' => 'replace', 'text' => 'نص واحد']))
            ->assertOk()->assertJsonPath('changed', 1)->assertJsonPath('unchanged', 1);
        $this->assertSame('نص واحد', $this->n1->fresh()->notes);

        $this->s1->forceFill(['notes' => '   '])->save();
        $this->postJson(self::APPLY, $this->body([...$ids, $this->s1->id], 'notes', ['mode' => 'clear']))
            ->assertOk()->assertJsonPath('changed', 2)->assertJsonPath('unchanged', 1);
        $this->assertNull($this->n1->fresh()->notes);
        $this->assertNull($this->n2->fresh()->notes);
        // Two appends, one replace (the other row already read so), two clears.
        $this->assertSame(5, AuditEvent::where('action', 'account.notes_changed')->count());
        $bulk = AuditEvent::where('action', AccountBulkEditService::AUDIT_APPLIED)->orderByDesc('id')->first();
        $this->assertSame(['notes_mode' => 'clear', 'notes' => null], $bulk->metadata['target']);
    }

    /** An append that would pass the one-row ceiling on any row refuses them all. */
    public function test_an_append_past_the_notes_ceiling_refuses_the_whole_request(): void
    {
        // 4,991 + a line break + nine characters is 5,001.
        $this->n2->forceFill(['notes' => str_repeat('ن', 4991)])->save();
        $body = $this->body([$this->n1->id, $this->n2->id], 'notes', ['mode' => 'append', 'text' => str_repeat('ب', 9)]);

        $token = $this->postJson(self::PREVIEW, $body)->assertOk()
            ->assertJsonPath('can_apply', false)
            ->assertJsonPath('blocked', [['account_id' => $this->n2->id, 'account_number' => $this->n2->account_number, 'code' => 'notes_too_long']])
            ->json('preview_token');
        $this->postJson(self::APPLY, $body + ['preview_token' => $token])->assertStatus(422)->assertJsonPath('code', 'bulk_rows_refused')
            ->assertJsonPath('rows.0.code', 'notes_too_long');
        $this->assertNull($this->n1->fresh()->notes, 'an earlier row was written');
        $this->assertSame(0, AuditEvent::where('action', 'account.notes_changed')->count());

        // The control: one character fewer on that row fits exactly — on a
        // new preview, since that row's notes are not the ones read before.
        $this->n2->forceFill(['notes' => str_repeat('ن', 4990)])->save();
        $this->postJson(self::APPLY, $this->previewedAppend([$this->n1->id, $this->n2->id], str_repeat('ب', 9)))
            ->assertOk()->assertJsonPath('changed', 2);
        $this->assertSame(5000, mb_strlen($this->n2->fresh()->notes));
    }

    /** A mode must say what it means: text for append and replace, none for clear. */
    public function test_a_notes_mode_without_its_text_or_a_clear_with_text_is_refused(): void
    {
        $ids = [$this->n1->id];
        $this->postJson(self::APPLY, $this->body($ids, 'notes', ['mode' => 'append', 'text' => '   ']))
            ->assertStatus(422)->assertJsonPath('code', 'notes_text_required');
        $this->postJson(self::APPLY, $this->body($ids, 'notes', ['mode' => 'replace']))
            ->assertStatus(422)->assertJsonPath('code', 'notes_text_required');
        $this->postJson(self::APPLY, $this->body($ids, 'notes', ['mode' => 'clear', 'text' => 'نص']))
            ->assertStatus(422)->assertJsonValidationErrors('value.text');
        $this->postJson(self::APPLY, $this->body($ids, 'notes', ['mode' => 'prepend', 'text' => 'نص']))
            ->assertStatus(422)->assertJsonValidationErrors('value.mode');
        $this->postJson(self::APPLY, $this->body($ids, 'notes', 'نص بلا وضع'))
            ->assertStatus(422)->assertJsonValidationErrors('value');
        $this->assertNull($this->n1->fresh()->notes);
    }

    /** A notes preview counts written and empty rows and quotes nobody's note. */
    public function test_a_notes_preview_counts_written_and_empty_and_quotes_nothing(): void
    {
        $this->n1->forceFill(['notes' => 'ملاحظة خاصة بالحساب'])->save();

        $preview = $this->postJson(self::PREVIEW, $this->body([$this->n1->id, $this->n2->id, $this->s1->id], 'notes', ['mode' => 'replace', 'text' => 'جديد']))
            ->assertOk()
            ->assertJsonPath('target', ['notes' => ['mode' => 'replace', 'text' => 'جديد']])
            ->assertJsonPath('before', [['notes' => 'empty', 'count' => 2], ['notes' => 'written', 'count' => 1]]);
        $this->assertStringNotContainsString('ملاحظة خاصة بالحساب', $preview->getContent());
    }

    /*
     * A lost answer. The server committed an append and the operator never
     * heard: the dialog still shows the preview, and «تأكيد التعديل» again
     * is the natural thing to do. That second apply used to append the line
     * once more on every selected row. Now it is the same preview's token —
     * the same operation, recorded when it landed — so nothing is written,
     * and the answer says so.
     */
    public function test_an_append_retried_after_its_answer_was_lost_writes_the_line_once(): void
    {
        // Four shapes of "before": text with a blank tail, nothing, blank, a line.
        $this->n1->forceFill(['notes' => "  سطر قديم\n\n  "])->save();
        $this->s1->forceFill(['notes' => '   '])->save();
        $this->s2->forceFill(['notes' => 'ملاحظة'])->save();
        $ids = [$this->n1->id, $this->n2->id, $this->s1->id, $this->s2->id];
        $body = $this->previewedAppend($ids, 'أُعيد الجهاز');

        $this->postJson(self::APPLY, $body)->assertOk()->assertJsonPath('changed', 4);
        $after = $this->notesOf($ids);
        $this->assertSame([
            "  سطر قديم\nأُعيد الجهاز",
            'أُعيد الجهاز',
            'أُعيد الجهاز',
            "ملاحظة\nأُعيد الجهاز",
        ], array_values($after));

        // The retry, twice: the same request the lost one was.
        foreach ([1, 2] as $retry) {
            $this->postJson(self::APPLY, $body)->assertOk()
                ->assertJsonPath('changed', 0)
                ->assertJsonPath('already_applied', 4);
            $this->assertSame($after, $this->notesOf($ids), "retry {$retry} wrote");
        }
        $this->assertSame(4, AuditEvent::where('action', 'account.notes_changed')->count());
        $this->assertSame(1, AuditEvent::where('action', AccountBulkEditService::AUDIT_APPLIED)->count());
        $replayed = AuditEvent::where('action', AccountBulkEditService::AUDIT_ALREADY_APPLIED)->get();
        $this->assertCount(2, $replayed);
        $this->assertSame($this->sortedIds($ids), $replayed->first()->metadata['account_ids']);
    }

    /*
     * The retry outlives a later edit. The append landed, its answer was
     * lost, and somebody then put the notes back exactly as the preview read
     * them. A check of the notes alone reads that as "not applied yet" and
     * appends the line again, undoing the later edit; the retry is the same
     * operation, already done, and must write nothing.
     */
    public function test_a_retry_after_a_later_edit_restored_the_notes_writes_nothing(): void
    {
        $this->n1->forceFill(['notes' => 'ملاحظة أ'])->save();
        $this->s1->forceFill(['notes' => 'ملاحظة ب'])->save();
        $ids = [$this->n1->id, $this->n2->id, $this->s1->id];
        $body = $this->previewedAppend($ids, 'سطر س');
        $this->postJson(self::APPLY, $body)->assertOk()->assertJsonPath('changed', 3);

        // The later edit: every row back to what the preview read. Written to
        // the stored rows — the models here still hold the old notes, and
        // saving an unchanged value writes nothing.
        foreach ([$this->n1->id => 'ملاحظة أ', $this->n2->id => null, $this->s1->id => 'ملاحظة ب'] as $id => $notes) {
            StarlinkAccount::query()->whereKey($id)->update(['notes' => $notes]);
        }
        $this->assertSame(['ملاحظة أ', null, 'ملاحظة ب'], array_values($this->notesOf($ids)), 'the later edit did not land');

        $this->postJson(self::APPLY, $body)->assertOk()->assertJsonPath('changed', 0)->assertJsonPath('already_applied', 3);
        $this->assertSame(['ملاحظة أ', null, 'ملاحظة ب'], array_values($this->notesOf($ids)), 'the retry undid the later edit');
        $this->assertSame(3, AuditEvent::where('action', 'account.notes_changed')->count());

        // The control: the same line again, on purpose, is a new preview — a
        // new operation — and lands on the notes as they are now.
        $this->postJson(self::APPLY, $this->previewedAppend($ids, 'سطر س'))->assertOk()->assertJsonPath('changed', 3);
        $this->assertSame(["ملاحظة أ\nسطر س", 'سطر س', "ملاحظة ب\nسطر س"], array_values($this->notesOf($ids)));
        $this->assertSame(2, AccountBulkApplication::query()->count());
    }

    /** A preview can be applied, or retried, for a day; after that it is previewed again. */
    public function test_an_append_token_expires_after_a_day(): void
    {
        $ids = [$this->n1->id, $this->n2->id];
        $body = $this->previewedAppend($ids, 'سطر');

        $this->travel(AccountBulkNotesBasis::TTL_SECONDS + 1)->seconds();
        $this->postJson(self::APPLY, $body)->assertStatus(422)->assertJsonPath('code', 'bulk_preview_invalid');
        $this->assertNull($this->n1->fresh()->notes);

        // The control: a token one second short of its day still applies.
        $this->travelBack();
        $live = $this->previewedAppend($ids, 'سطر');
        $this->travel(AccountBulkNotesBasis::TTL_SECONDS - 1)->seconds();
        $this->postJson(self::APPLY, $live)->assertOk()->assertJsonPath('changed', 2);
    }

    /*
     * Two applies of one token at once. The token names its rows, so the
     * second waits on the first's row locks and then reads the operation the
     * first recorded (a locking read, past any snapshot): it is a retry.
     * Shown here with the record already committed when the second arrives.
     */
    public function test_an_operation_another_request_already_recorded_is_not_applied_again(): void
    {
        $ids = [$this->n1->id, $this->n2->id];
        $body = $this->previewedAppend($ids, 'سطر');
        AccountBulkApplication::query()->forceCreate([
            'operation_id' => $this->operationOf($body['preview_token']),
            'user_id' => $this->admin->id,
            'selected' => 2,
            'changed' => 2,
            'applied_at' => now(),
        ]);

        $this->postJson(self::APPLY, $body)->assertOk()->assertJsonPath('changed', 0)->assertJsonPath('already_applied', 2);
        $this->assertNull($this->n1->fresh()->notes);
        $this->assertSame(0, AuditEvent::where('action', 'account.notes_changed')->count());
    }

    /*
     * The unique index is the backstop behind that read: a collision on it
     * rolls the whole attempt back — notes, audits and record — and the apply
     * is taken again from the top, so the line lands exactly once.
     */
    public function test_a_collision_on_the_operation_record_leaves_the_append_applied_once(): void
    {
        $ids = [$this->n1->id, $this->n2->id];
        $body = $this->previewedAppend($ids, 'سطر');
        $collided = false;
        AccountBulkApplication::creating(function (AccountBulkApplication $record) use (&$collided): void {
            if (! $collided) {
                $collided = true;
                DB::table('account_bulk_applications')->insert($record->getAttributes());
            }
        });

        $this->postJson(self::APPLY, $body)->assertOk()->assertJsonPath('changed', 2);
        $this->assertTrue($collided, 'the collision never happened');
        $this->assertSame(['سطر', 'سطر'], array_values($this->notesOf($ids)));
        $this->assertSame(1, AccountBulkApplication::query()->count());
        $this->assertSame(2, AuditEvent::where('action', 'account.notes_changed')->count());
    }

    /** Records outlive their token by a day, then the scheduled prune takes them. */
    public function test_operation_records_are_pruned_once_no_token_can_match_them(): void
    {
        foreach (['old' => now()->subDays(AccountBulkApplication::KEEP_DAYS)->subMinute(), 'recent' => now()->subDays(AccountBulkApplication::KEEP_DAYS)->addMinute()] as $name => $at) {
            AccountBulkApplication::query()->forceCreate([
                'operation_id' => str_pad($name, 32, '0'),
                'user_id' => $this->admin->id,
                'selected' => 1,
                'changed' => 1,
                'applied_at' => $at,
            ]);
        }
        $this->assertGreaterThan(AccountBulkNotesBasis::TTL_SECONDS, AccountBulkApplication::KEEP_DAYS * 86400, 'a record could go while its token still lives');

        $this->artisan('model:prune', ['--model' => [AccountBulkApplication::class]])->assertSuccessful();
        $this->assertSame([str_pad('recent', 32, '0')], AccountBulkApplication::query()->pluck('operation_id')->all());
    }

    /** The same line on purpose is a new preview — no text is ever deduplicated. */
    public function test_the_same_line_written_again_on_purpose_lands_again(): void
    {
        $ids = [$this->n1->id, $this->n2->id];
        $this->postJson(self::APPLY, $this->previewedAppend($ids, 'تمت المتابعة'))->assertOk()->assertJsonPath('changed', 2);

        $again = $this->previewedAppend($ids, 'تمت المتابعة');
        $this->postJson(self::APPLY, $again)->assertOk()->assertJsonPath('changed', 2);
        $this->assertSame("تمت المتابعة\nتمت المتابعة", $this->n1->fresh()->notes);
        $this->assertSame("تمت المتابعة\nتمت المتابعة", $this->n2->fresh()->notes);

        // And that second append's own retry is still recognised, though the
        // notes it read already ended in the very same line.
        $this->postJson(self::APPLY, $again)->assertOk()->assertJsonPath('already_applied', 2);
        $this->assertSame("تمت المتابعة\nتمت المتابعة", $this->n1->fresh()->notes);
    }

    /** Notes somebody wrote after the preview refuse the append by row; nothing lands. */
    public function test_notes_written_since_the_preview_refuse_the_append_by_row(): void
    {
        $ids = [$this->n1->id, $this->n2->id];
        $body = $this->previewedAppend($ids, 'سطر جماعي');
        $this->n2->forceFill(['notes' => 'كتبها موظف آخر'])->save();

        $this->postJson(self::APPLY, $body)->assertStatus(422)
            ->assertJsonPath('code', 'bulk_rows_refused')
            ->assertJsonPath('rows', [['account_id' => $this->n2->id, 'account_number' => $this->n2->account_number, 'code' => 'notes_changed_since_preview']]);
        $this->assertNull($this->n1->fresh()->notes, 'the unchanged row was appended alone');
        $this->assertSame('كتبها موظف آخر', $this->n2->fresh()->notes);
        $refused = AuditEvent::where('action', AccountBulkEditService::AUDIT_REFUSED)->sole();
        $this->assertSame([['account_id' => $this->n2->id, 'reason' => 'notes_changed_since_preview']], $refused->metadata['refused_rows']);

        // The control: a new preview reads the notes as they are and applies.
        $this->postJson(self::APPLY, $this->previewedAppend($ids, 'سطر جماعي'))->assertOk()->assertJsonPath('changed', 2);
        $this->assertSame("كتبها موظف آخر\nسطر جماعي", $this->n2->fresh()->notes);
    }

    /*
     * A row that ends in the line is evidence of nothing: a first apply asks
     * only whether each row is still what the preview read. Each row here was
     * written since — a blank tail before the line, a leading line break on
     * empty notes, the line alone over notes that were not empty — and each
     * is named as changed.
     */
    public function test_notes_that_merely_end_in_the_line_are_not_this_append_landed(): void
    {
        $this->n1->forceFill(['notes' => 'قبل'])->save();
        $this->s1->forceFill(['notes' => 'كانت هنا'])->save();
        $ids = [$this->n1->id, $this->n2->id, $this->s1->id];
        $body = $this->previewedAppend($ids, 'سطر');

        $this->n1->forceFill(['notes' => "قبل  \nسطر"])->save();
        $this->n2->forceFill(['notes' => "\nسطر"])->save();
        $this->s1->forceFill(['notes' => 'سطر'])->save();

        $this->postJson(self::APPLY, $body)->assertStatus(422)->assertJsonPath('rows', [
            ['account_id' => $this->n1->id, 'account_number' => $this->n1->account_number, 'code' => 'notes_changed_since_preview'],
            ['account_id' => $this->n2->id, 'account_number' => $this->n2->account_number, 'code' => 'notes_changed_since_preview'],
            ['account_id' => $this->s1->id, 'account_number' => $this->s1->account_number, 'code' => 'notes_changed_since_preview'],
        ]);
        $this->assertSame(["قبل  \nسطر", "\nسطر", 'سطر'], array_values($this->notesOf($ids)));
    }

    /*
     * Until the operation id (2026-11-15, review), "already applied" was read
     * from the notes' shape, and these asserted it: a row that merely looked
     * appended was named `notes_already_appended`, and a retry after a later
     * rewrite was refused by row. Now a first apply only asks whether each row
     * is still what the preview read — a row somebody made look appended is
     * simply changed — and a retry is the same operation, already applied,
     * whatever the rows hold.
     */
    public function test_a_row_made_to_look_appended_is_changed_and_a_retry_after_a_rewrite_writes_nothing(): void
    {
        $ids = [$this->n1->id, $this->n2->id, $this->s1->id];
        $body = $this->previewedAppend($ids, 'سطر');
        // Somebody else, by hand, made n2 exactly what this append would.
        $this->n2->forceFill(['notes' => 'سطر'])->save();

        $this->postJson(self::APPLY, $body)->assertStatus(422)
            ->assertJsonPath('code', 'bulk_rows_refused')
            ->assertJsonPath('rows', [['account_id' => $this->n2->id, 'account_number' => $this->n2->account_number, 'code' => 'notes_changed_since_preview']]);
        $this->assertNull($this->n1->fresh()->notes);
        $this->assertNull($this->s1->fresh()->notes);

        // After a landed apply, one row rewritten since: the retry is that
        // same operation — nothing is written, and the rewrite stays.
        $this->n2->forceFill(['notes' => null])->save();
        $fresh = $this->previewedAppend($ids, 'سطر');
        $this->postJson(self::APPLY, $fresh)->assertOk()->assertJsonPath('changed', 3);
        $this->s1->forceFill(['notes' => 'غيّرها أحد'])->save();
        $this->postJson(self::APPLY, $fresh)->assertOk()->assertJsonPath('changed', 0)->assertJsonPath('already_applied', 3);
        $this->assertSame(['سطر', 'سطر', 'غيّرها أحد'], array_values($this->notesOf($ids)));
    }

    /** An append's token answers only its own preview: actor, selection and text. */
    public function test_an_append_token_answers_only_its_own_preview(): void
    {
        $ids = [$this->n1->id, $this->n2->id];
        $body = $this->previewedAppend($ids, 'سطر');
        $token = $body['preview_token'];
        $append = fn (array $rows, string $text, array $extra = []): array => $this->body($rows, 'notes', ['mode' => 'append', 'text' => $text]) + $extra;

        // No token: the shape is wrong before anything is read.
        $this->postJson(self::APPLY, $append($ids, 'سطر'))->assertStatus(422)->assertJsonValidationErrors('preview_token');
        // A token where none is issued: refused by name, never ignored.
        $this->postJson(self::APPLY, $this->body($ids, 'notes', ['mode' => 'replace', 'text' => 'سطر']) + ['preview_token' => $token])
            ->assertStatus(422)->assertJsonValidationErrors('preview_token');
        $this->postJson(self::PREVIEW, $body)->assertStatus(422)->assertJsonValidationErrors('preview_token');

        foreach ([
            'another text' => $append($ids, 'سطر آخر', ['preview_token' => $token]),
            'fewer rows' => $append([$this->n1->id], 'سطر', ['preview_token' => $token]),
            'more rows' => $append([...$ids, $this->s1->id], 'سطر', ['preview_token' => $token]),
            'a forged signature' => $append($ids, 'سطر', ['preview_token' => explode('.', $token)[0].'.'.str_repeat('0', 64)]),
            // Signed with the real key: the first version's shape (no
            // operation, no expiry), and a whole token claiming another version.
            'a token from before the operation id' => $append($ids, 'سطر', ['preview_token' => $this->signed(['v' => 1, 'u' => $this->admin->id, 't' => hash('sha256', 'سطر'), 'r' => $this->decoded($token)['r']])]),
            'another version' => $append($ids, 'سطر', ['preview_token' => $this->signed(['v' => 3] + $this->decoded($token))]),
            'no signature' => $append($ids, 'سطر', ['preview_token' => explode('.', $token)[0]]),
            'not a token' => $append($ids, 'سطر', ['preview_token' => '%%%.%%%']),
        ] as $case => $request) {
            $this->postJson(self::APPLY, $request)->assertStatus(422)->assertJsonPath('code', 'bulk_preview_invalid');
            $this->assertNull($this->n1->fresh()->notes, "{$case} wrote");
        }

        // Another person, even one allowed, cannot apply somebody else's preview.
        try {
            app(AccountBulkEditService::class)->apply($this->user(User::ROLE_ADMIN), $ids, AccountBulkOperation::from('notes', ['mode' => 'append', 'text' => 'سطر']), $token);
            $this->fail("another person applied this person's preview");
        } catch (InvalidArgumentException $refused) {
            $this->assertSame('bulk_preview_invalid', $refused->getMessage());
        }
        // Eight refused here, one there; the shape refusals above are not audited.
        $this->assertSame(9, AuditEvent::where('action', AccountBulkEditService::AUDIT_REFUSED)->count());
        $this->assertNull($this->n1->fresh()->notes);

        // The control: its own actor, selection and text apply.
        $this->postJson(self::APPLY, $body)->assertOk()->assertJsonPath('changed', 2);
    }

    /** Behind the request rule, the service itself applies no append without its preview. */
    public function test_the_service_applies_no_append_without_its_preview_token(): void
    {
        try {
            app(AccountBulkEditService::class)->apply($this->admin, [$this->n1->id], AccountBulkOperation::from('notes', ['mode' => 'append', 'text' => 'سطر']));
            $this->fail('an append applied without its preview');
        } catch (InvalidArgumentException $refused) {
            $this->assertSame('bulk_preview_invalid', $refused->getMessage());
        }
        $this->assertNull($this->n1->fresh()->notes);
    }

    /*
     * A selection kept across searches and pages can outlive one of its rows.
     * The preview refuses it whole without saying which (`account_not_found`);
     * the selection read says which, so the page asks the employee to remove
     * them — and an archived row, which the edit still takes, stays.
     */
    public function test_a_kept_selection_names_its_accounts_and_lists_the_gone_ones(): void
    {
        $this->n1->forceFill(['account_name' => 'حساب الشمال'])->save();
        $this->n2->forceFill(['is_active' => false])->save();
        $gone = (int) $this->s1->id;
        StarlinkAccount::query()->whereKey($gone)->delete();
        $ids = [$this->s2->id, $this->n1->id, $gone, $this->n2->id, 987654];
        $audits = AuditEvent::query()->count();

        $named = fn (StarlinkAccount $row): array => [
            'id' => (int) $row->id,
            'account_number' => (string) $row->account_number,
            'account_name' => $row->fresh()->account_name,
        ];
        $expected = array_map($named, [$this->n1, $this->n2, $this->s2]);
        usort($expected, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
        $unavailable = [$gone, 987654];
        sort($unavailable);
        $this->postJson(self::SELECTION, ['ids' => $ids])->assertOk()
            ->assertExactJson(['accounts' => $expected, 'unavailable' => $unavailable]);
        $this->assertSame($audits, AuditEvent::query()->count(), 'a read wrote an audit row');

        // The preview agrees: refused whole while they are in, read once they are out.
        $this->postJson(self::PREVIEW, $this->body($ids, 'ownership_type', 'ملك'))->assertStatus(404)->assertJsonPath('code', 'account_not_found');
        $this->postJson(self::PREVIEW, $this->body(array_column($expected, 'id'), 'ownership_type', 'ملك'))->assertOk()->assertJsonPath('selected', 3);
    }

    /** The read takes a selection by the same rules a bulk edit does: 1–100 distinct ids. */
    public function test_a_selection_read_takes_the_selection_rules(): void
    {
        $this->postJson(self::SELECTION, ['ids' => []])->assertStatus(422)->assertJsonValidationErrors('ids');
        $this->postJson(self::SELECTION, ['ids' => [$this->n1->id, $this->n1->id]])->assertStatus(422)->assertJsonValidationErrors('ids.0');
        $this->postJson(self::SELECTION, ['ids' => range(1, 101)])->assertStatus(422)->assertJsonValidationErrors('ids');
        // The control: exactly a hundred is a selection.
        $this->postJson(self::SELECTION, ['ids' => range(1, 100)])->assertOk();
    }

    /** A late failure takes the earlier rows' notes and audits back with it. */
    public function test_a_failure_on_a_late_row_leaves_no_earlier_note_written(): void
    {
        $last = $this->s2;
        StarlinkAccount::updating(function (StarlinkAccount $account) use ($last): void {
            if ((int) $account->id === (int) $last->id) {
                throw new InvalidArgumentException('simulated_write_failure');
            }
        });

        $this->postJson(self::APPLY, $this->previewedAppend([$this->n1->id, $this->n2->id, $last->id], 'سطر'))
            ->assertStatus(422)->assertJsonPath('code', 'simulated_write_failure');

        $this->assertSame(0, StarlinkAccount::query()->whereNotNull('notes')->count(), 'an earlier row survived');
        $this->assertSame(0, AuditEvent::where('action', 'account.notes_changed')->count());
        $this->assertSame(0, AuditEvent::where('action', AccountBulkEditService::AUDIT_APPLIED)->count());
    }

    /**
     * Row colour was a bulk edit until 2026-11-14 — set, normalised to lower
     * case, cleared with null. Nobody sets a row's colour by hand any more
     * (owner): the operation is unknown now, refused before any row is read,
     * and a colour already stored is left exactly as it was.
     */
    public function test_row_colour_is_no_longer_a_bulk_edit_and_a_stored_colour_stays(): void
    {
        $this->n1->forceFill(['row_color' => '#C0392B'])->save();

        foreach ([self::PREVIEW, self::APPLY] as $route) {
            foreach (['#1e8449', null] as $value) {
                $this->postJson($route, $this->body([$this->n1->id, $this->s1->id], 'row_color', $value))
                    ->assertStatus(422)->assertJsonPath('code', 'validation_error')->assertJsonValidationErrors('operation');
            }
        }

        $this->assertSame('#C0392B', $this->n1->fresh()->row_color);
        $this->assertNull($this->s1->fresh()->row_color);
        $this->assertSame(0, AuditEvent::where('action', 'account.row_color_changed')->count());
        $this->assertSame(0, AuditEvent::where('action', AccountBulkEditService::AUDIT_APPLIED)->count());
        // Control: the operation it left beside still applies.
        $this->postJson(self::APPLY, $this->body([$this->n1->id], 'ownership_type', 'إيجار'))->assertOk()->assertJsonPath('changed', 1);
    }

    // ---- the row limit and the id list ----------------------------------------

    public function test_a_hundred_rows_apply_and_a_hundred_and_one_are_refused(): void
    {
        $ids = [$this->n1->id, $this->n2->id, $this->s1->id, $this->s2->id];
        foreach (range(1, 97) as $n) {
            $ids[] = $this->account((string) (3000 + $n), $this->northPlace)->id;
        }

        $this->postJson(self::APPLY, $this->body($ids, 'ownership_type', 'ملكية جماعية'))
            ->assertStatus(422)->assertJsonPath('code', 'validation_error')->assertJsonValidationErrors('ids');
        $this->assertSame(0, StarlinkAccount::query()->where('ownership_type', 'ملكية جماعية')->count());

        $hundred = array_slice($ids, 0, 100);
        $this->postJson(self::APPLY, $this->body($hundred, 'ownership_type', 'ملكية جماعية'))
            ->assertOk()->assertJsonPath('changed', 100);
        $this->assertSame(100, StarlinkAccount::query()->where('ownership_type', 'ملكية جماعية')->count());
    }

    public function test_a_duplicated_or_empty_selection_is_refused_and_writes_nothing(): void
    {
        $this->postJson(self::APPLY, $this->body([$this->n1->id, $this->n1->id], 'ownership_type', 'إيجار'))
            ->assertStatus(422)->assertJsonValidationErrors('ids.1');
        $this->postJson(self::APPLY, $this->body([], 'ownership_type', 'إيجار'))
            ->assertStatus(422)->assertJsonValidationErrors('ids');
        // `notes`, then `billing_account`, were the unknown operation here
        // until the owner made each one (2026-11-15). `ameen_code` is still
        // not a bulk edit.
        $this->postJson(self::APPLY, $this->body([$this->n1->id], 'ameen_code', 'X-1'))
            ->assertStatus(422)->assertJsonValidationErrors('operation');

        $this->assertNull($this->n1->fresh()->ownership_type);
    }

    public function test_an_unknown_id_refuses_the_whole_request(): void
    {
        $this->postJson(self::APPLY, $this->body([$this->n1->id, 999999], 'ownership_type', 'إيجار'))
            ->assertStatus(404)->assertExactJson(['code' => 'account_not_found']);

        $this->assertNull($this->n1->fresh()->ownership_type);
        $this->assertSame(0, AuditEvent::where('action', AccountBulkEditService::AUDIT_APPLIED)->count());
        $refused = AuditEvent::where('action', AccountBulkEditService::AUDIT_REFUSED)->sole();
        $this->assertSame('denied', $refused->result);
        $this->assertSame('account_not_found', $refused->metadata['reason']);
        $this->assertSame([$this->n1->id, 999999], $refused->metadata['account_ids']);
    }

    // ---- all or nothing ---------------------------------------------------------

    /** One row the transition rules refuse refuses every row, and says which and why. */
    public function test_one_row_that_cannot_take_the_change_refuses_them_all(): void
    {
        $this->n2->forceFill(['serial_number' => '4PBA00000102'])->save();

        $this->postJson(self::APPLY, $this->body([$this->n1->id, $this->n2->id, $this->s1->id], 'service_status', 'جاهز للتفعيل'))
            ->assertStatus(422)
            ->assertJsonPath('code', 'bulk_rows_refused')
            ->assertJsonPath('rows', [[
                'account_id' => $this->n2->id, 'account_number' => '102', 'code' => 'service_status_blocked_serial_present',
            ]]);

        foreach ([$this->n1, $this->n2, $this->s1] as $account) {
            $this->assertSame('فعال', $account->fresh()->service_status);
        }
        $this->assertSame(0, AuditEvent::where('action', 'account.service_status_transitioned')->count());
        $refused = AuditEvent::where('action', AccountBulkEditService::AUDIT_REFUSED)->sole();
        $this->assertSame([['account_id' => $this->n2->id, 'reason' => 'service_status_blocked_serial_present']], $refused->metadata['refused_rows']);
    }

    /**
     * A failure while WRITING — after the plan passed and earlier rows were
     * written — takes those rows and their audit back with it.
     */
    public function test_a_failure_on_a_late_row_leaves_no_earlier_row_written(): void
    {
        $last = $this->s2;
        StarlinkAccount::updating(function (StarlinkAccount $account) use ($last): void {
            if ((int) $account->id === (int) $last->id) {
                throw new InvalidArgumentException('simulated_write_failure');
            }
        });

        $this->postJson(self::APPLY, $this->body([$this->n1->id, $this->n2->id, $this->s1->id, $last->id], 'ownership_type', 'إيجار'))
            ->assertStatus(422)->assertJsonPath('code', 'simulated_write_failure');

        $this->assertSame(0, StarlinkAccount::query()->where('ownership_type', 'إيجار')->count(), 'an earlier row survived');
        $this->assertSame(0, AuditEvent::where('action', 'account.updated')->count(), 'an earlier row\'s audit survived');
        $this->assertSame(0, AuditEvent::where('action', AccountBulkEditService::AUDIT_APPLIED)->count());
        $this->assertSame('simulated_write_failure', AuditEvent::where('action', AccountBulkEditService::AUDIT_REFUSED)->sole()->metadata['reason']);
    }

    // ---- the canonical rules -----------------------------------------------------

    public function test_service_status_keeps_the_one_row_vocabulary(): void
    {
        $this->postJson(self::APPLY, $this->body([$this->n1->id], 'service_status', 'ايقاف مؤقت'))->assertOk();
        $this->assertSame('إيقاف مؤقت', $this->n1->fresh()->service_status, 'the alias was not canonicalised');

        $this->postJson(self::APPLY, $this->body([$this->n1->id], 'service_status', 'شي ما'))
            ->assertStatus(422)->assertExactJson(['code' => 'service_status_not_approved']);
    }

    public function test_a_move_uses_the_canonical_place_rule(): void
    {
        // A place shared by two entities through the assignment table, created
        // under the second: the pair, not the place's own column, decides.
        EntityDistributionPlaceAssignment::query()->create([
            'entity_id' => $this->northEntity->id, 'distribution_place_id' => $this->northSecondPlace->id, 'is_active' => true,
        ]);
        $this->postJson(self::APPLY, $this->body([$this->n1->id], 'location', [
            'classification_id' => $this->north->id, 'entity_id' => $this->northEntity->id, 'distribution_place_id' => $this->northSecondPlace->id,
        ]))->assertOk()->assertJsonPath('changed', 1);

        // A place not linked to the entity, and an entity of another classification.
        $this->postJson(self::APPLY, $this->body([$this->n2->id], 'location', [
            'classification_id' => $this->north->id, 'entity_id' => $this->northEntity->id, 'distribution_place_id' => $this->southPlace->id,
        ]))->assertStatus(422)->assertJsonPath('code', 'place_outside_entity');
        $this->postJson(self::APPLY, $this->body([$this->n2->id], 'location', [
            'classification_id' => $this->north->id, 'entity_id' => $this->southEntity->id, 'distribution_place_id' => $this->southPlace->id,
        ]))->assertStatus(422)->assertJsonPath('code', 'entity_outside_classification');
        $this->assertSame($this->northSecondPlace->id, (int) $this->n2->fresh()->distribution_place_id);
    }

    /** A mass move opts into the relocation policy the one-row admin repair does not. */
    public function test_a_reserved_row_is_not_moved_and_neither_is_any_other(): void
    {
        $this->n2->forceFill(['reserved_at' => now()])->save();

        $this->postJson(self::APPLY, $this->body([$this->n1->id, $this->n2->id], 'location', $this->destination($this->southPlace)))
            ->assertStatus(422)
            ->assertJsonPath('code', 'bulk_rows_refused')
            ->assertJsonPath('rows.0.code', 'relocation_blocked_reserved');

        $this->assertSame($this->northPlace->id, (int) $this->n1->fresh()->distribution_place_id);
    }

    // ---- the preview --------------------------------------------------------------

    public function test_the_preview_counts_describes_and_writes_nothing(): void
    {
        $this->n2->forceFill(['service_status' => 'إيقاف مؤقت'])->save();

        $preview = $this->postJson(self::PREVIEW, $this->body([$this->n1->id, $this->n2->id, $this->s1->id], 'service_status', 'إيقاف مؤقت'))
            ->assertOk()->json();

        $this->assertSame(['operation', 'selected', 'changes', 'unchanged', 'target', 'before', 'blocked', 'can_apply'], array_keys($preview));
        $this->assertSame([3, 2, 1, true], [$preview['selected'], $preview['changes'], $preview['unchanged'], $preview['can_apply']]);
        $this->assertSame(['service_status' => 'إيقاف مؤقت'], $preview['target']);
        $this->assertSame([['value' => 'فعال', 'count' => 2], ['value' => 'إيقاف مؤقت', 'count' => 1]], $preview['before']);
        $this->assertSame([], $preview['blocked']);
        $this->assertSame('فعال', $this->n1->fresh()->service_status);
        $this->assertSame(0, AuditEvent::query()->where('action', 'like', 'account.%')->count(), 'a preview wrote or audited');
    }

    public function test_a_move_preview_names_the_destination_and_where_the_rows_are_now(): void
    {
        $preview = $this->postJson(self::PREVIEW, $this->body([$this->n1->id, $this->s1->id, $this->s2->id], 'location', $this->destination($this->northSecondPlace)))
            ->assertOk()->json();

        $this->assertSame([
            'classification' => ['id' => $this->north->id, 'name' => 'شركة الشمال'],
            'entity' => ['id' => $this->northSecondEntity->id, 'name' => 'فرع الشمال الثاني'],
            'distribution_place' => ['id' => $this->northSecondPlace->id, 'name' => 'مستودع الشمال الثاني'],
        ], $preview['target']);
        $this->assertSame([
            ['classification' => 'شركة الجنوب', 'entity' => 'فرع الجنوب', 'distribution_place' => 'مستودع الجنوب', 'count' => 2],
            ['classification' => 'شركة الشمال', 'entity' => 'فرع الشمال الأول', 'distribution_place' => 'مستودع الشمال', 'count' => 1],
        ], $preview['before']);
    }

    /** Eight entries at most, most frequent first; the eighth folds the rest into one count. */
    public function test_the_preview_folds_many_current_values_into_one_count(): void
    {
        $ids = [];
        foreach (range(1, 12) as $n) {
            $account = StarlinkAccount::createWithNumber(['account_number' => (string) (8000 + $n)]);
            // Type 1 on three rows, type 2 on two, every other type on one.
            $type = match (true) {
                $n <= 3 => 'نوع 1',
                $n <= 5 => 'نوع 2',
                default => 'نوع '.$n,
            };
            $account->forceFill(['classification_id' => $this->north->id, 'ownership_type' => $type])->saveQuietly();
            $ids[] = $account->id;
        }

        $before = $this->postJson(self::PREVIEW, $this->body($ids, 'ownership_type', 'ملك'))->assertOk()->json('before');

        $this->assertCount(8, $before);
        $this->assertSame([['value' => 'نوع 1', 'count' => 3], ['value' => 'نوع 2', 'count' => 2]], array_slice($before, 0, 2));
        $this->assertSame(['other' => true, 'count' => 2], $before[7], 'twelve rows in ten values: seven shown, three values folded');
        $this->assertSame(12, array_sum(array_column($before, 'count')));
    }

    /**
     * A reader on the restricted projection runs no bulk edit, whatever they
     * are granted.
     *
     * This replaced a narrower rule: the preview answered such a reader with
     * `before: null` for a column their table does not draw (row colour) and
     * counted the rows anyway — and `unchanged` over chosen subsets bisects
     * each row's hidden colour, as the refusal reasons (reserved, running
     * job) bisect state their projection omits. A security review found it;
     * the boundary is now the projection, not the column.
     */
    public function test_a_restricted_projection_reader_runs_no_bulk_edit_whatever_they_hold(): void
    {
        $supervisor = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR);
        foreach ([P::ACCOUNTS_SERVICE_STATUS_UPDATE, P::ACCOUNTS_UPDATE] as $key) {
            $this->rowOverride($supervisor, $key, P::EFFECT_ALLOW);
            $this->assertTrue($this->allows($supervisor, $key), $key);
        }
        (new UserScopeGrant)->forceFill(['user_id' => $supervisor->id, 'classification_id' => $this->north->id, 'granted_at' => now()])->save();
        $this->n1->forceFill(['ownership_type' => 'ملك'])->save();

        // Control: the same grants on the full projection are offered.
        $employee = $this->user(User::ROLE_EMPLOYEE);
        $capabilities = app(AccountCapabilities::class);
        $this->assertContains('ownership_type', $capabilities->bulkOperationsFor($employee->fresh()));
        $this->assertSame([], $capabilities->bulkOperationsFor($supervisor->fresh()));
        $this->assertSame([], $capabilities->bulkOperationsFor($this->user(User::ROLE_SENDER)->fresh()));

        $this->login($supervisor);
        $this->getJson('/api/accounts/starlink-accounts/filters')->assertOk()->assertJsonPath('bulk_operations', []);
        // Columns their table shows: refused all the same, and nothing counted.
        foreach (['service_status' => 'إيقاف مؤقت', 'ownership_type' => 'إيجار'] as $operation => $value) {
            $this->postJson(self::PREVIEW, $this->body([$this->n1->id], $operation, $value))
                ->assertStatus(403)->assertExactJson(['code' => 'permission_denied']);
            $this->postJson(self::APPLY, $this->body([$this->n1->id], $operation, $value))
                ->assertStatus(403)->assertExactJson(['code' => 'permission_denied']);
        }
        $this->assertSame('فعال', $this->n1->fresh()->service_status);
        $this->assertSame('ملك', $this->n1->fresh()->ownership_type);
    }

    public function test_a_refused_preview_says_which_rows_and_cannot_apply(): void
    {
        $this->n2->forceFill(['serial_number' => '4PBA00000102'])->save();

        $this->postJson(self::PREVIEW, $this->body([$this->n1->id, $this->n2->id], 'service_status', 'جاهز للتفعيل'))
            ->assertOk()
            ->assertJsonPath('can_apply', false)
            ->assertJsonPath('blocked.0.account_number', '102')
            ->assertJsonPath('blocked.0.code', 'service_status_blocked_serial_present');
    }

    /**
     * A preview is not an authorization, and apply does not trust it: a row
     * that changed in between is judged as it is now.
     */
    public function test_apply_rejudges_rows_that_changed_after_the_preview(): void
    {
        $this->postJson(self::PREVIEW, $this->body([$this->n1->id, $this->n2->id], 'service_status', 'جاهز للتفعيل'))
            ->assertOk()->assertJsonPath('can_apply', true);

        // Another employee: one row now holds the target, the other a serial.
        $this->n1->forceFill(['service_status' => 'جاهز للتفعيل'])->save();
        $this->n2->forceFill(['serial_number' => '4PBA00000102'])->save();

        $this->postJson(self::APPLY, $this->body([$this->n1->id, $this->n2->id], 'service_status', 'جاهز للتفعيل'))
            ->assertStatus(422)->assertJsonPath('code', 'bulk_rows_refused')->assertJsonPath('rows.0.account_id', $this->n2->id);

        // And a target value lands on the row as it is now when still valid.
        $this->n2->forceFill(['serial_number' => null])->save();
        $this->postJson(self::APPLY, $this->body([$this->n1->id, $this->n2->id], 'service_status', 'جاهز للتفعيل'))
            ->assertOk()->assertJsonPath('changed', 1)->assertJsonPath('unchanged', 1);
    }

    /** @param list<int> $ids
     * @return array<string,mixed>
     */
    private function body(array $ids, string $operation, mixed $value): array
    {
        return ['ids' => $ids, 'operation' => $operation, 'value' => $value];
    }

    /**
     * An append as the dialog sends it: previewed, and its token carried to apply.
     *
     * @param  list<int>  $ids
     * @return array<string,mixed>
     */
    private function previewedAppend(array $ids, string $text): array
    {
        $body = $this->body($ids, 'notes', ['mode' => 'append', 'text' => $text]);
        $token = $this->postJson(self::PREVIEW, $body)->assertOk()->json('preview_token');
        $this->assertIsString($token);

        return $body + ['preview_token' => $token];
    }

    /** @return array<string,mixed> the token's signed payload */
    private function decoded(string $token): array
    {
        return json_decode((string) base64_decode(strtr(explode('.', $token)[0], '-_', '+/')), true);
    }

    private function operationOf(string $token): string
    {
        return (string) $this->decoded($token)['o'];
    }

    /** @param array<string,mixed> $payload */
    private function signed(array $payload): string
    {
        $json = json_encode($payload, JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=').'.'.hash_hmac('sha256', 'bulk-notes-append|'.$json, (string) config('app.key'));
    }

    /**
     * @param  list<int>  $ids
     * @return array<int,?string>
     */
    private function notesOf(array $ids): array
    {
        return StarlinkAccount::query()->whereIn('id', $ids)->orderBy('id')->pluck('notes', 'id')->all();
    }

    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function sortedIds(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    /** @return array{classification_id:int,entity_id:int,distribution_place_id:int} */
    private function destination(DistributionPlace $place): array
    {
        return [
            'classification_id' => (int) $place->entity->classification_id,
            'entity_id' => (int) $place->entity_id,
            'distribution_place_id' => (int) $place->id,
        ];
    }
}
