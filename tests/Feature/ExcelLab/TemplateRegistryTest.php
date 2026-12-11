<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Modules\ExcelLab\Services\Templates\TemplateRegistry;
use InvalidArgumentException;
use Tests\Feature\ExcelLab\Support\DemoSimpleTemplate;
use Tests\TestCase;

class TemplateRegistryTest extends TestCase
{
    public function test_register_and_lookup_round_trip(): void
    {
        $r = new TemplateRegistry();
        $t = new DemoSimpleTemplate();

        $this->assertFalse($r->has($t->key()));
        $r->register($t);
        $this->assertTrue($r->has($t->key()));
        $this->assertSame($t, $r->get($t->key()));
    }

    public function test_unknown_key_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/template_unknown:made_up/');
        (new TemplateRegistry())->get('made_up');
    }

    public function test_keys_lists_registered_templates(): void
    {
        $r = new TemplateRegistry();
        $r->register(new DemoSimpleTemplate());
        $this->assertSame(['demo-simple-template-v1'], $r->keys());
    }
}
