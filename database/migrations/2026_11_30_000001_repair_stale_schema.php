<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Repairs stale copies of the schema (e.g. ms_hd_accountancy_new) that were
 * left at the pre-October-2026 shape while their migrations table incorrectly
 * marks the newer migrations as applied. Every change is guarded, so this is
 * a no-op on databases that already have the current schema (production).
 *
 * No table and no existing column is dropped.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('account_heads')) {
            // Chart-of-accounts level 2 + contra/normal balance (used by the
            // seeders, admin screens and every financial report).
            if (! Schema::hasColumn('account_heads', 'account_sub_type_id')) {
                Schema::table('account_heads', function (Blueprint $table) {
                    $table->foreignId('account_sub_type_id')->nullable()->after('account_type_id')
                        ->constrained('account_sub_types')->nullOnDelete();
                });
            }

            if (! Schema::hasColumn('account_heads', 'normal_balance')) {
                Schema::table('account_heads', function (Blueprint $table) {
                    $table->enum('normal_balance', ['debit', 'credit'])->default('debit')->after('name');
                });
            }

            // Bank-sourced heads have no type once the old VAT types are gone.
            if (! $this->isNullable('account_heads', 'account_type_id')) {
                if ($this->hasForeignKey('account_heads', 'account_type_id')) {
                    Schema::table('account_heads', fn (Blueprint $table) => $table->dropForeign(['account_type_id']));
                }
                DB::statement('ALTER TABLE `account_heads` MODIFY `account_type_id` BIGINT UNSIGNED NULL');
            }
            if (! $this->hasForeignKey('account_heads', 'account_type_id')) {
                Schema::table('account_heads', function (Blueprint $table) {
                    $table->foreign('account_type_id')->references('id')->on('account_types')->nullOnDelete();
                });
            }
        }

        if (Schema::hasTable('transactions')) {
            // Bank ledger rows carry no receipt, so receipt_id must allow NULL
            // and the entry needs its own bank/scope/date link (as in live).
            if (! Schema::hasColumn('transactions', 'bank_entry_id')) {
                Schema::table('transactions', function (Blueprint $table) {
                    $table->foreignId('bank_entry_id')->nullable()->after('receipt_id')
                        ->constrained('bank_entries')->cascadeOnDelete();
                });
            }

            if (! Schema::hasColumn('transactions', 'client_id')) {
                Schema::table('transactions', function (Blueprint $table) {
                    $table->foreignId('client_id')->nullable()->after('bank_entry_id')
                        ->constrained('clients')->nullOnDelete();
                });
            }

            if (! Schema::hasColumn('transactions', 'entry_date')) {
                Schema::table('transactions', function (Blueprint $table) {
                    $table->date('entry_date')->nullable()->after('client_id');
                });
            }

            if (! $this->hasIndex('transactions', 'transactions_client_entry_date_index')) {
                Schema::table('transactions', function (Blueprint $table) {
                    $table->index(['client_id', 'entry_date'], 'transactions_client_entry_date_index');
                });
            }

            if (! $this->isNullable('transactions', 'receipt_id')) {
                if ($this->hasForeignKey('transactions', 'receipt_id')) {
                    Schema::table('transactions', fn (Blueprint $table) => $table->dropForeign(['receipt_id']));
                }
                DB::statement('ALTER TABLE `transactions` MODIFY `receipt_id` BIGINT UNSIGNED NULL');
            }
            if (! $this->hasForeignKey('transactions', 'receipt_id')) {
                Schema::table('transactions', function (Blueprint $table) {
                    $table->foreign('receipt_id')->references('id')->on('receipts')->cascadeOnDelete();
                });
            }
        }
    }

    public function down(): void
    {
        // No-op on purpose: this only restores missing schema on stale copies.
        // Reverting would mean dropping columns, which would lose data.
    }

    private function isNullable(string $table, string $column): bool
    {
        $row = DB::selectOne(
            'SELECT IS_NULLABLE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $column]
        );

        return $row && $row->IS_NULLABLE === 'YES';
    }

    private function hasForeignKey(string $table, string $column): bool
    {
        return DB::selectOne(
            'SELECT 1 FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?
               AND REFERENCED_TABLE_NAME IS NOT NULL LIMIT 1',
            [$table, $column]
        ) !== null;
    }

    private function hasIndex(string $table, string $index): bool
    {
        return DB::selectOne(
            'SELECT 1 FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1',
            [$table, $index]
        ) !== null;
    }
};
