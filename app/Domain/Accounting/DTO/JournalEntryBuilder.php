<?php

namespace App\Domain\Accounting\DTO;

use App\Domain\Accounting\Enums\{EntryType, PostingChannel, SubledgerType, SystemAccountTag};
use App\Domain\Accounting\ValueObjects\Money;
use App\Models\ChartOfAccount;
use Carbon\Carbon;
use Carbon\CarbonInterface;

final class JournalEntryBuilder
{
    /** @var list<JournalLine> */
    private array $lines = [];

    private PostingChannel $postingChannel = PostingChannel::SYSTEM;

    private ?string $sourceDocumentType = null;

    private ?int $sourceDocumentId = null;

    private ?int $approvedBy = null;

    private string $currencyCode = 'PKR';

    private ?string $description = null;

    private ?int $reversalOfTransactionId = null;

    private ?string $reversalReason = null;

    private array $auditSnapshot = [];

    private bool $allowSoftClosed = false;

    private ?int $legacyTransactionId = null;

    private function __construct(
        public readonly string $eventType,
        public readonly string $postingDate,
        public readonly string $idempotencyKey,
        public readonly int $createdBy,
    ) {}

    public static function forEvent(
        string $eventType,
        CarbonInterface|string $postingDate,
        string $idempotencyKey,
        int $createdBy,
    ): self {
        $normalizedDate = $postingDate instanceof CarbonInterface
            ? $postingDate->toDateString()
            : Carbon::parse($postingDate)->toDateString();

        return new self($eventType, $normalizedDate, trim($idempotencyKey), $createdBy);
    }

    public function channel(PostingChannel $channel): self
    {
        $this->postingChannel = $channel;

        return $this;
    }

    public function source(string $documentType, int $documentId): self
    {
        $this->sourceDocumentType = $documentType;
        $this->sourceDocumentId = $documentId;

        return $this;
    }

    public function approvedBy(?int $userId): self
    {
        $this->approvedBy = $userId;

        return $this;
    }

    public function currency(string $currencyCode): self
    {
        $this->currencyCode = strtoupper(substr(trim($currencyCode) ?: 'PKR', 0, 3));

        return $this;
    }

    public function description(?string $description): self
    {
        $this->description = $description;

        return $this;
    }

    public function reversalOf(int $transactionId, string $reason): self
    {
        $this->reversalOfTransactionId = $transactionId;
        $this->reversalReason = trim($reason);
        $this->postingChannel = PostingChannel::REVERSAL;

        return $this;
    }

    public function auditSnapshot(array $snapshot): self
    {
        $this->auditSnapshot = $snapshot;

        return $this;
    }

    public function allowSoftClosed(bool $allow = true): self
    {
        $this->allowSoftClosed = $allow;

        return $this;
    }

    public function legacyTransactionId(?int $legacyId): self
    {
        $this->legacyTransactionId = $legacyId;

        return $this;
    }

    public function debit(
        int|ChartOfAccount|SystemAccountTag $account,
        Money|int $amount,
        ?SubledgerType $subledgerType = null,
        ?int $subledgerId = null,
        ?string $memo = null,
    ): self {
        return $this->addEntry($account, EntryType::DEBIT, $amount, $subledgerType, $subledgerId, $memo);
    }

    public function credit(
        int|ChartOfAccount|SystemAccountTag $account,
        Money|int $amount,
        ?SubledgerType $subledgerType = null,
        ?int $subledgerId = null,
        ?string $memo = null,
    ): self {
        return $this->addEntry($account, EntryType::CREDIT, $amount, $subledgerType, $subledgerId, $memo);
    }

    public function addLine(JournalLine $line): self
    {
        $this->lines[] = $line;

        return $this;
    }

    /** @return list<JournalLine> */
    public function lines(): array
    {
        return $this->lines;
    }

    public function postingChannel(): PostingChannel
    {
        return $this->postingChannel;
    }

    public function sourceDocumentType(): ?string
    {
        return $this->sourceDocumentType;
    }

    public function sourceDocumentId(): ?int
    {
        return $this->sourceDocumentId;
    }

    public function approvedById(): ?int
    {
        return $this->approvedBy;
    }

    public function currencyCode(): string
    {
        return $this->currencyCode;
    }

    public function descriptionText(): ?string
    {
        return $this->description;
    }

    public function reversalOfTransactionId(): ?int
    {
        return $this->reversalOfTransactionId;
    }

    public function reversalReasonText(): ?string
    {
        return $this->reversalReason;
    }

    public function auditSnapshotData(): array
    {
        return $this->auditSnapshot;
    }

    public function allowsSoftClosed(): bool
    {
        return $this->allowSoftClosed;
    }

    public function getLegacyTransactionId(): ?int
    {
        return $this->legacyTransactionId;
    }

    public function totalDebitMinor(): int
    {
        $sum = 0;
        foreach ($this->lines as $line) {
            $sum += $line->debitMinor();
        }

        return $sum;
    }

    public function totalCreditMinor(): int
    {
        $sum = 0;
        foreach ($this->lines as $line) {
            $sum += $line->creditMinor();
        }

        return $sum;
    }

    public function payloadHash(): string
    {
        $canonical = [
            'event_type' => $this->eventType,
            'posting_date' => $this->postingDate,
            'posting_channel' => $this->postingChannel->value,
            'currency_code' => $this->currencyCode,
            'source_document_type' => $this->sourceDocumentType,
            'source_document_id' => $this->sourceDocumentId,
            'reversal_of_transaction_id' => $this->reversalOfTransactionId,
            'lines' => array_map(fn (JournalLine $line) => $line->toCanonicalArray(), $this->lines),
        ];

        return hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));
    }

    private function addEntry(
        int|ChartOfAccount|SystemAccountTag $account,
        EntryType $entryType,
        Money|int $amount,
        ?SubledgerType $subledgerType,
        ?int $subledgerId,
        ?string $memo,
    ): self {
        $accountId = match (true) {
            $account instanceof ChartOfAccount => $account->id,
            $account instanceof SystemAccountTag => ChartOfAccount::byTag($account)->id,
            default => $account,
        };
        $minor = $amount instanceof Money ? $amount->minor : $amount;

        return $this->addLine(new JournalLine($accountId, $entryType, $minor, $subledgerType, $subledgerId, $memo));
    }
}
