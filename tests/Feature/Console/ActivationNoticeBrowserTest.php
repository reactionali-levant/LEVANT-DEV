<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use Tests\TestCase;

final class ActivationNoticeBrowserTest extends TestCase
{
    /**
     * The shipped «تقديم طلب» page in a real Chromium: the approved notice is
     * shown verbatim and accepted or cancelled per review.
     *
     * Named `_in_a_browser`, like every other test that launches one, and
     * skipped — never passed silently — where Playwright has no browser. It
     * was a plain name with no skip, so the sealed default suite launched
     * Chromium unannounced and failed outright on a machine without one.
     */
    public function test_new_activation_requires_its_visible_notice_before_a_web_request_in_a_browser(): void
    {
        $output = [];
        $exit = 1;
        exec('node '.escapeshellarg(base_path('tests/Support/activation-notice-browser.mjs')).' '.escapeshellarg(base_path()).' 2>&1', $output, $exit);
        $report = implode("\n", $output);
        if (str_starts_with(trim($report), 'SKIPPED')) {
            $this->markTestSkipped($report);
        }

        $this->assertSame(0, $exit, $report);
        $this->assertStringContainsString('all 8 activation-notice Chromium cases passed', $report);
    }
}
