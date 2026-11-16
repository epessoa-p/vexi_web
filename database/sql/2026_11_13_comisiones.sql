-- Comisiones del personal: reglas, comisiones devengadas (con ajustes) y liquidaciones.
-- Equivale a la migración 2026_11_13_000002_create_commission_tables (MySQL 8).
-- Requiere antes 2026_11_13_finanzas.sql (la liquidación se paga como un gasto).
-- Idempotente. Después: dar el módulo «comisiones» a los planes y los permisos
-- commissions.* / commission_rules.* a los roles (o correr los seeders).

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

CALL vexi_add_column('sales', 'professional_id', 'professional_id BIGINT UNSIGNED NULL AFTER user_id');
CALL vexi_add_fk('sales', 'sales_professional_id_foreign', 'FOREIGN KEY (professional_id) REFERENCES users (id) ON DELETE SET NULL');
CALL vexi_add_column('sale_items', 'professional_id', 'professional_id BIGINT UNSIGNED NULL AFTER hospitalization_id');
CALL vexi_add_fk('sale_items', 'sale_items_professional_id_foreign', 'FOREIGN KEY (professional_id) REFERENCES users (id) ON DELETE SET NULL');

DROP PROCEDURE IF EXISTS vexi_add_column;
DROP PROCEDURE IF EXISTS vexi_add_fk;

CREATE TABLE IF NOT EXISTS commission_rules (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    company_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NULL,
    applies_to VARCHAR(20) NOT NULL,
    service_id BIGINT UNSIGNED NULL,
    type VARCHAR(12) NOT NULL,
    value DECIMAL(10,2) NOT NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    notes VARCHAR(255) NULL,
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP NULL,
    KEY commission_rules_company_id_active_index (company_id, active),
    CONSTRAINT commission_rules_company_id_foreign FOREIGN KEY (company_id) REFERENCES companies (id) ON DELETE CASCADE,
    CONSTRAINT commission_rules_user_id_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT commission_rules_service_id_foreign FOREIGN KEY (service_id) REFERENCES services (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS commission_settlements (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    company_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    number INT UNSIGNED NOT NULL,
    period_start DATE NOT NULL,
    period_end DATE NOT NULL,
    commissions_count INT UNSIGNED NOT NULL,
    total DECIMAL(12,2) NOT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'pagada',
    expense_id BIGINT UNSIGNED NULL,
    paid_at TIMESTAMP NOT NULL,
    paid_by BIGINT UNSIGNED NULL,
    notes TEXT NULL,
    cancelled_at TIMESTAMP NULL,
    cancelled_by BIGINT UNSIGNED NULL,
    cancel_reason VARCHAR(255) NULL,
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP NULL,
    UNIQUE KEY commission_settlements_company_id_number_unique (company_id, number),
    CONSTRAINT commission_settlements_company_id_foreign FOREIGN KEY (company_id) REFERENCES companies (id) ON DELETE CASCADE,
    CONSTRAINT commission_settlements_user_id_foreign FOREIGN KEY (user_id) REFERENCES users (id),
    CONSTRAINT commission_settlements_expense_id_foreign FOREIGN KEY (expense_id) REFERENCES expenses (id) ON DELETE SET NULL,
    CONSTRAINT commission_settlements_paid_by_foreign FOREIGN KEY (paid_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT commission_settlements_cancelled_by_foreign FOREIGN KEY (cancelled_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS commissions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    company_id BIGINT UNSIGNED NOT NULL,
    sale_id BIGINT UNSIGNED NOT NULL,
    sale_item_id BIGINT UNSIGNED NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    commission_rule_id BIGINT UNSIGNED NULL,
    commission_settlement_id BIGINT UNSIGNED NULL,
    kind VARCHAR(12) NOT NULL DEFAULT 'devengada',
    adjusts_commission_id BIGINT UNSIGNED NULL,
    description VARCHAR(255) NOT NULL,
    base DECIMAL(12,2) NOT NULL,
    type VARCHAR(12) NOT NULL,
    value DECIMAL(10,2) NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    earned_at DATETIME NOT NULL,
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP NULL,
    KEY commissions_company_id_user_id_earned_at_index (company_id, user_id, earned_at),
    CONSTRAINT commissions_company_id_foreign FOREIGN KEY (company_id) REFERENCES companies (id) ON DELETE CASCADE,
    CONSTRAINT commissions_sale_id_foreign FOREIGN KEY (sale_id) REFERENCES sales (id) ON DELETE CASCADE,
    CONSTRAINT commissions_sale_item_id_foreign FOREIGN KEY (sale_item_id) REFERENCES sale_items (id) ON DELETE SET NULL,
    CONSTRAINT commissions_user_id_foreign FOREIGN KEY (user_id) REFERENCES users (id),
    CONSTRAINT commissions_commission_rule_id_foreign FOREIGN KEY (commission_rule_id) REFERENCES commission_rules (id) ON DELETE SET NULL,
    CONSTRAINT commissions_commission_settlement_id_foreign FOREIGN KEY (commission_settlement_id) REFERENCES commission_settlements (id) ON DELETE SET NULL,
    CONSTRAINT commissions_adjusts_commission_id_foreign FOREIGN KEY (adjusts_commission_id) REFERENCES commissions (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO migrations (migration, batch)
SELECT '2026_11_13_000002_create_commission_tables', COALESCE(MAX(batch), 0) + 1 FROM migrations
WHERE NOT EXISTS (SELECT 1 FROM migrations WHERE migration = '2026_11_13_000002_create_commission_tables');
