<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\ValueObjects\AccountNumber;
use App\Modules\StarlinkIntake\Enums\ActivationPackage;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use Illuminate\Contracts\Config\Repository as Config;

final readonly class ActivationAccountFormatter
{
    public function __construct(private Config $config) {}

    public function number(IntakeActivationJob $job): AccountNumber
    {
        if ($job->account === null) {
            throw new \InvalidArgumentException('missing_activation_account');
        }

        return AccountNumber::from($job->account->account_number, $job->device_type);
    }

    public function email(IntakeActivationJob $job): string
    {
        return $this->emailFor($this->number($job));
    }

    /**
     * The company login for an operational number as a request carries it —
     * `271` or `M271`, the device type read off the grammar itself. Used by
     * the supplier handoff card, which has a request and no activation job.
     *
     * @throws \InvalidArgumentException when the number is not an account number
     */
    public function emailForNumber(string $accountNumber): string
    {
        $raw = strtoupper(trim($accountNumber));

        return $this->emailFor(AccountNumber::from($raw, str_starts_with($raw, 'M') ? DeviceType::Mini : DeviceType::Standard));
    }

    private function emailFor(AccountNumber $number): string
    {
        $email = (array) $this->config->get('starlink_intake.activation_workflow.email', []);
        $prefix = $number->deviceType === DeviceType::Mini ? ($email['mini_prefix'] ?? '') : ($email['standard_prefix'] ?? '');
        $localNumber = $number->deviceType === DeviceType::Mini ? (string) $number->numericPart : $number->value;
        $domain = (string) ($email['domain'] ?? '');
        if ($prefix === '' || $domain === '' || preg_match('/^[a-z0-9.-]+$/i', $domain) !== 1) {
            throw new \InvalidArgumentException('invalid_activation_email_config');
        }

        return $prefix.$localNumber.'@'.$domain;
    }

    public function customerAccountLine(IntakeActivationJob $job): string
    {
        return trim($job->customer_name).' '.$this->number($job)->value;
    }

    public function packageLabel(ActivationPackage $package): string
    {
        return match ($package) {
            ActivationPackage::OneHundredGb => '100 GB',
            ActivationPackage::Unlimited => 'الباقة المفتوحة',
            ActivationPackage::Commercial => 'الباقة المحددة في الطلب',
        };
    }
}
