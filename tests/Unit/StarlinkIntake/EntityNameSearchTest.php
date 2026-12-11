<?php

declare(strict_types=1);

namespace Tests\Unit\StarlinkIntake;

use App\Modules\Accounts\Models\Entity;
use App\Modules\StarlinkIntake\Services\EntityBound\ClassificationChoice;
use App\Modules\StarlinkIntake\Services\EntityBound\EntityChoice;
use App\Modules\StarlinkIntake\Services\EntityBound\EntityNameSearch;
use PHPUnit\Framework\TestCase;

/**
 * The branch-name matcher on its own: only an exact, unique name chooses;
 * everything looser is a list, and text that cannot be a name matches nothing.
 */
final class EntityNameSearchTest extends TestCase
{
    public function test_only_an_exact_unique_name_resolves(): void
    {
        [$clinic, $school, $hospital] = $this->branches('Alpha Clinic', 'مدرسة النور', 'مستشفى الزهور');

        // Exact once the estate's canonical form is applied, and case folded.
        foreach (['Alpha Clinic', 'alpha clinic', "  ALPHA \t  clinic "] as $typed) {
            $found = EntityNameSearch::in([$clinic, $school, $hospital], $typed);
            $this->assertSame([EntityNameSearch::EXACT, $clinic], [$found->kind, $found->resolved()], $typed);
        }

        // Composed and decomposed Unicode are one name, as they are to the estate.
        $decomposed = "Cafe\u{0301}";
        [$cafe] = $this->branches("Caf\u{00E9}");
        $this->assertSame($cafe, EntityNameSearch::in([$cafe], $decomposed)->resolved());

        $this->assertSame($school, EntityNameSearch::in([$clinic, $school], 'مدرسة النور')->resolved());
    }

    public function test_a_shared_name_is_a_list_never_a_choice(): void
    {
        [$first, $second, $other] = $this->branches('مدرسة النور', 'مدرسة النور', 'مدرسة الأمل');

        $found = EntityNameSearch::in([$first, $other, $second], 'مدرسة النور');

        $this->assertSame(EntityNameSearch::SAME_NAME, $found->kind);
        $this->assertSame([$first, $second], $found->entities);
        $this->assertNull($found->resolved());
    }

    public function test_part_of_a_name_is_a_list_never_a_choice_even_of_one(): void
    {
        [$hospital, $school, $hope] = $this->branches('مستشفى الزهور', 'مدرسة النور', 'مدرسة الأمل');

        $one = EntityNameSearch::in([$hospital, $school, $hope], 'الزهور');
        $this->assertSame([EntityNameSearch::PARTIAL, [$hospital]], [$one->kind, $one->entities]);
        $this->assertNull($one->resolved());

        // Letter forms people type interchangeably are folded for a candidate…
        $loose = EntityNameSearch::in([$hospital, $school, $hope], 'مدرسة الامل');
        $this->assertSame([EntityNameSearch::PARTIAL, [$hope]], [$loose->kind, $loose->entities]);
        $this->assertNull($loose->resolved());

        // …and the shared part of several lists all of them, in order.
        $this->assertSame([$school, $hope], EntityNameSearch::in([$hospital, $school, $hope], 'مدرسة')->entities);
    }

    public function test_what_cannot_be_a_name_matches_nothing(): void
    {
        [$school] = $this->branches('مدرسة النور');

        foreach (['', '   ', 'م', str_repeat('م', 161), "\xC3\x28", 'غير موجود'] as $typed) {
            $found = EntityNameSearch::in([$school], $typed);
            $this->assertSame([EntityNameSearch::NONE, []], [$found->kind, $found->entities], bin2hex($typed));
        }
    }

    public function test_a_same_named_button_carries_its_code_and_never_outgrows_one(): void
    {
        $named = EntityChoice::named('Q4VJMN', 'مدرسة النور');
        $this->assertSame('مدرسة النور · Q4VJMN', $named->withCode()->label);
        $this->assertSame('Q4VJMN', $named->withCode()->code);

        $long = EntityChoice::named('Q4VJMN', str_repeat('ف', 80))->withCode();
        $this->assertSame(EntityChoice::LABEL_LIMIT, mb_strlen($long->label));
        $this->assertStringEndsWith('… · Q4VJMN', $long->label);

        // A branch drawn by its code has nothing to add.
        $this->assertSame('Q4VJMN', EntityChoice::byCode('Q4VJMN')->withCode()->label);
    }

    public function test_a_classification_button_is_its_name_or_its_branches_and_carries_only_the_id(): void
    {
        $named = ClassificationChoice::named(7, '  شركة ألفا ');
        $this->assertSame(['شركة ألفا', true, 'nb:cls:7'], [$named->label, $named->named, $named->callbackData()]);
        $this->assertSame(EntityChoice::LABEL_LIMIT, mb_strlen(ClassificationChoice::named(7, str_repeat('ش', 80))->label));

        $drawn = ClassificationChoice::byBranches(9, [EntityChoice::byCode('Q4VJMN'), EntityChoice::byCode('6AK3H7'), EntityChoice::byCode('B29RHT')]);
        $this->assertSame(['Q4VJMN، 6AK3H7 +1', false, 'nb:cls:9'], [$drawn->label, $drawn->named, $drawn->callbackData()]);
    }

    /** @return list<Entity> */
    private function branches(string ...$names): array
    {
        return array_map(static function (string $name): Entity {
            $entity = new Entity;
            $entity->setRawAttributes(['name' => $name]);

            return $entity;
        }, $names);
    }
}
