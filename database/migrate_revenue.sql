-- Platform revenue tables for a database made before 25 December 2026. Safe to run again.
-- The admin portal also creates them the first time the dashboard opens.

-- ============================================================
-- TABLE 32: platform_revenue_rates
-- ============================================================
CREATE TABLE IF NOT EXISTS platform_revenue_rates (
    source_type VARCHAR(40) PRIMARY KEY,
    rate_percent DECIMAL(5,2) NOT NULL,
    description VARCHAR(255) NULL,
    updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- TABLE 33: platform_revenue_ledger
-- ============================================================
CREATE TABLE IF NOT EXISTS platform_revenue_ledger (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    voucher_no VARCHAR(40) NOT NULL UNIQUE,
    hospital_id INT NULL,
    hospital_name VARCHAR(200) NOT NULL,
    hospital_district VARCHAR(100) NULL,
    source_type VARCHAR(40) NOT NULL,
    source_ref VARCHAR(80) NOT NULL,
    source_origin VARCHAR(160) NOT NULL,
    purpose TEXT NOT NULL,
    gross_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    commission_rate DECIMAL(5,2) NOT NULL DEFAULT 0,
    revenue_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    hospital_net_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    payment_channel VARCHAR(80) DEFAULT 'Platform Settlement',
    settlement_status VARCHAR(20) NOT NULL DEFAULT 'COLLECTED',
    recorded_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_source_ref (source_type, source_ref)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
