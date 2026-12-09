<?php

namespace App\Domain\Accounting\DTO;

use App\Domain\Accounting\Enums\{EntryType, SubledgerType};
use InvalidArgumentException;

final readonly class JournalLine
{
    public function __construct(
        public int $accountId,
        public EntryType $entryType,
        public int $amountMinor,
        public ?SubledgerType $subledgerType = null,
        public ?int $subledgerId = null,
        public ?string $memo = null,
    ) {
        if ($accountId <= 0) {
            throw new InvalidArgumentException('Journal line accountId must be a positive integer.');
        }
        if ($amountMinor <= 0) {
            throw new InvalidArgumentException('Journal line amountMinor must be greater than zero.');
        }
        if ($subledgerType !== null && ($subledgerId === null || $subledgerId <= 0)) {
            throw new InvalidArgumentException("Subledger type {$subledgerType->value} requires a positive subledgerId.");
        }
        if ($subledgerType === null && $subledgerId !== null) {
            throw new InvalidArgumentException('subledgerId cannot be provided without subledgerType.');
        }
    }

    public function debitMinor(): int
    {
        return $this->entryType === EntryType::DEBIT ? $this->amountMinor : 0;
    }

    public function creditMinor(): int
    {
        return $this->entryType === EntryType::CREDIT ? $this->amountMinor : 0;
    }

    public function mirrored(?string $memo = null): self
    {
        return new self(
            accountId: $this->accountId,
            entryType: $this->entryType->opposite(),
            amountMinor: $this->amountMinor,
            subledgerType: $this->subledgerType,
            subledgerId: $this->subledgerId,
            memo: $memo ?? ($this->memo ? 'Reversal: '.$this->memo : 'Reversal entry'),
        );
    }

    public function toCanonicalArray(): array
    {
        return [
            'account_id' => $this->accountId,
            'entry_type' => $this->entryType->value,
            'amount_minor' => $this->amountMinor,
            'subledger_type' => $this->subledgerType?->value,
            'subledger_id' => $this->subledgerId,
        ];
    }
}
