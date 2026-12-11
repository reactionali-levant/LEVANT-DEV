<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Services\Telegram;

use App\Modules\StarlinkHelper\Services\DTO\CodeResult;
use App\Modules\StarlinkHelper\Services\DTO\RecentMessagesResult;
use App\Modules\StarlinkHelper\Services\RecentMailboxMessagesService;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Builds the Markdown messages the Telegram bot sends back to users.
 *
 * Strings are kept centralized so the controller stays focused on flow control
 * and so a future i18n pass only has to touch one file. The Arabic copy
 * matches the original bot UX so existing users see no behavior change.
 */
class TelegramMessageFormatter
{
    /**
     * Telegram refuses a sendMessage body past this, and the whole reply is
     * lost -- so `/emails` would answer nothing at all rather than answer
     * imperfectly.
     */
    public const TELEGRAM_MESSAGE_LIMIT = 4096;

    /**
     * How much of a SUBJECT is shown.
     *
     * Subjects are attacker-controlled and unbounded: nothing in SMTP stops a
     * sender putting four thousand characters in one, and five such messages
     * in one mailbox would have pushed the reply past the limit above. The
     * preview was already capped and the subject was not, which is the kind of
     * gap that only shows up on the one mailbox that has the problem.
     *
     * Bounded for DISPLAY only -- the stored header is untouched.
     */
    public const SUBJECT_LENGTH = 120;

    /**
     * And the account line, for the same reason: it is echoed back from what
     * the requester typed, and a valid email address can be 254 characters.
     */
    public const ACCOUNT_LENGTH = 120;

    public function help(): string
    {
        $msg  = "🤖 *كيف تستخدم البوت؟ (شرح مبسط)*\n\n";
        $msg .= "البوت بيجيبلك كود التفعيل من الإيميل فوراً. اتبع التالي:\n\n";
        $msg .= "1️⃣ *حساب ميني:* اكتب `m` متبوعة بالرقم. مثال: `m600`\n";
        $msg .= "2️⃣ *حساب ستاندارد:* اكتب `a` متبوعة بالرقم. مثال: `a600`\n";
        $msg .= "3️⃣ *اسم مخصص:* اكتب الاسم فقط بدون @ وبدون الدومين. مثال: `bg-25`\n\n";

        $limit = RecentMailboxMessagesService::MESSAGE_LIMIT;
        $msg .= "📬 *آخر الرسائل:* اختر `/emails` من قائمة الأوامر (/) ثم أرسل رقم الجهاز لعرض آخر {$limit} رسائل.\n";
        $msg .= "   أو اكتبهما معاً: `/emails m600`. يعمل `/messages` أيضاً.\n\n";
        $msg .= "⛔ *ملاحظات:*\n";
        $msg .= "• لو الإيميل غير موجود على السيرفر سيتأخر الرد قليلاً.\n";
        $msg .= "• البوت ما بيفهم \"مرحبا\" أو \"كيفك\".\n";
        $msg .= "• اصبر لحظة والكود بيكون عندك 🚀.";

        return $msg;
    }

    public function unauthorized(int|string $chatId): string
    {
        return "⛔ غير مصرح لك باستخدام هذا البوت.\nID: `{$chatId}`";
    }

    public function rateLimited(int $retryAfterSeconds): string
    {
        return "⏳ كثرة الطلبات. حاول مجدداً بعد {$retryAfterSeconds} ثانية.";
    }

    /** What a bare `/emails` asks — the slash menu sends the command alone. */
    public function askAccountForMessages(): string
    {
        $limit = RecentMailboxMessagesService::MESSAGE_LIMIT;

        return "📬 أرسل رقم الجهاز لعرض آخر {$limit} رسائل في بريده.\nمثال: `m600`";
    }

    public function invalidInput(): string
    {
        return "❌ صيغة غير مقبولة. أرسل `/help` لمعرفة الصيغ المتاحة.";
    }

    public function forbidden(string $email): string
    {
        $safe = $this->escape($email);

        // Phrasing is specific so the user understands this is an access
        // permission, not an IMAP credential failure.
        return "⛔ هذا الحساب غير مضاف ضمن صلاحياتك.\n"
            . "👤 *الحساب:* `{$safe}`\n"
            . "تواصل مع المسؤول لإضافته.";
    }

    public function serviceError(): string
    {
        return "⚠️ خطأ مؤقت في الخدمة. حاول مرة أخرى بعد قليل.";
    }

    public function scanning(string $email): string
    {
        $safe = $this->escape($email);

        return "🔍 جاري فحص: `{$safe}`\n⏳ لحظة من فضلك...";
    }

    public function result(string $email, CodeResult $result): string
    {
        $safe = $this->escape($email);

        return match ($result->status) {
            CodeResult::STATUS_FOUND     => "✅ *الكود:* `{$result->code}`",
            CodeResult::STATUS_EMPTY     => "📭 *صندوق الوارد فارغ*\nلم تصل أي رسالة لهذا الإيميل بعد: `{$safe}`",
            CodeResult::STATUS_NOT_FOUND => $this->notFoundMessage($safe, $result),
            CodeResult::STATUS_AUTH_ERROR => $this->authErrorMessage($safe),
            default                      => $this->serviceError(),
        };
    }

