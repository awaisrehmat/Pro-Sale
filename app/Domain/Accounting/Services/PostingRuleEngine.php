<?php

namespace App\Domain\Accounting\Services;

use App\Domain\Accounting\DTO\JournalEntryBuilder;
use App\Domain\Accounting\Enums\{PostingChannel, SubledgerType, SystemAccountTag};
use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{ChartOfAccount, PostingRule};
use InvalidArgumentException;
use RuntimeException;

class PostingRuleEngine
{
    /**
     * Build a balanced JournalEntryBuilder from a tenant-scoped posting_rules template.
     *
     * @param  array<string, Money|int>  $amounts  Map of amount_key => Money or integer minor units
     * @param  array<string, mixed>  $context  Context keys: supplier_id, customer_id, employee_id, payment_method, expense_account_id, source_document_type, source_document_id, description, currency, approved_by, audit_snapshot, channel
     */
    public function buildFromRule(
        string $ruleCode,
        array $amounts,
        array $context,
        string $postingDate,
        string $idempotencyKey,
        int $createdBy,
    ): JournalEntryBuilder {
        $rule = PostingRule::with('lines')
            ->where('rule_code', $ruleCode)
            ->where('is_active', true)
            ->first();

        if (! $rule) {
            throw new RuntimeException("Active posting rule '{$ruleCode}' not found for the current company.");
        }

        $builder = JournalEntryBuilder::forEvent($rule->event_type, $postingDate, $idempotencyKey, $createdBy)
            ->channel($context['channel'] ?? PostingChannel::SYSTEM)
            ->currency((string) ($context['currency'] ?? 'PKR'))
            ->approvedBy(isset($context['approved_by']) ? (int) $context['approved_by'] : null)
            ->description((string) ($context['description'] ?? $rule->name))
            ->auditSnapshot([
                'rule_code' => $rule->rule_code,
                'rule_version' => $rule->version,
                ...($context['audit_snapshot'] ?? []),
            ]);

        if (! empty($context['source_document_type']) && ! empty($context['source_document_id'])) {
            $builder->source((string) $context['source_document_type'], (int) $context['source_document_id']);
        }

        if (! empty($context['allow_soft_closed'])) {
            $builder->allowSoftClosed(true);
        }

        foreach ($rule->lines as $ruleLine) {
            $rawAmount = $amounts[$ruleLine->amount_key] ?? 0;
            $amountMinor = $rawAmount instanceof Money ? $rawAmount->minor : (int) $rawAmount;

            if ($amountMinor <= 0) {
                if ($ruleLine->is_optional) {
                    continue;
                }
                throw new InvalidArgumentException(
                    "Posting rule '{$ruleCode}' requires a positive amount for '{$ruleLine->amount_key}', got {$amountMinor}."
                );
            }

            $accountId = $this->resolveAccountId($ruleLine->account_id, $ruleLine->account_system_tag, $context);
            $subledgerType = $ruleLine->subledger_type;
            $subledgerId = null;

            if ($subledgerType instanceof SubledgerType) {
                $key = $ruleLine->subledger_key;
                $subledgerId = $key && isset($context[$key]) ? (int) $context[$key] : null;
            }

            $memo = $this->interpolateMemo($ruleLine->memo_template, $context);

            if ($ruleLine->entry_type->value === 'D') {
                $builder->debit($accountId, $amountMinor, $subledgerType, $subledgerId, $memo);
            } else {
                $builder->credit($accountId, $amountMinor, $subledgerType, $subledgerId, $memo);
            }
        }

        return $builder;
    }

    private function resolveAccountId(?int $explicitAccountId, ?string $systemTag, array $context): int
    {
        if ($explicitAccountId !== null) {
            return $explicitAccountId;
        }

        if ($systemTag === '{payment_account_tag}') {
            $method = (string) ($context['payment_method'] ?? 'cash');

            return ChartOfAccount::byTag(SystemAccountTag::forPaymentMethod($method))->id;
        }

        if ($systemTag === '{expense_account_tag}') {
            if (! empty($context['expense_account_id'])) {
                return (int) $context['expense_account_id'];
            }

            return ChartOfAccount::byTag(SystemAccountTag::OPERATING_EXPENSE_DEFAULT)->id;
        }

        if (! $systemTag) {
            throw new RuntimeException('Posting rule line has neither account_id nor account_system_tag.');
        }

        return ChartOfAccount::byTag($systemTag)->id;
    }

    private function interpolateMemo(?string $template, array $context): ?string
    {
        if ($template === null) {
            return null;
        }

        return preg_replace_callback('/\{([a-zA-Z0-9_]+)\}/', function (array $matches) use ($context) {
            $value = $context[$matches[1]] ?? '';

            return is_scalar($value) ? (string) $value : '';
        }, $template);
    }
}
