<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\StarlinkHelper\Services\VerificationCodeExtractor;
use PHPUnit\Framework\TestCase;

class VerificationCodeExtractorTest extends TestCase
{
    private function extractor(): VerificationCodeExtractor
    {
        return new VerificationCodeExtractor([
            'sender_keywords'  => ['starlink'],
            'subject_keywords' => ['starlink', 'verification', 'رمز'],
            'code_pattern'     => '/\b(\d{6})\b/',
        ]);
    }

    public function test_recognises_starlink_sender(): void
    {
        $this->assertTrue($this->extractor()->isVerificationEmail('no-reply@starlink.com', 'Hello'));
    }

    public function test_recognises_verification_subject(): void
    {
        $this->assertTrue($this->extractor()->isVerificationEmail('foo@bar.com', 'Your verification code'));
    }

    public function test_recognises_arabic_keyword(): void
    {
        $this->assertTrue($this->extractor()->isVerificationEmail('foo@bar.com', 'رمز التحقق'));
    }

    public function test_rejects_unrelated_email(): void
    {
        $this->assertFalse($this->extractor()->isVerificationEmail('newsletter@x.com', 'Weekly digest'));
    }

    public function test_extracts_six_digit_code_from_html_body(): void
    {
        $body = '<html><body>Your code is <b>123456</b>.</body></html>';
        $this->assertSame('123456', $this->extractor()->extract($body));
    }

    public function test_extracts_first_six_digit_code_when_multiple(): void
    {
        $body = 'order 999999 placed on 2026-01-01 — code 123456';
        $this->assertSame('999999', $this->extractor()->extract($body));
    }

    public function test_returns_null_when_no_code(): void
    {
        $this->assertNull($this->extractor()->extract('No digits in here at all.'));
    }

    public function test_does_not_match_seven_digit_runs(): void
    {
        // \b ensures a 7-digit run does not match as a 6-digit code.
        $this->assertNull($this->extractor()->extract('Tracking 1234567 in transit.'));
    }
}
