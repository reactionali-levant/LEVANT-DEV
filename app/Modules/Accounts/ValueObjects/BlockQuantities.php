<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

use InvalidArgumentException;

/**
 * How many data blocks of each size one configuration carries — size in GB to
 * a positive count, sizes ascending, zero counts dropped. One canonical
 * spelling (`key()`) so "500 then 50" and "50 then 500" are the same row, and
 * a quantity is a whole number of blocks, never a string or a fraction.
 *
 * It knows nothing of limits: whether a combination may be sold is the plan's
 * block rules, checked by `ConfigurationRules`.
 */
final readonly class BlockQuantities
{
    /** No real configuration approaches these; they bound malformed input. */
    private const MAX_SIZE_GB = 1_000_000;

    private const MAX_QUANTITY = 10_000;

    /** @param array<int,int> $quantities size (GB) => count, ascending, all > 0 */
    private function __construct(private array $quantities) {}

    /**
     * @param  array<mixed,mixed>  $input  size (GB) => count
     *
     * @throws InvalidArgumentException `block_quantities_invalid`
     */
    public static function fromInput(array $input): self
    {
        $quantities = [];
        foreach ($input as $size => $count) {
            $size = self::wholeNumber($size);
            $count = self::wholeNumber($count);
            if ($size === null || $size < 1 || $size > self::MAX_SIZE_GB || $count === null || $count < 0 || $count > self::MAX_QUANTITY) {
                throw new InvalidArgumentException('block_quantities_invalid');
            }
            if (array_key_exists($size, $quantities)) {
                throw new InvalidArgumentException('block_quantities_invalid');
            }
            $quantities[$size] = $count;
        }

        return self::canonical($quantities);
    }

    /** @param array<mixed,mixed>|null $stored */
    public static function fromStored(?array $stored): self
    {
        return self::fromInput($stored ?? []);
    }

    /** @param array<int,int> $quantities */
    private static function canonical(array $quantities): self
    {
        $quantities = array_filter($quantities, static fn (int $count): bool => $count > 0);
        ksort($quantities, SORT_NUMERIC);

        return new self($quantities);
    }

    private static function wholeNumber(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\d{1,9}$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    /** "50x2+500x1"; "none" for a configuration that carries no blocks. */
    public function key(): string
    {
        if ($this->quantities === []) {
            return 'none';
        }

        return implode('+', array_map(
            static fn (int $size, int $count): string => $size.'x'.$count,
            array_keys($this->quantities),
            $this->quantities,
        ));
    }

    /** @return array<int,int> size (GB) => count, ascending */
    public function toArray(): array
    {
        return $this->quantities;
    }

    /** @return list<int> */
    public function sizes(): array
    {
        return array_keys($this->quantities);
    }

    public function quantityOf(int $sizeGb): int
    {
        return $this->quantities[$sizeGb] ?? 0;
    }

    public function totalBlocks(): int
    {
        return array_sum($this->quantities);
    }

    public function totalDataGb(): int
    {
        $total = 0;
        foreach ($this->quantities as $size => $count) {
            $total += $size * $count;
        }

        return $total;
    }

    /** "2×50GB + 1×500GB" — the display spelling every surface shares. */
    public function label(): string
    {
        if ($this->quantities === []) {
            return 'بدون حزم بيانات';
        }

        return implode(' + ', array_map(
            static fn (int $size, int $count): string => $count.'×'.$size.'GB',
            array_keys($this->quantities),
            $this->quantities,
        ));
    }

    public function equals(self $other): bool
    {
        return $this->quantities === $other->quantities;
    }
}
