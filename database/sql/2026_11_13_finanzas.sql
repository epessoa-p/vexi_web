-- Finanzas: cuentas (tesorería), gastos por tipo con origen del dinero y anulación.
-- Equivale a la migración 2026_11_13_000001_create_finance_tables (MySQL 8).
-- Idempotente: se puede ejecutar más de una vez sin romper nada.
-- Después, en el panel: dar el módulo «finanzas» a los planes que corresponda
-- y los permisos accounts.* / account_movements.* a los roles (o correr
-- PermissionSeeder, RolePermissionSeeder y PlanSeeder).

CREATE TABLE IF NOT EXISTS finance_accounts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    company_id BIGINT UNSIGNED NOT NULL,
    branch_id BIGINT UNSIGNED NULL,
    name VARCHAR(80) NOT NULL,
    type VARCHAR(20) NOT NULL,
    bank_name VARCHAR(80) NULL,
    account_number VARCHAR(40) NULL,
    opening_balance DECIMAL(14,2) NOT NULL DEFAULT 0,
    balance DECIMAL(14,2) NOT NULL DEFAULT 0,
    notes TEXT NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    deleted_at TIMESTAMP NULL,
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP NULL,
    KEY finance_accounts_company_id_active_index (company_id, active),
    CONSTRAINT finance_accounts_company_id_foreign FOREIGN KEY (company_id) REFERENCES companies (id) ON DELETE CASCADE,
    CONSTRAINT finance_accounts_branch_id_foreign FOREIGN KEY (branch_id) REFERENCES branches (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS finance_movements (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    company_id BIGINT UNSIGNED NOT NULL,
    finance_account_id BIGINT UNSIGNED NOT NULL,
    type VARCHAR(10) NOT NULL,
    origin VARCHAR(20) NOT NULL,
    concept VARCHAR(255) NOT NULL,
    amount DECIMAL(14,2) NOT NULL,
    balance_after DECIMAL(14,2) NOT NULL,
    occurred_on DATE NOT NULL,
    reference VARCHAR(80) NULL,
    transfer_movement_id BIGINT UNSIGNED NULL,
    reverses_movement_id BIGINT UNSIGNED NULL,
    source_type VARCHAR(255) NULL,
    source_id BIGINT UNSIGNED NULL,
    created_by BIGINT UNSIGNED NULL,
    cancelled_at TIMESTAMP NULL,
    cancelled_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP NULL,
    KEY finance_movements_finance_account_id_id_index (finance_account_id, id),
    KEY finance_movements_source_type_source_id_index (source_type, source_id),
    CONSTRAINT finance_movements_company_id_foreign FOREIGN KEY (company_id) REFERENCES companies (id) ON DELETE CASCADE,
    CONSTRAINT finance_movements_finance_account_id_foreign FOREIGN KEY (finance_account_id) REFERENCES finance_accounts (id),
    CONSTRAINT finance_movements_transfer_movement_id_foreign FOREIGN KEY (transfer_movement_id) REFERENCES finance_movements (id) ON DELETE SET NULL,
    CONSTRAINT finance_movements_reverses_movement_id_foreign FOREIGN KEY (reverses_movement_id) REFERENCES finance_movements (id) ON DELETE SET NULL,
    CONSTRAINT finance_movements_created_by_foreign FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT finance_movements_cancelled_by_foreign FOREIGN KEY (cancelled_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Agrega una columna solo si no existe.
DROP PROCEDURE IF EXISTS vexi_add_column;
DELIMITER $$
CREATE PROCEDURE vexi_add_column(IN tbl VARCHAR(64), IN col VARCHAR(64), IN ddl TEXT)
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = tbl AND COLUMN_NAME = col) THEN
        SET @sql = CONCAT('ALTER TABLE ', tbl, ' ADD COLUMN ', ddl);
        PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
    END IF;
END$$
DELIMITER ;

-- Agrega una clave foránea solo si no existe.
DROP PROCEDURE IF EXISTS vexi_add_fk;
DELIMITER $$
CREATE PROCEDURE vexi_add_fk(IN tbl VARCHAR(64), IN fk VARCHAR(64), IN ddl TEXT)
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = tbl AND CONSTRAINT_NAME = fk) THEN
        SET @sql = CONCAT('ALTER TABLE ', tbl, ' ADD CONSTRAINT ', fk, ' ', ddl);
        PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
    END IF;
END$$
DELIMITER ;

CALL vexi_add_column('expense_categories', 'payee', "payee VARCHAR(12) NOT NULL DEFAULT 'ninguno' AFTER name");
CALL vexi_add_column('expense_categories', 'recurring', 'recurring TINYINT(1) NOT NULL DEFAULT 0 AFTER payee');
CALL vexi_add_column('expense_categories', 'frequency', 'frequency VARCHAR(10) NULL AFTER recurring');
CALL vexi_add_column('expense_categories', 'sort_order', 'sort_order INT UNSIGNED NOT NULL DEFAULT 0 AFTER active');

CALL vexi_add_column('expenses', 'number', 'number INT UNSIGNED NULL AFTER branch_id');
CALL vexi_add_column('expenses', 'supplier_id', 'supplier_id BIGINT UNSIGNED NULL AFTER expense_category_id');
CALL vexi_add_column('expenses', 'personal_id', 'personal_id BIGINT UNSIGNED NULL AFTER supplier_id');
CALL vexi_add_column('expenses', 'reference', 'reference VARCHAR(80) NULL AFTER spent_at');
CALL vexi_add_column('expenses', 'source', 'source VARCHAR(10) NULL AFTER reference');
CALL vexi_add_column('expenses', 'finance_account_id', 'finance_account_id BIGINT UNSIGNED NULL AFTER source');
CALL vexi_add_column('expenses', 'finance_movement_id', 'finance_movement_id BIGINT UNSIGNED NULL AFTER finance_account_id');
CALL vexi_add_column('expenses', 'cash_movement_id', 'cash_movement_id BIGINT UNSIGNED NULL AFTER cash_session_id');
CALL vexi_add_column('expenses', 'status', "status VARCHAR(12) NOT NULL DEFAULT 'registrado' AFTER notes");
CALL vexi_add_column('expenses', 'cancelled_at', 'cancelled_at TIMESTAMP NULL AFTER status');
CALL vexi_add_column('expenses', 'cancelled_by', 'cancelled_by BIGINT UNSIGNED NULL AFTER cancelled_at');
CALL vexi_add_column('expenses', 'cancel_reason', 'cancel_reason VARCHAR(255) NULL AFTER cancelled_by');

CALL vexi_add_fk('expenses', 'expenses_supplier_id_foreign', 'FOREIGN KEY (supplier_id) REFERENCES suppliers (id) ON DELETE SET NULL');
CALL vexi_add_fk('expenses', 'expenses_personal_id_foreign', 'FOREIGN KEY (personal_id) REFERENCES personal (id) ON DELETE SET NULL');
CALL vexi_add_fk('expenses', 'expenses_finance_account_id_foreign', 'FOREIGN KEY (finance_account_id) REFERENCES finance_accounts (id) ON DELETE SET NULL');
CALL vexi_add_fk('expenses', 'expenses_finance_movement_id_foreign', 'FOREIGN KEY (finance_movement_id) REFERENCES finance_movements (id) ON DELETE SET NULL');
CALL vexi_add_fk('expenses', 'expenses_cash_movement_id_foreign', 'FOREIGN KEY (cash_movement_id) REFERENCES cash_movements (id) ON DELETE SET NULL');
CALL vexi_add_fk('expenses', 'expenses_cancelled_by_foreign', 'FOREIGN KEY (cancelled_by) REFERENCES users (id) ON DELETE SET NULL');

CALL vexi_add_column('purchase_payments', 'finance_account_id', 'finance_account_id BIGINT UNSIGNED NULL AFTER cash_session_id');
CALL vexi_add_column('purchase_payments', 'finance_movement_id', 'finance_movement_id BIGINT UNSIGNED NULL AFTER finance_account_id');
CALL vexi_add_fk('purchase_payments', 'purchase_payments_finance_account_id_foreign', 'FOREIGN KEY (finance_account_id) REFERENCES finance_accounts (id) ON DELETE SET NULL');
CALL vexi_add_fk('purchase_payments', 'purchase_payments_finance_movement_id_foreign', 'FOREIGN KEY (finance_movement_id) REFERENCES finance_movements (id) ON DELETE SET NULL');

DROP PROCEDURE IF EXISTS vexi_add_column;
DROP PROCEDURE IF EXISTS vexi_add_fk;

-- Gastos ya registrados: de la caja si salieron de un turno; si no, «pagado por fuera».
UPDATE expenses SET source = 'cash' WHERE source IS NULL AND cash_session_id IS NOT NULL;
UPDATE expenses SET source = 'external' WHERE source IS NULL AND cash_session_id IS NULL;

-- Numeración correlativa por veterinaria (solo a los que no tienen número).
UPDATE expenses e
JOIN (
    SELECT id, ROW_NUMBER() OVER (PARTITION BY company_id ORDER BY id) AS n FROM expenses
) numbered ON numbered.id = e.id
SET e.number = numbered.n
WHERE e.number IS NULL;

-- Tipo de las categorías que ya existían, por su nombre.
UPDATE expense_categories SET recurring = 1, frequency = 'mensual' WHERE name = 'Alquiler' AND recurring = 0;
UPDATE expense_categories SET payee = 'personal' WHERE name = 'Sueldos y honorarios' AND payee = 'ninguno';

-- Que artisan no intente correr la migración de nuevo.
INSERT INTO migrations (migration, batch)
SELECT '2026_11_13_000001_create_finance_tables', COALESCE(MAX(batch), 0) + 1 FROM migrations
WHERE NOT EXISTS (SELECT 1 FROM migrations WHERE migration = '2026_11_13_000001_create_finance_tables');
