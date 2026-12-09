<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('expense_categories', function (Blueprint $table) {
            $table->foreignId('account_id')->nullable()->after('description')->constrained('chart_of_accounts')->nullOnDelete();
        });

        foreach (['purchases', 'sales', 'payments', 'expenses', 'stock_adjustments'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->foreignId('gl_transaction_id')->nullable()->constrained('transactions')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['stock_adjustments', 'expenses', 'payments', 'sales', 'purchases'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropConstrainedForeignId('gl_transaction_id');
            });
        }

        Schema::table('expense_categories', function (Blueprint $table) {
            $table->dropConstrainedForeignId('account_id');
        });
    }
};
