<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use Tests\Feature\Platform\AccessControl\AccessControlTestCase;

/**
 * An account number typed with Arabic-Indic digits is the same number.
 *
 * The create form is used on Arabic keyboards, where the digit row types
 * ٠١٢٣٤٥٦٧٨٩ (or the Persian ۰۱۲۳۴۵۶۷۸۹). `AccountNumber` matches `\d` without
 * the `u` flag — ASCII 0-9 only — so «١٢٣٤» was refused
 * `invalid_account_number`, a refusal of a correct number in the wrong
 * script. The create request now folds those digits to ASCII before the value
 * object sees them; the stored identity is always ASCII.
 */
final class AccountNumberDigitsTest extends AccessControlTestCase
{
    private const STORE = '/api/accounts/starlink-accounts';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeaders(['Referer' => 'http://localhost/']);
        $this->login($this->user(User::ROLE_ADMIN));
    }

    public function test_arabic_indic_digits_are_stored_as_the_same_ascii_number(): void
    {
        $this->postJson(self::STORE, $this->body('١٢٣٤', 'standard'))
            ->assertCreated()
            ->assertJsonPath('account.account_number', '1234');

        $this->assertDatabaseHas('starlink_accounts', ['account_number' => '1234']);
    }

    public function test_persian_digits_after_the_mini_prefix_are_folded_too(): void
    {
        $this->postJson(self::STORE, $this->body('M۵۶۷', 'mini'))
            ->assertCreated()
            ->assertJsonPath('account.account_number', 'M567');
    }

    public function test_the_folded_number_still_collides_with_an_existing_one(): void
    {
        // 101 is a fixture account; typing it in Arabic digits is the same account.
        $this->postJson(self::STORE, $this->body('١٠١', 'standard'))
            ->assertStatus(422)->assertJsonPath('code', 'account_number_taken');
        $this->assertSame(1, StarlinkAccount::query()->where('account_number', '101')->count());
    }

    public function test_ascii_numbers_and_real_garbage_are_unchanged(): void
    {
        $this->postJson(self::STORE, $this->body('4321', 'standard'))
            ->assertCreated()->assertJsonPath('account.account_number', '4321');

        // Arabic letters are not digits: still refused, never guessed at.
        $this->postJson(self::STORE, $this->body('م١٢', 'mini'))
            ->assertStatus(422)->assertJsonPath('code', 'invalid_account_number');
    }

    /** @return array<string,mixed> */
    private function body(string $number, string $deviceType): array
    {
        return [
            'account_number' => $number,
            'device_type' => $deviceType,
            'classification_id' => (int) $this->north->id,
            'entity_id' => (int) $this->northEntity->id,
            'distribution_place_id' => (int) $this->northPlace->id,
        ];
    }
}
