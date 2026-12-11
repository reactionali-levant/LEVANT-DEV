<?php

declare(strict_types=1);

namespace Tests\Unit\StarlinkIntake;

use App\Modules\Accounts\Services\Telegram\EntityTelegramNamePolicy;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ActivationWorkflowGate;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Modules\StarlinkIntake\Services\Telegram\SubmissionEntityName;
use Tests\TestCase;

final class IntakeMessageCatalogTest extends TestCase
{
    public function test_messages_are_non_empty_and_interpolate(): void
    {
        $c = new IntakeMessageCatalog(new SubmissionEntityName(new EntityTelegramNamePolicy), new EntityTelegramNamePolicy, app(ActivationWorkflowGate::class));

        $this->assertNotSame('', $c->help());
        $this->assertNotSame('', $c->askIdentifier());

        $sub = new IntakeSubmission([
            'identifier_type' => 'serial', 'identifier_value' => 'M1HT00998877',
            'holder_name' => 'Ahmad Ali', 'customer_party' => 'جهة الاختبار', 'device_type' => 'mini',
        ]);
        // With a Telegram username: show @handle and NOT the numeric id.
        $topic = $c->submissionForTopic($sub, 'Ops Partner', '12345', 'ahmad_user');
        $this->assertStringContainsString('Ahmad Ali', $topic);
        // The entity is deliberately NOT here. Nothing about the hierarchy
        // reaches Telegram, for a sender or for the operator reading this card.
        $this->assertStringNotContainsString('جهة الاختبار', $topic);
        $this->assertStringContainsString('@ahmad_user', $topic);
        $this->assertStringNotContainsString('12345', $topic);

        // Without a username: fall back to the numeric id.
        $fallback = $c->submissionForTopic($sub, 'Ops Partner', '12345', null);
        $this->assertStringContainsString('#12345', $fallback);
    }

    public function test_status_label_is_per_command(): void
    {
        $c = new IntakeMessageCatalog(new SubmissionEntityName(new EntityTelegramNamePolicy), new EntityTelegramNamePolicy, app(ActivationWorkflowGate::class));

        $this->assertSame('تم التفعيل', $c->statusLabel('new_activation', IntakeSubmission::STATUS_DONE));
        $this->assertSame('لم يتم الحل', $c->statusLabel('fault', IntakeSubmission::STATUS_NOT_DONE));
        $this->assertSame('تم التغيير', $c->statusLabel('password_change', IntakeSubmission::STATUS_DONE));
        $this->assertSame('قيد المعالجة', $c->statusLabel('fault', IntakeSubmission::STATUS_PENDING));
    }

    public function test_status_inquiry_shows_note_only_when_present(): void
    {
        $c = new IntakeMessageCatalog(new SubmissionEntityName(new EntityTelegramNamePolicy), new EntityTelegramNamePolicy, app(ActivationWorkflowGate::class));

        $withNote = new IntakeSubmission(['reference' => 'ABCD2345', 'command' => 'fault', 'status' => 'done', 'note' => 'تم الإصلاح']);
        $msg = $c->statusInquiry($withNote);
        $this->assertStringContainsString('ABCD2345', $msg);
        $this->assertStringContainsString('تم الحل', $msg);
        $this->assertStringContainsString('تم الإصلاح', $msg);

        $noNote = new IntakeSubmission(['reference' => 'WXYZ2345', 'command' => 'fault', 'status' => 'pending']);
        $this->assertStringNotContainsString('ملاحظة', $c->statusInquiry($noNote));
    }

    public function test_operator_card_shows_the_sender_identifier(): void
    {
        $c = new IntakeMessageCatalog(new SubmissionEntityName(new EntityTelegramNamePolicy), new EntityTelegramNamePolicy, app(ActivationWorkflowGate::class));

        $withUser = new IntakeSubmission([
            'reference' => 'AAAA2345', 'command' => 'new_activation',
            'identifier_value' => 'M1HT00998877', 'device_type' => 'mini',
            'holder_name' => 'Ahmad', 'customer_party' => 'جهة الاختبار', 'sender_label' => 'Partner',
            'sender_username' => 'ahmad_user', 'sender_telegram_id' => '12345', 'status' => 'pending',
        ]);
        $this->assertStringContainsString('@ahmad_user', $c->operatorCard($withUser));
        $this->assertStringNotContainsString('جهة الاختبار', $c->operatorCard($withUser));

        $noUser = new IntakeSubmission([
            'reference' => 'BBBB2345', 'command' => 'new_activation',
            'identifier_value' => 'M1HT00998877', 'device_type' => 'mini',
            'holder_name' => 'Ahmad', 'sender_label' => 'Partner',
            'sender_telegram_id' => '12345', 'status' => 'pending',
        ]);
        $this->assertStringContainsString('#12345', $c->operatorCard($noUser));
    }
}
