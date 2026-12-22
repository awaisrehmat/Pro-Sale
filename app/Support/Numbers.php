<?php

namespace App\Support;

use App\Tenancy\CompanyContext;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

final class Numbers
{
    public static function next(string $documentCode, CarbonInterface|string $date): string
    {
        $date = $date instanceof CarbonInterface ? $date : Carbon::parse($date);
        $period = $date->format('ym');
        $companyId = app(CompanyContext::class)->requireId();

        DB::table('document_number_sequences')->insertOrIgnore([
            'company_id' => $companyId,
            'document_code' => $documentCode,
            'period' => $period,
            'last_number' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $sequence = DB::table('document_number_sequences')
            ->where('company_id', $companyId)
            ->where('document_code', $documentCode)
            ->where('period', $period)
            ->lockForUpdate()
            ->first();

        $next = $sequence->last_number + 1;
        DB::table('document_number_sequences')
            ->where('company_id', $companyId)
            ->where('id', $sequence->id)
            ->update(['last_number' => $next, 'updated_at' => now()]);

        $monthLetter = chr(64 + (int) $date->format('n'));

        return $documentCode.'_'.$monthLetter.$date->format('y').'-'.str_pad((string) $next, 3, '0', STR_PAD_LEFT);
    }

    /**
     * Atomic, row-locked yearly or continuous sequence generator (e.g. PR-2026-0001, EMP-001).
     */
    public static function nextSequential(
        string $documentCode,
        string $periodKey,
        string $prefix,
        int $pad = 4,
        int $existingMax = 0,
        ?int $companyId = null
    ): string {
        $cid = $companyId ?? app(CompanyContext::class)->requireId();

        DB::table('document_number_sequences')->insertOrIgnore([
            'company_id' => $cid,
            'document_code' => $documentCode,
            'period' => $periodKey,
            'last_number' => max(0, $existingMax),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $sequence = DB::table('document_number_sequences')
            ->where('company_id', $cid)
            ->where('document_code', $documentCode)
            ->where('period', $periodKey)
            ->lockForUpdate()
            ->first();

        $next = max((int) $sequence->last_number, $existingMax) + 1;
        DB::table('document_number_sequences')
            ->where('company_id', $cid)
            ->where('id', $sequence->id)
            ->update(['last_number' => $next, 'updated_at' => now()]);

        return $prefix.str_pad((string) $next, $pad, '0', STR_PAD_LEFT);
    }
}