    /**
     * The newest few messages in a mailbox.
     *
     * Subjects and previews are operator-authored text from a third party, so
     * every one of them goes through escape() before it is wrapped in
     * Markdown. An unescaped backtick in a subject line does not render as a
     * backtick -- it opens a code span and swallows the rest of the message,
     * which is a formatting bug that reads exactly like mail going missing.
     */
    public function recentMessages(string $email, RecentMessagesResult $result): string
    {
        $safe = $this->escape($this->truncate($email, self::ACCOUNT_LENGTH));

        if ($result->status === RecentMessagesResult::STATUS_AUTH_ERROR) {
            return $this->authErrorMessage($safe);
        }

        if ($result->status === RecentMessagesResult::STATUS_EMPTY) {
            return "📭 *صندوق الوارد فارغ*\nلم تصل أي رسالة لهذا الإيميل بعد: `{$safe}`";
        }

        if (! $result->isSuccess()) {
            return $this->serviceError();
        }

        $msg = "📬 *آخر الرسائل*\n";
        $msg .= "👤 *الحساب:* `{$safe}`\n";
        $msg .= "ــــــــــــــــــــــــــــــــــــــــــــــــــــــــــــ\n";

        foreach ($result->messages as $index => $message) {
            $number = $index + 1;
            $subject = $this->escape($this->truncate($message->subject, self::SUBJECT_LENGTH));
            $preview = $this->escape($message->preview);

            // A message with no subject is ordinary, and an empty line where
            // the subject goes reads as a rendering failure.
            if ($subject === '') {
                $subject = '(بدون عنوان)';
            }

            $msg .= "\n*{$number}.* 🕒 {$this->formatReceivedAt($message->receivedAt)}\n";
            $msg .= "📩 *{$subject}*\n";

            if ($preview !== '') {
                $msg .= "   └ {$preview}\n";
            }
        }

        return $msg;
    }

    /**
     * The arrival time, in the application's own timezone.
     *
     * A Unix timestamp is an instant, not a time of day, so it has to be
     * rendered somewhere -- and rendering it in UTC would show 21:40 to a
     * reader for whom the message arrived at midnight. `config('app.timezone')`
     * is the one answer the rest of the platform already uses.
     *
     * A null timestamp prints a dash. The provider did not say when the
     * message arrived, and inventing "now" for a message that may be weeks old
     * is worse than admitting it.
     */
    private function formatReceivedAt(?int $timestamp): string
    {
        if ($timestamp === null) {
            return '—';
        }

        return (new DateTimeImmutable('@'.$timestamp))
            ->setTimezone(new DateTimeZone((string) config('app.timezone', 'UTC')))
            ->format('d/m/Y H:i');
    }

    private function notFoundMessage(string $email, CodeResult $result): string
    {
        $msg  = "❌ *لم يتم العثور على الكود*\n";
        $msg .= "👤 *الحساب:* `{$email}`\n";
        $msg .= "ــــــــــــــــــــــــــــــــــــــــــــــــــــــــــــ\n";
        $msg .= "🔍 بحثنا في آخر " . count($result->scanned) . " رسائل ولم نجد الكود.\n\n";

        if (!empty($result->scanned)) {
            $msg .= "📄 *الرسائل الموجودة:*\n";
            foreach ($result->scanned as $entry) {
                $subject = $this->escape((string) ($entry['subject'] ?? ''));
                $from    = $this->escape((string) ($entry['from'] ?? ''));
                $msg .= "📩 {$subject}\n   └ 👤 {$from}\n";
            }
        }

        $msg .= "\n💡 *للفائدة:* رسالة ستارلينك بدها كم ثانية لتوصل. عد للـ 5 وابعت مرة تانية.";

        return $msg;
    }

    private function authErrorMessage(string $email): string
    {
        $msg  = "⚠️ *فشل الدخول للحساب!*\n";
        $msg .= "👤 *الحساب:* `{$email}`\n";
        $msg .= "ــــــــــــــــــــــــــــــــــــــــــــــــــــــــــــ\n";
        $msg .= "تأكد أن الإيميل صحيح وموجود على السيرفر.\n";
        $msg .= "إذا الحساب صحيح ولم يعمل، تواصل مع المسؤول لمراجعة كلمة المرور المشتركة.";

        return $msg;
    }

    /**
     * Cut an untrusted field to a length, marking it when it was cut.
     *
     * Applied BEFORE escape(), deliberately. Escaping doubles the characters
     * it touches, so truncating afterwards could split a `\\` from the
     * character it escapes and leave a dangling backslash that swallows the
     * next one -- a bounded field that corrupts the message it was bounding.
     *
     * The message as a whole is never truncated. A reply cut at 4,096 bytes
     * would end mid-word with no indication, and the reader would have no way
     * to tell a short mailbox from a clipped answer; bounding the individual
     * fields keeps every message's structure intact.
     */
    private function truncate(string $value, int $max): string
    {
        return mb_strlen($value) <= $max ? $value : rtrim(mb_substr($value, 0, $max)).'…';
    }

    /**
     * Escape characters that would otherwise be interpreted as Markdown
     * formatting and break the message rendering inside Telegram.
     */
    private function escape(string $value): string
    {
        return str_replace(
            ['\\', '`', '*', '_', '[', ']'],
            ['\\\\', '\\`', '\\*', '\\_', '\\[', '\\]'],
            $value,
        );
    }
}
