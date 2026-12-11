<?php

declare(strict_types=1);

namespace Tests\Unit\StarlinkIntake;

use App\Modules\StarlinkIntake\Services\ActivationDestinationValidator;
use PHPUnit\Framework\TestCase;

final class ActivationDestinationValidatorTest extends TestCase
{
    public function test_topic_and_destination_rules_are_exact(): void
    {
        $validator = new ActivationDestinationValidator;

        $this->assertTrue($validator->validTopic(null));
        $this->assertTrue($validator->validTopic(1));
        $this->assertFalse($validator->validTopic(0));
        $this->assertFalse($validator->validTopic(-1));
        $this->assertFalse($validator->validTopic('1'));

        $this->assertTrue($validator->destinationsAreValid('-1001', null, '-1002', null));
        $this->assertFalse($validator->destinationsAreValid('-1001', null, '-1001', null));
        $this->assertFalse($validator->destinationsAreValid('-1001', 10, '-1001', 10));
        $this->assertTrue($validator->destinationsAreValid('-1001', 10, '-1001', 20));
        $this->assertTrue($validator->destinationsAreValid('-1001', null, '-1001', 10));
        $this->assertFalse($validator->destinationsAreValid('-1001', 0, '-1002', null));
        $this->assertFalse($validator->destinationsAreValid('-1001', -1, '-1002', null));
    }
}
