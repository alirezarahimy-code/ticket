-- 042 — فقط فاکتوری که از گردش قیمت‌گذاری جدید نهایی شده باشد ماه را قفل می‌کند.
-- فاکتورهای قدیمی نسخهٔ قبل، به‌طور پیش‌فرض نهایی محسوب نمی‌شوند.
-- اجرای تکراری روی MySQL 5.7 و MariaDB باید امن باشد؛ IF NOT EXISTS برای
-- ADD INDEX در MySQL 5.7 قابل‌استفاده نیست، پس وجود ستون/ایندکس از metadata خوانده می‌شود.
SET @ticket_042_sql = IF(
    (SELECT COUNT(*) FROM information_schema.columns
     WHERE table_schema = DATABASE()
       AND table_name = 'food_monthly_invoices'
       AND column_name = 'finalized_at') > 0,
    'SELECT 1',
    'ALTER TABLE food_monthly_invoices ADD COLUMN finalized_at DATETIME NULL'
);
PREPARE ticket_042_stmt FROM @ticket_042_sql;
EXECUTE ticket_042_stmt;
DEALLOCATE PREPARE ticket_042_stmt;

SET @ticket_042_sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics
     WHERE table_schema = DATABASE()
       AND table_name = 'food_monthly_invoices'
       AND index_name = 'idx_food_monthly_invoice_finalized') > 0,
    'SELECT 1',
    'ALTER TABLE food_monthly_invoices ADD INDEX idx_food_monthly_invoice_finalized (invoice_month, finalized_at)'
);
PREPARE ticket_042_stmt FROM @ticket_042_sql;
EXECUTE ticket_042_stmt;
DEALLOCATE PREPARE ticket_042_stmt;
