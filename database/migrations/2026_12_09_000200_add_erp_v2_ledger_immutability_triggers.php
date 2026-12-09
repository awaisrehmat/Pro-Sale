<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'mysql') {
            DB::unprepared("
                CREATE TRIGGER transactions_prevent_update
                BEFORE UPDATE ON transactions
                FOR EACH ROW
                BEGIN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted transactions are strictly immutable; create a reversal transaction instead.';
                END
            ");

            DB::unprepared("
                CREATE TRIGGER transactions_prevent_delete
                BEFORE DELETE ON transactions
                FOR EACH ROW
                BEGIN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted transactions cannot be deleted; create a reversal transaction instead.';
                END
            ");

            DB::unprepared("
                CREATE TRIGGER transactions_validate_insert
                BEFORE INSERT ON transactions
                FOR EACH ROW
                BEGIN
                    DECLARE period_status VARCHAR(20);
                    IF NEW.total_debit_minor = 0 OR NEW.total_debit_minor <> NEW.total_credit_minor THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Unbalanced journal transaction rejected at database layer.';
                    END IF;
                    SELECT status INTO period_status FROM fiscal_periods WHERE id = NEW.fiscal_period_id LIMIT 1;
                    IF period_status = 'LOCKED' THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cannot post transaction into a LOCKED fiscal period.';
                    END IF;
                END
            ");

            DB::unprepared("
                CREATE TRIGGER ledger_entries_prevent_update
                BEFORE UPDATE ON ledger_entries
                FOR EACH ROW
                BEGIN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted ledger_entries are strictly immutable; create a reversal transaction instead.';
                END
            ");

            DB::unprepared("
                CREATE TRIGGER ledger_entries_prevent_delete
                BEFORE DELETE ON ledger_entries
                FOR EACH ROW
                BEGIN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted ledger_entries cannot be deleted; create a reversal transaction instead.';
                END
            ");

            DB::unprepared("
                CREATE TRIGGER ledger_entries_validate_insert
                BEFORE INSERT ON ledger_entries
                FOR EACH ROW
                BEGIN
                    IF NOT (
                        (NEW.entry_type = 'D' AND NEW.debit_minor > 0 AND NEW.credit_minor = 0)
                        OR (NEW.entry_type = 'C' AND NEW.credit_minor > 0 AND NEW.debit_minor = 0)
                    ) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid ledger_entries EntryType or debit/credit minor unit polarity.';
                    END IF;
                END
            ");
        } elseif ($driver === 'sqlite') {
            DB::unprepared("
                CREATE TRIGGER transactions_prevent_update
                BEFORE UPDATE ON transactions
                BEGIN
                    SELECT RAISE(ABORT, 'Posted transactions are strictly immutable; create a reversal transaction instead.');
                END;
            ");

            DB::unprepared("
                CREATE TRIGGER transactions_prevent_delete
                BEFORE DELETE ON transactions
                BEGIN
                    SELECT RAISE(ABORT, 'Posted transactions cannot be deleted; create a reversal transaction instead.');
                END;
            ");

            DB::unprepared("
                CREATE TRIGGER transactions_validate_insert
                BEFORE INSERT ON transactions
                BEGIN
                    SELECT CASE
                        WHEN NEW.total_debit_minor <= 0 OR NEW.total_debit_minor != NEW.total_credit_minor
                        THEN RAISE(ABORT, 'Unbalanced journal transaction rejected at database layer.')
                    END;
                    SELECT CASE
                        WHEN (SELECT status FROM fiscal_periods WHERE id = NEW.fiscal_period_id) = 'LOCKED'
                        THEN RAISE(ABORT, 'Cannot post transaction into a LOCKED fiscal period.')
                    END;
                END;
            ");

            DB::unprepared("
                CREATE TRIGGER ledger_entries_prevent_update
                BEFORE UPDATE ON ledger_entries
                BEGIN
                    SELECT RAISE(ABORT, 'Posted ledger_entries are strictly immutable; create a reversal transaction instead.');
                END;
            ");

            DB::unprepared("
                CREATE TRIGGER ledger_entries_prevent_delete
                BEFORE DELETE ON ledger_entries
                BEGIN
                    SELECT RAISE(ABORT, 'Posted ledger_entries cannot be deleted; create a reversal transaction instead.');
                END;
            ");

            DB::unprepared("
                CREATE TRIGGER ledger_entries_validate_insert
                BEFORE INSERT ON ledger_entries
                BEGIN
                    SELECT CASE
                        WHEN NOT (
                            (NEW.entry_type = 'D' AND NEW.debit_minor > 0 AND NEW.credit_minor = 0)
                            OR (NEW.entry_type = 'C' AND NEW.credit_minor > 0 AND NEW.debit_minor = 0)
                        )
                        THEN RAISE(ABORT, 'Invalid ledger_entries EntryType or debit/credit minor unit polarity.')
                    END;
                END;
            ");
        }
    }

    public function down(): void
    {
        foreach ([
            'transactions_prevent_update',
            'transactions_prevent_delete',
            'transactions_validate_insert',
            'ledger_entries_prevent_update',
            'ledger_entries_prevent_delete',
            'ledger_entries_validate_insert',
        ] as $trigger) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
        }
    }
};
