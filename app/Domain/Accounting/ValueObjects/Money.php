<?php

namespace App\Domain\Accounting\ValueObjects;

use InvalidArgumentException;

final readonly class Money
{
    public function __construct(
        public int $minor,
        public string $currency = 'PKR',
    ) {}

    public static function zero(string $currency = 'PKR'): self
    {
        return new self(0, strtoupper($currency));
    }

    public static function fromMinor(int $minor, string $currency = 'PKR'): self
    {
        return new self($minor, strtoupper($currency));
    }

    public static function fromDecimal(string|int|float $amount, string $currency = 'PKR'): self
    {
        $normalized = is_string($amount)
            ? trim($amount)
            : number_format((float) $amount, 6, '.', '');

        if (! preg_match('/^-?\d+(\.\d+)?$/', $normalized)) {
            throw new InvalidArgumentException("Invalid decimal monetary value: {$amount}");
        }

        // Round half-up at minor unit (2 decimals) using BCMath
        $scaled = bcmul($normalized, '100', 4);
        $negative = str_starts_with($scaled, '-');
        $absScaled = $negative ? substr($scaled, 1) : $scaled;
        $rounded = bcadd($absScaled, '0.5000', 0);
        $minor = (int) ($negative ? '-'.$rounded : $rounded);

        return new self($minor, strtoupper($currency));
    }

    public static function multiplyQuantityByUnitMinor(string|int|float $quantity, int $unitPriceMinor, string $currency = 'PKR'): self
    {
        $qty = is_string($quantity) ? trim($quantity) : number_format((float) $quantity, 6, '.', '');
        if (! preg_match('/^-?\d+(\.\d+)?$/', $qty)) {
            throw new InvalidArgumentException("Invalid quantity: {$quantity}");
        }

        $product = bcmul($qty, (string) $unitPriceMinor, 4);
        $negative = str_starts_with($product, '-');
        $absProduct = $negative ? substr($product, 1) : $product;
        $rounded = bcadd($absProduct, '0.5000', 0);
        $minor = (int) ($negative ? '-'.$rounded : $rounded);

        return new self($minor, strtoupper($currency));
    }

    public function add(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->minor + $other->minor, $this->currency);
    }

    public function sub(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->minor - $other->minor, $this->currency);
    }

    public function abs(): self
    {
        return new self(abs($this->minor), $this->currency);
    }

    public function isZero(): bool
    {
        return $this->minor === 0;
    }

    public function isPositive(): bool
    {
        return $this->minor > 0;
    }

    public function isNegative(): bool
    {
        return $this->minor < 0;
    }

    public function toDecimal(): string
    {
        return bcdiv((string) $this->minor, '100', 2);
    }

    public function toFloat(): float
    {
        return (float) $this->toDecimal();
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new InvalidArgumentException("Currency mismatch: {$this->currency} vs {$other->currency}");
        }
    }
}
